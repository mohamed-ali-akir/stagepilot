# StagePilot ML — classer automatiquement les réponses des entreprises

Quand une entreprise répond à une candidature de stage envoyée par StagePilot, un modèle range la réponse dans
une catégorie (**entretien**, **intérêt**, **refus**, **réponse automatique**, **autre**). L'étudiant voit un badge,
« à vérifier » quand le modèle hésite, et corrige d'un clic. La correction sert à réentraîner le modèle.

Ce dossier contient toute la démarche : données réelles anonymisées et synthétiques, protocole d'évaluation,
modèle de référence, modèle avancé (CamemBERT), service de prédiction, et leurs limites. **La méthode compte plus
que le score** : chaque choix est justifié, et les résultats viennent de calculs versionnés (`reports/`). Les
mesures de performance du service (taille, temps, mémoire) ont été faites en local et sont décrites là où elles
apparaissent.

## Résultats en un coup d'œil

Macro-F1 mesuré sur **87 vraies réponses** (prédictions hors pli, validation croisée en 5 plis), intervalle de
confiance à 95 % par bootstrap stratifié :

| Modèle | Macro-F1 (5 classes) | IC 95 % | Macro-F1 sans `entretien` | Exactitude |
|---|---|---|---|---|
| Règles existantes (expressions régulières) | 0,27 | 0,23 – 0,32 | 0,33 | 0,67 |
| TF-IDF + régression logistique, synthétique seul | 0,43 | 0,39 – 0,46 | 0,29 | 0,67 |
| TF-IDF + régression logistique, réel seul | 0,35 | 0,32 – 0,38 | 0,44 | 0,83 |
| **TF-IDF + régression logistique, synthétique + réel** (retenu) | **0,61** | **0,54 – 0,68** | **0,52** | 0,82 |
| CamemBERT affiné (ensemble de 3 graines) | *à exécuter sur Colab* | | | |

À retenir :
- le modèle retenu bat nettement les règles, **y compris sans la classe `entretien`**, qui n'a qu'un exemple réel
  (à lui seul, il pèse 0,20 de macro-F1) ;
- le synthétique est **utile en complément, pas seul** : entraîné uniquement dessus, le modèle rate toutes les
  vraies réponses automatiques (des invitations de filtres anti-spam, absentes du synthétique) ;
- une première version du découpage donnait 0,69 : des copies presque identiques d'un même message automatique se
  trouvaient à la fois en entraînement et en test. **Le chiffre corrigé, plus bas, est le bon** ;
- seuil « à vérifier » : 0,35. Au-dessus, 80 % des réponses sont classées seules avec 90 % d'exactitude ; 7 erreurs
  sur 16 passent quand même ce seuil ;
- **faiblesse principale** : les 5 vraies réponses `positive` sont toutes ratées.

