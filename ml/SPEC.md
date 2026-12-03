# StagePilot ML — classement automatique des réponses d'entreprises

## Objectif

Classer automatiquement chaque réponse humaine reçue après une candidature (refus, intérêt, entretien…) pour
que l'étudiant voie d'un coup d'œil où il en est, sans perdre la main : la prédiction est une **aide**, jamais
une décision. Projet présenté dans un dossier d'admission (école d'ingénieurs / master IA) : la démarche
(données, protocole, comparaison, limites) compte plus que le score.

## Utilisateurs et cas d'usage

- **L'étudiant** (écran « Candidatures ») : voit un badge de catégorie sur chaque réponse, « à vérifier » si
  le modèle hésite, et corrige d'un clic. La correction est gardée pour réentraîner.
- **Le développeur** (Mohamed-Ali) : exporte, anonymise, étiquette, entraîne, compare, publie un modèle.
- **Le jury** : lit `ml/README.md` et les notebooks, et doit pouvoir refaire les calculs sur les données publiques.

## Périmètre

Inclus :
- stockage borné du corps des réponses (aujourd'hui seuls les en-têtes sont lus) et commande `ml:export-replies` ;
- extraction des vraies réponses de la recherche 2026 (Gmail, via le connecteur de la session Claude), anonymisation, étiquetage ;
- jeu synthétique (~300 exemples, équilibré) ;
- baseline TF-IDF + régression logistique, notebook CamemBERT pour Colab, comparaison avec les **règles actuelles** ;
- microservice FastAPI + Dockerfile, publication sur alwaysdata (site Python) ;
- intégration Laravel : job en file d'attente, badge, statut « à vérifier », correction ;
- CI GitHub Actions pour le code Python et le service.

Exclu :
- changement automatique du statut de la candidature par le modèle (l'étudiant garde la main, comme pour les accroches) ;
- réentraînement automatique (seulement le stockage des corrections et la procédure manuelle) ;
- CamemBERT en production (trop lourd pour l'offre gratuite d'alwaysdata ; voir Décisions).

## Classes

| Classe | Définition | Exemple |
|---|---|---|
| `entretien` | propose un échange daté ou à fixer (entretien, appel, visio, venir sur place) | « Seriez-vous disponible mardi pour un appel ? » |
| `positive` | intérêt ou demande d'informations, sans rendez-vous | « Pouvez-vous nous préciser vos dates de stage ? » |
| `refus` | réponse négative, même polie ou « on garde votre CV » | « Nous ne sommes pas en mesure de donner suite. » |
| `auto_reply` | message sans décision : absence, accusé de réception, robot | « Nous avons bien reçu votre candidature. » |
| `autre` | hors des cas ci-dessus (redirection vers un autre contact, question hors sujet, spam) | « Merci d'écrire plutôt à rh@… » |

Règle de priorité si un message mélange plusieurs cas : `entretien` > `positive` > `refus` > `auto_reply` > `autre`.
Les mails revenus en erreur (bounces) **ne sont pas classés** : les règles existantes les traitent déjà sans erreur.
Guide d'annotation détaillé : `ml/docs/guide_annotation.md`.

## Contraintes techniques

- Laravel 13 / PHP 8.4 / Pest / PHPStan niveau 7 / Pint : tout reste vert (CI existante).
- Python 3.12+ (3.13 en local), typage strict (mypy), ruff, pytest. Paquet `ml/stagepilot_ml/`.
- **Repo public** : aucune donnée réelle, même anonymisée, n'est versionnée (voir Écarts).
- Hugging Face inaccessible depuis le conteneur de développement : CamemBERT s'entraîne sur Colab.
- alwaysdata (offre gratuite) : pas de Docker, disque et RAM limités ⇒ le service de production doit rester léger.

## Définition de « terminé »

1. `composer check` (Pint + PHPStan + Pest, puis ruff + mypy + pytest dans `ml/`) passe en local.
2. La CI est verte sur la PR : tests Pest sur SQLite et MariaDB, qualité, audit, workflow `ml`.
3. `git ls-files ml/data` ne liste que `synthetic/`, des `.gitkeep` et la doc ; un test vérifie que `raw/` et `anonymized/` sont ignorés.
4. Un contrôle automatique de fuite (`make -C ml leak-check`) ne trouve ni email, ni téléphone, ni URL, ni nom d'entreprise connu dans les données anonymisées.
5. Les deux notebooks s'exécutent de bout en bout (`01` ici, `02` sur Colab) avec le même découpage (`ml/data/splits.json`).
6. `ml/README.md` donne les macro-F1 baseline / CamemBERT / règles actuelles, sur les **vraies** données de test.
7. Le service répond à `/health` et `/predict` (tests pytest + vérification dans la CI qu'un modèle se charge et prédit).
8. Une nouvelle réponse dans StagePilot déclenche le job, la prédiction s'affiche en badge, « à vérifier » sous le seuil, la correction est enregistrée (tests Pest).
9. PR ouverte depuis `ml/classification-reponses` vers `main`, avec résumé.

## Jalons

Statut : `[x]` terminé et vérifié, `[ ]` à faire. Contrat d'API figé dès maintenant (J6 et J7 avancent en parallèle) :
`POST /predict {"text": "..."}` → `{"label": "refus", "probability": 0.91, "probabilities": {...}, "model_version": "..."}` ;
`GET /health` → `{"status": "ok", "model_version": "..."}`.

### [x] J1 — Socle et outillage
- Livrable : `ml/` (pyproject, paquet `stagepilot_ml`, ruff, mypy, pytest, `Makefile`), `.gitignore` des données, `ml/CLAUDE.md`, workflow `.github/workflows/ml.yml` ; outillage Claude (`composer check`, Stop hook, hook de formatage, permissions, agent `reviewer`, règles ciblées).
- Critères vérifiables : un test Python passe ; `raw/`, `anonymized/`, `models/` ignorés (test) ; le Stop hook bloque un test cassé.
- Commande de vérification : `composer check`
- Dépend de : —
- Effort conseillé : medium

### [x] J2 — Corps des réponses et export (Laravel)
- Livrable : migration `replies.body` (texte, nullable) ; `GmailMailbox` télécharge le corps texte seulement pour une réponse rattachée à une candidature, coupé à 10 000 caractères, citation de notre candidature retirée ; commande `ml:export-replies` → `ml/data/raw/replies.jsonl`.
- Critères vérifiables : tests Pest (corps borné, citation retirée, export JSONL, aucun corps pour les mails non rattachés ni pour les bounces).
- Commande de vérification : `composer check`
- Dépend de : J1
- Parallélisable avec : J3
- Effort conseillé : high (lecture de mails, données personnelles, schéma)

### [x] J3 — Données réelles, anonymisation, étiquetage, synthétique
- Livrable : extraction Gmail (lecture seule) → `raw/` ; `anonymize` (regex + spaCy `fr_core_news_md` + dictionnaire des entreprises contactées) → `anonymized/` ; `label` (CLI) pré-rempli avec les statuts du tableau `prospects_chalon.xlsx` ; jeu synthétique 300 exemples (60 par classe) + fiche de données ; guide d'annotation.
- Critères vérifiables : contrôle de fuite à zéro ; tests de l'anonymiseur (cas pièges) ; étiquettes revues.
- Commande de vérification : `make -C ml check && make -C ml leak-check`
- Résultat : 91 messages extraits de 85 fils, 87 utilisables ; contrôle de fuite à zéro ; audit manuel en 3 tours
  (`docs/donnees.md`) ; 300 exemples synthétiques. **Reste à faire par l'utilisateur** : revoir les 87 étiquettes avec
  `python -m stagepilot_ml.label` (aujourd'hui pré-étiquetées selon le guide, accord avec le tableau 2026 : 35/36).
- Dépend de : J1
- Parallélisable avec : J2
- Effort conseillé : high (données personnelles)

### [x] J4 — Baseline
- Livrable : découpage figé `ml/data/splits.json` ; `01_baseline.ipynb` (exploration, TF-IDF + régression logistique, validation croisée stratifiée, métriques, matrice de confusion, analyse d'erreurs, comparaison avec les règles actuelles) ; `ml/reports/baseline.json`.
- Critères vérifiables : notebook exécuté sans erreur ; tests du module d'évaluation.
- Commande de vérification : `make -C ml check && make -C ml notebooks`
- Résultat (87 vraies réponses, prédictions hors pli) : règles actuelles macro-F1 0,27 [0,23 – 0,32] ; TF-IDF
  synthétique seul 0,43 ; réel seul 0,35 ; **synthétique + réel 0,61 [0,54 – 0,68]**, exactitude 0,82 ; seuil
  « à vérifier » 0,35 (80 % des réponses classées seules, 90 % d'exactitude sur elles ; 7 erreurs sur 16 passent
  quand même le seuil). **Sans la classe `entretien`** (un seul exemple réel, qui pèse 0,20 de macro-F1 à lui seul) :
  règles 0,33, TF-IDF 0,52. Les 5 vraies `positive` sont ratées.
- Dépend de : J3
- Effort conseillé : medium

### [~] J5 — CamemBERT (Colab) — livré, exécution Colab à faire par l'utilisateur
- Livrable : `02_camembert.ipynb` (même découpage, early stopping, gel des couches basses, plusieurs graines) ; l'utilisateur l'exécute sur Colab ; `ml/reports/camembert.json` et tableau comparatif intégrés.
- Critères vérifiables : notebook valide (`nbformat`), cellules de chargement identiques à la baseline (même `splits.json`).
- Commande de vérification : `make -C ml check` (test de validité du notebook)
- Résultat : `stagepilot_ml/finetune.py` (boucle PyTorch explicite) testée de bout en bout sur un BERT minuscule
  (CPU, sans téléchargement) avec transformers 5.25 ; notebook prêt pour Colab ; fichier privé `colab_bundle.jsonl`
  produit. **Reste** : l'exécuter sur Colab (Hugging Face est inaccessible ici) et placer `camembert.json` dans
  `ml/reports/`.
- Dépend de : J4
- Parallélisable avec : J6, J7
- Effort conseillé : medium

### [x] J6 — Service FastAPI
- Livrable : `ml/service/` (`/predict`, `/health`), modèle exporté en JSON et prédit en Python pur, métadonnées de version, Dockerfile, CI qui entraîne un modèle sur le synthétique puis vérifie qu'il se charge et prédit.
- Critères vérifiables : tests pytest du service ; même prédiction que scikit-learn (test) ; `docker build` dans la CI.
- Commande de vérification : `make -C ml check`
- Résultat : modèle de 3,9 Mo, moins de 0,3 ms par réponse (0,18 à 0,29 ms en local), environ 40 Mo de mémoire ; prédiction identique à scikit-learn (10⁻⁹) ;
  jeton obligatoire ; pire texte piège traité en 0,06 s ; écart entraînement/service mesuré (87/87 même classe).
- Dépend de : J4
- Parallélisable avec : J5, J7
- Effort conseillé : medium

### [x] J7 — Intégration Laravel
- Livrable : interface `ReplyClassifier` (HTTP + faux pour les tests), job `ClassifyReplyJob`, colonnes de prédiction et de correction, badge + « à vérifier » + correction dans « Candidatures », config `ML_SERVICE_URL` / `ML_REVIEW_THRESHOLD`, export des corrections.
- Critères vérifiables : tests Pest (job, seuil, correction, service absent ou en panne sans casser la lecture des réponses, droits par utilisateur).
- Commande de vérification : `composer check`
- Résultat : 413 tests Pest verts ; migration annulée puis rejouée ; correction vérifiée côté service
  (`ReplyCorrector`) et pas seulement à l'écran ; démo avec badges, un « à vérifier » et une réponse corrigée.
- Dépend de : J2 (et le contrat d'API ci-dessus)
- Parallélisable avec : J5, J6
- Effort conseillé : high (schéma, file d'attente, droits)

### [~] J8 — Mise en ligne et livrables — livrables faits ; mise en ligne du service à faire par l'utilisateur
- Livrable : procédure alwaysdata (site Python + stockage du modèle hors Git), `ml/README.md`, schéma Mermaid, `APPRENDRE.md` complété, PR.
- Critères vérifiables : tous les critères de « terminé » repassés avec preuve.
- Commande de vérification : `composer check` + CI verte sur la PR
- Dépend de : J1 à J7
- Effort conseillé : medium

## Bilan de clôture (critères de « terminé », avec preuve)

| # | Critère | État | Preuve |
|---|---|---|---|
| 1 | `composer check` passe | fait | `composer test` : 413 tests Pest, Pint et PHPStan verts ; `ml/check.py` : ruff, mypy, 132 tests pytest verts |
| 2 | CI verte sur la PR | fait | PR #14, commit a90b090 : 7 jobs verts (Pest SQLite et MariaDB, Pint + PHPStan, audit Composer + npm, Python, service + Docker) |
| 3 | seules des données synthétiques et la doc sont versionnées dans `ml/data` | fait | `git ls-files ml/data` : `synthetic/`, `splits.json`, `.gitkeep` ; test `test_socle.py` |
| 4 | contrôle de fuite à zéro | fait | `make -C ml leak-check` : aucune fuite (91 réponses, fichiers publiés compris) ; historique de la branche scanné |
| 5 | notebooks exécutés avec le même découpage | partiel | 01 exécuté ; 02 prêt et testé sur un BERT minuscule, **à exécuter sur Colab** |
| 6 | macro-F1 baseline / CamemBERT / règles sur vraies données | partiel | règles 0,27, baseline 0,61 ; **CamemBERT après Colab** |
| 7 | le service répond à `/health` et `/predict`, la CI le vérifie | fait (local) | tests pytest du service, uvicorn + curl en local, job CI `service` ; **mise en ligne à faire** |
| 8 | job, badge, « à vérifier », correction | fait | tests Pest `ReplyClassificationTest`, `ReplyCheckerTest` |
| 9 | PR ouverte | fait | voir la PR de `ml/classification-reponses` |

Points bloqués, avec les options :
- **CamemBERT** : Hugging Face est inaccessible depuis le conteneur de développement. Options : l'exécuter sur Colab
  (prévu, environ 45 min) ; ou autoriser `huggingface.co` dans l'environnement et l'entraîner ici sur CPU (plusieurs
  heures).
- **Mise en ligne du service** : la documentation d'alwaysdata n'était pas accessible et aucun accès au serveur
  n'existe depuis cette session. La procédure (`deploy/README.md`) signale les points à vérifier dans le panneau.

## Décisions prises (et pourquoi)

- **Évaluation uniquement sur des vraies réponses.** Le synthétique (écrit par une IA) sert seulement à l'entraînement : un modèle testé sur du texte écrit par une IA mesurerait sa capacité à reconnaître ce style, pas de vraies réponses.
- **Citation retirée** : une réponse contient souvent notre candidature citée en dessous ; sans nettoyage, le modèle apprendrait notre propre texte.
- **Comparaison à trois** : règles actuelles (regex) / TF-IDF / CamemBERT. Le ML doit prouver qu'il fait mieux que l'existant.
- **Production légère** : la régression logistique est exportée en JSON (vocabulaire, IDF, coefficients) et prédite en Python pur ; un test garantit le même résultat que scikit-learn. Le service tient dans l'offre gratuite d'alwaysdata.
- **Pré-étiquetage par tes propres statuts** (tableau 2026) puis revue : les étiquettes viennent de toi, pas du modèle.
- **Mode apprentissage activé, parallélisme limité** (la consigne de reprise laissait `[oui / non]` vides) : apprentissage oui car le projet sert au dossier d'admission ; parallélisme seulement entre jalons qui ne touchent pas les mêmes fichiers (J2 ∥ J3, J5 ∥ J6 ∥ J7), pour limiter le coût en tokens.
- **Une seule commande de vérification, `composer check`** : Pint + PHPStan + Pest, puis `make -C ml check` (ruff + mypy + pytest). Le Stop hook ne lance que la partie concernée par les fichiers modifiés (PHP ou `ml/`) pour rester rapide.
- **J2 : le texte n'est téléchargé que pour une réponse rattachée, une fois, s'il fait moins de 500 Ko**, et seulement
  si son Message-ID est le même que celui lu dans la liste (un UID IMAP peut changer de message). `''` = téléchargé
  mais vide (tout était cité, ou trop gros), `null` = jamais téléchargé ; l'export ne garde que les textes non vides.
- **J3 : étiquettes à trois annotateurs** (humain > claude > tableau 2026), accord mesuré par le kappa de Cohen.
  Le kappa (0,49) est bas malgré 35 accords sur 36 : paradoxe du kappa avec une classe dominante.
- **J3 : extraction Gmail par des agents qui recopient le texte** (le connecteur Gmail n'est accessible que par
  appels d'outil) dans un format en blocs sans échappement JSON ; un bloc mal fermé fait échouer l'import au lieu
  de perdre un message.
- **J4 : validation croisée 5 plis stratifiée et groupée** (même fil, ou textes presque identiques : Jaccard des
  triplets de mots ≥ 0,6), test sur vraies réponses uniquement, `C` choisi sur le pli suivant. La première version du
  regroupement ne voyait que les doublons exacts : macro-F1 de 0,69, ramené à 0,61 une fois la fuite corrigée.
- **J4 : bootstrap stratifié** pour l'intervalle de confiance (chaque classe garde son effectif ; sinon l'unique
  entretien manque dans un tiers des tirages).
- **J4 : règles copiées telles quelles**, défauts compris (la référence est ce qui tournait vraiment).
- **J5 : même protocole que la baseline** (le pli de validation choisit le nombre d'époques, puis réentraînement
  sur entraînement + validation), **ensemble de 3 graines** pour le score et le test de McNemar, **règle de décision
  fixée à l'avance** (`evaluate.choose_production_model` : gain > 0,05 et p < 0,05). Boucle PyTorch plutôt que le
  Trainer de Transformers : chaque étape est explicable, et l'API du Trainer change entre versions.
- **J6 : modèle exporté en JSON, prédiction en Python pur**, aucune donnée réelle dans l'image Docker (modèle monté
  en lecture seule). Jeton obligatoire : sans `ML_API_TOKEN`, `/predict` répond 503 (sauf `ML_ALLOW_NO_TOKEN=1` en
  local). Le service masque emails, URL et téléphones avant de prédire, comme à l'entraînement.
- **J7 : la prédiction ne change jamais le statut** de la candidature ; la correction ne remplace pas la prédiction
  (les deux sont gardées et exportées pour réentraîner) ; job en file d'attente avec 3 essais, une panne du service
  ne bloque ni la lecture des réponses ni l'écran.
- **PHP 8.4 en local par Docker** (image officielle `php:8.4-cli`) : le conteneur de développement n'a que PHP 8.3 et ne peut pas télécharger les extensions `intl`, `gmp`, `zip`. Les tests locaux tournent sans elles ; la CI (PHP 8.4 complet, SQLite + MariaDB) reste la référence.

## Écarts avec le prompt d'origine (et pourquoi)

- **Pas de données réelles anonymisées dans Git** (le prompt l'autorisait) : le repo est public, et l'anonymisation automatique n'est jamais parfaite (ré-identification par le contexte : ville, métier, signature). `anonymized/` est donc ignoré aussi ; seuls le synthétique et des **statistiques agrégées** sont versionnés. Le modèle entraîné sur les vraies données n'est pas versionné non plus (son vocabulaire contient des mots des vrais mails).
- **Source des vraies données** : Gmail (recherche faite avec `stage-bts`) via le connecteur, car la base StagePilot ne contient pas le corps des réponses. `ml:export-replies` sert pour les réponses futures.
- **Bounces exclus** du classement ; `auto_reply` gardé comme filet de sécurité derrière les règles d'en-têtes.
- **Modèle servi : la baseline**, sauf si CamemBERT apporte un gain net (à décider en J5) : CamemBERT ne tient pas dans l'offre gratuite d'alwaysdata.
- **Branche** `ml/classification-reponses` comme demandé.
- `SPEC.md` et `CLAUDE.md` dans `ml/` : le `CLAUDE.md` racine est ignoré par Git (généré par Laravel Boost).