**Vérifier ces chiffres** : ils sont dans [`reports/baseline.json`](reports/baseline.json) (écrit par le notebook 01)
et se recalculent à l'identique avec `make notebooks` (données réelles nécessaires, privées). Sans les données :
`make check` (132 tests, dont l'égalité entre la prédiction en Python pur et scikit-learn) et
`python -m stagepilot_ml.export_model --synthetic-only` (modèle de démonstration). La fiche du modèle en production
(empreinte SHA-256, données, métriques) est dans [`reports/model_metadata.json`](reports/model_metadata.json).

## Architecture

```mermaid
flowchart LR
    subgraph StagePilot["StagePilot (Laravel)"]
        IMAP["ReplyChecker<br/>lecture IMAP"] --> BODY["Texte de la réponse<br/>(sans notre candidature citée)"]
        BODY --> DB
        Q[("File d'attente<br/>ClassifyReplyJob(replyId)")]
        UI["Écran « Candidatures »<br/>badge · à vérifier · Corriger"]
        DB[("MariaDB<br/>replies : prédiction, correction")]
    end
    subgraph Service["Service ML (FastAPI)"]
        API["POST /predict (jeton Bearer)<br/>GET /health"] --> MASK["Masquage<br/>emails, URL, téléphones"]
        MASK --> MODEL["Modèle exporté en JSON<br/>TF-IDF + régression logistique<br/>(Python pur)"]
    end
    BODY -- "nouvelle réponse" --> Q
    DB -- "objet + texte relus" --> Q
    Q -- "HTTPS : objet + texte" --> API
    API -- "classe, probabilité, version" --> Q
    Q --> DB
    DB --> UI
    UI -- "correction" --> DB
    DB -. "ml:export-replies" .-> TRAIN["Réentraînement<br/>(ml/, sur le PC)"]
    TRAIN -. "model.json + métadonnées" .-> MODEL
```

- La prédiction est une **aide** : elle ne change jamais le statut de la candidature (l'étudiant garde la main).
- Une panne ou une lenteur du service ne bloque rien : le job est en file d'attente (3 essais), la lecture des
  réponses et l'écran fonctionnent sans lui. Sans `ML_SERVICE_URL`, le site se comporte exactement comme avant.

## 1. Le problème

StagePilot repérait déjà les réponses (IMAP), les réponses automatiques (en-têtes et objet) et les adresses
invalides, mais ne savait pas distinguer un refus d'une proposition d'entretien : l'étudiant devait tout lire et
mettre le statut à la main. La question : **un modèle peut-il faire ce tri mieux que les règles écrites à la main,
avec très peu de données ?**

Classes (définitions et cas difficiles : [`docs/guide_annotation.md`](docs/guide_annotation.md)) :

| Classe | Quand |
|---|---|
| `entretien` | un échange est proposé (entretien, appel, visio, visite), daté ou à fixer |
| `positive` | intérêt ou demande d'informations, sans rendez-vous |
| `refus` | réponse négative, même polie |
| `auto_reply` | message sans décision : absence, accusé de réception, robot |
| `autre` | redirection, pièce jointe, hors sujet |

Les adresses invalides (*bounces*) ne sont pas classées : les règles existantes les traitent déjà sans erreur.

## 2. Les données

Détails, chiffres et audit : [`docs/donnees.md`](docs/donnees.md).

- **Réelles** : 87 réponses reçues pendant ma recherche de stage de 2026 (91 messages extraits de Gmail en
  lecture seule, 4 vides écartés). Répartition très déséquilibrée : 61 refus, 14 réponses automatiques, 6 autres,
  5 positives, 1 entretien.
- **Anonymisation** en quatre passes (expressions régulières, dictionnaire des entreprises contactées, spaCy,
  noms propres inconnus), puis contrôle de fuite automatique et **relecture manuelle** : version 1, 16 des 46
  premières réponses relues contenaient une fuite ; version 2, 5 réponses sur 91 ; version 3 (actuelle), aucune
  fuite sur les 10 réponses en cause relues, et contrôle automatique à zéro sur les 91. Chaque fuite est devenue un
  test.
- **Étiquettes** : pré-étiquetage selon le guide, comparé à mes propres statuts de 2026 : 35 accords sur 36, kappa de
  Cohen de 0,49 (paradoxe du kappa avec une classe dominante). La relecture humaine reste à faire
  (`python -m stagepilot_ml.label`).
- **Synthétiques** : 300 réponses écrites par des assistants IA à partir du même guide, avec les mêmes balises
  d'anonymisation ; **utilisées pour l'entraînement uniquement**, jamais pour l'évaluation.
- **Confidentialité** : le dépôt est public, donc **aucune donnée réelle n'est versionnée, même anonymisée** (ni le
  modèle, dont le vocabulaire vient des vrais mails). Des tests échouent si un fichier privé est suivi par Git, et le
  contrôle de fuite cherche aussi des extraits de vrais mails dans les notebooks et rapports publiés.

## 3. La méthode

- **Validation croisée en 5 plis, stratifiée et groupée** (`data/splits.json`, figé) : chaque vraie réponse est
  prédite une fois par un modèle qui ne l'a jamais vue ; deux messages du même fil, ou deux textes presque identiques
  (similarité de Jaccard ≥ 0,6), restent dans le même pli.
- **Pli de validation** = le pli suivant : il choisit le réglage (`C` pour la régression logistique, nombre d'époques
  pour CamemBERT), puis le modèle est réentraîné sur entraînement + validation. Le seuil « à vérifier », lui, est
  choisi sur les prédictions hors pli qui servent aussi à l'évaluation (voir les limites).
- **Métriques** : précision, rappel, F1 par classe ; **macro-F1** (chaque classe compte autant) comme métrique
  principale ; exactitude donnée à titre indicatif (répondre « refus » à tout donne déjà 70 %).
- **Incertitude** : intervalle de confiance par bootstrap stratifié ; **test de McNemar** pour comparer deux modèles
  sur les mêmes réponses.
- **Règle de décision fixée avant les résultats** : CamemBERT ne remplace le modèle léger que s'il gagne plus de
  0,05 de macro-F1 **et** si McNemar donne p < 0,05 (`evaluate.choose_production_model`).

Notebooks : [`notebooks/01_baseline.ipynb`](notebooks/01_baseline.ipynb) (exécuté, texte réel masqué) et
[`notebooks/02_camembert.ipynb`](notebooks/02_camembert.ipynb) (pour Colab). Les fichiers `.py` à côté en sont la
source lisible (jupytext).

## 4. Résultats détaillés du modèle retenu

| Classe | Précision | Rappel | F1 | Vraies réponses |
|---|---|---|---|---|
| entretien | 1,00 | 1,00 | 1,00 | 1 |
| positive | 0,00 | 0,00 | 0,00 | 5 |
| refus | 0,91 | 0,95 | 0,93 | 61 |
| auto_reply | 1,00 | 0,64 | 0,78 | 14 |
| autre | 0,27 | 0,50 | 0,35 | 6 |

Familles d'erreurs (analyse dans le notebook 01) : invitations anti-spam prises pour `autre`, accusés de réception
qui annoncent qu'un silence vaudra refus, redirections polies vers un site de recrutement, réponses `positive` peu
franches (qui annoncent seulement que la candidature suit son cours en interne), refus informels. Le découpage, qui garde ensemble des réponses `positive` proches,
laisse presque aucune vraie `positive` à l'entraînement quand elles sont testées.

**CamemBERT** : le notebook 02 applique exactement le même protocole (mêmes plis, mêmes données vues, ensemble de 3
graines, McNemar). Hugging Face étant inaccessible depuis l'environnement de développement, il s'exécute sur Colab :

1. `python -m stagepilot_ml.dataset bundle` (crée `data/labels/colab_bundle.jsonl`, privé) ;
2. ouvrir `notebooks/02_camembert.ipynb` dans Colab avec un GPU T4, téléverser le fichier quand il est demandé ;
3. placer le `camembert.json` produit dans `reports/`, et compléter le tableau ci-dessus.

## 5. Mise en production

- **Service** (`service/`) : FastAPI, `POST /predict` et `GET /health`, jeton Bearer obligatoire (sans
  `ML_API_TOKEN`, `/predict` répond 503), textes de 12 000 caractères au plus, masquage des emails, URL et
  téléphones avant de prédire (comme à l'entraînement). Image Docker sans données ni modèle (`service/Dockerfile`).
- **Modèle exporté en JSON, prédiction en Python pur** : 3,9 Mo, moins de 0,3 ms par réponse et environ 40 Mo de
  mémoire (mesures locales, de 0,18 à 0,29 ms selon l'exécution), aucune
  dépendance à scikit-learn ; un test vérifie que les probabilités sont celles de scikit-learn à 10⁻⁹ près.
- **Écart entraînement/service mesuré** : le service ne voit pas les noms remplacés par `<PERSONNE>` comme à
  l'entraînement ; sur les 87 réponses, la classe prédite est la même dans 100 % des cas
  (`reports/ecart_entrainement_service.json`). Ces réponses ont servi à l'entraînement : la mesure isole l'effet de
  l'anonymisation, elle ne dit rien de la qualité du modèle sur des réponses nouvelles.
- **Laravel** : job `ClassifyReplyJob`, badge, « à vérifier » sous `ML_REVIEW_THRESHOLD` (0,35), correction par
  l'étudiant, export des corrections (`ml:export-replies`), classement de l'historique (`ml:classify-replies`).
- **Mise en ligne** : [`deploy/README.md`](../deploy/README.md), section « Service de classement ».

### Versionnement et stockage du modèle

Le fichier du modèle n'est **pas** dans Git : son vocabulaire contient des mots des vrais mails, et le dépôt est
public. Ce qui est versionné, c'est sa **fiche** `reports/model_metadata.json` : version, date, empreinte SHA-256,
taille, réglage, données (effectifs, empreinte du découpage), métriques et version de scikit-learn. Le fichier
lui-même vit sur le serveur du service (copié par `scp`) et dans une copie de sauvegarde privée ; l'empreinte permet
de vérifier qu'il s'agit bien du modèle décrit. Pour un projet à plusieurs, on utiliserait un dépôt de modèles
privé (DVC avec un stockage privé, ou un dépôt privé sur le Hub de Hugging Face).

## 6. Limites

- **Très peu de données réelles**, surtout pour `entretien` (1) et `positive` (5) : les scores de ces classes ne
  veulent presque rien dire, et l'intervalle de confiance sous-estime l'incertitude sur `entretien`.
- **Étiquettes pas encore relues par un humain** : elles suivent le guide et concordent avec mes statuts de 2026
  (35/36), mais un modèle ne peut pas être plus juste que ses étiquettes.
- **Un seul utilisateur, une seule recherche** (une ville, une saison, un type de candidature) : rien ne garantit
  que le modèle se généralise à d'autres étudiants.
- **Synthétique écrit par une IA** : plus régulier que les vrais mails ; sa répartition presque égale (57 à 63
  réponses par classe) ne reflète pas la réalité, donc les probabilités ne sont pas calibrées.
- **Règles évaluées sur l'objet seul** (les en-têtes `Auto-Submitted` n'ont pas été gardés à l'extraction) : leur
  score sur `auto_reply` est sous-estimé.
- **Seuil choisi sur les mêmes prédictions que l'évaluation** : un peu optimiste. Il a été fixé sur les
  probabilités des modèles de validation croisée, puis appliqué au modèle de production (réentraîné sur toutes les
  données) sans évaluation propre de ce dernier.
- **Résultats non reproductibles par un tiers** : les vraies réponses ne sont pas publiques, donc un lecteur peut
  relancer les tests et le modèle synthétique (`make check`, `export_model --synthetic-only`), mais pas refaire le
  0,61. C'est le prix de la confidentialité ; les chiffres agrégés et le code sont publiés pour être vérifiables.
- **Anonymisation automatique imparfaite par nature** : c'est pourquoi rien de réel n'est publié.

## 7. Pistes d'amélioration

1. **Plus de vraies réponses étiquetées** : chaque correction dans StagePilot en ajoute une ; c'est le levier le plus
   efficace, avant tout modèle plus gros.
2. Relire les étiquettes à la main, et mesurer l'accord entre deux annotateurs humains.
3. Ajouter au synthétique les genres absents (invitations anti-spam, réponses positives peu franches), puis
   remesurer.
4. Calibrer les probabilités (régression isotonique ou *Platt scaling*) sur de nouvelles réponses, puis revoir le
   seuil.
5. Réutiliser les en-têtes `Auto-Submitted` comme caractéristique (règle + modèle).
6. Si CamemBERT gagne nettement : le distiller dans un modèle plus petit, ou l'exporter en ONNX pour le servir sur CPU.

## Reproduire

```bash
cd ml
make install          # environnement Python + modèle spaCy français
make check            # ruff, mypy, pytest (aussi lancé par `composer check` à la racine)
```

Avec les données réelles (en local seulement, voir `docs/donnees.md`), depuis `ml/` avec le venv activé
(`source .venv/bin/activate`, ou `.venv\Scripts\activate` sous Windows) :

```bash
# 1. les textes : extraction Gmail faite une fois (blocs data/raw/gmail_part*.txt, voir docs/donnees.md),
#    et pour les réponses futures : php artisan ml:export-replies (data/raw/replies.jsonl)
python -m stagepilot_ml.gmail_import
python -m stagepilot_ml.entities --sheet <tableau.xlsx> --student "Prénom Nom"
python -m stagepilot_ml.anonymize && make leak-check
# 2. les étiquettes
python -m stagepilot_ml.label prelabel --sheet <tableau.xlsx>   # étiquettes faibles du tableau 2026
python -m stagepilot_ml.label                                   # étiqueter à la main (--stats : accord)
python -m stagepilot_ml.label import-corrections                # corrections faites dans StagePilot
# 3. l'évaluation et le modèle
python -m stagepilot_ml.dataset splits     # une seule fois : le découpage est ensuite figé
python -m stagepilot_ml.dataset stats      # chiffres agrégés -> reports/donnees_reelles.json
make notebooks && make model
make leak-check                            # toujours avant de commiter notebooks et rapports
make serve                                 # service local, sans jeton (ML_ALLOW_NO_TOKEN=1)
```

## Structure

| Chemin | Rôle |
|---|---|
| `stagepilot_ml/` | le paquet testé : données, anonymisation, étiquetage, découpage, règles, métriques, baseline, CamemBERT, export |
| `service/` | le service FastAPI, son prédicteur en Python pur, son Dockerfile |
| `notebooks/` | 01 (baseline, exécuté) et 02 (CamemBERT, pour Colab) |
| `data/synthetic/`, `data/splits.json` | les seules données versionnées |
| `reports/` | chiffres agrégés : données, baseline, fiche du modèle, écart entraînement/service |
| `docs/` | guide d'annotation, fiche de données |
| `SPEC.md`, `APPRENDRE.md` | plan et décisions du projet ; notions à maîtriser jalon par jalon |
