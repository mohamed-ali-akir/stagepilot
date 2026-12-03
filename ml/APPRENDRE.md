# Apprendre avec ce projet

Une section par jalon : les choix importants (et ce qui a été écarté), une petite tâche à coder toi-même
avec le test qui la valide, et deux questions qu'un jury pourrait te poser.

## J1 — Socle et outillage

### Choix importants

1. **Une seule commande de vérification** (`composer check`, et `ml/check.py` pour Python). Écarté : laisser
   chaque outil à part. Avec une commande unique, la CI, le Stop hook et toi vérifiez exactement la même chose.
2. **Les règles de confidentialité sont dans des tests et des permissions, pas seulement dans une consigne.**
   `tests/test_socle.py` échoue si un fichier de `data/raw/` est suivi par Git ; `git add -f` est interdit.
   Écarté : « faire attention ». Une règle qui ne doit jamais être violée doit être vérifiée par une machine.
3. **Typage strict (mypy) dès le premier fichier.** Écarté : typer plus tard. En ML, beaucoup d'erreurs viennent
   de formes de données mal comprises (liste au lieu de tableau, chaîne au lieu d'entier) : le typage les attrape
   avant l'exécution.

### À toi de coder

Ajoute dans `stagepilot_ml/config.py` une fonction `label_index(label: str) -> int` qui renvoie la position
d'une classe dans `LABELS` et lève `ValueError` avec un message en français pour une classe inconnue.

Test qui la valide (à ajouter dans `tests/test_socle.py`) :

```python
import pytest
from stagepilot_ml.config import label_index

def test_label_index() -> None:
    assert label_index("entretien") == 0
    assert label_index("autre") == 4
    with pytest.raises(ValueError, match="inconnue"):
        label_index("peut-être")
```

### Questions possibles

- *Pourquoi fixer une graine aléatoire (`SEED = 42`) ?* Pour que deux exécutions donnent exactement les mêmes
  découpages et les mêmes résultats : sans ça, on ne sait pas si une différence vient d'un changement ou du hasard.
- *Pourquoi ne pas versionner les données, même anonymisées ?* Le dépôt est public, et l'anonymisation
  automatique n'est jamais parfaite (ré-identification par le contexte). Notion : **données personnelles, RGPD,
  minimisation**.

## J2 — Corps des réponses et export (Laravel)

### Choix importants

1. **Ne télécharger le texte que des réponses rattachées à une candidature.** Écarté : tout lire dans la boîte
   (plus simple, mais on stockerait les mails personnels de l'étudiant). C'est le principe de **minimisation** du RGPD.
2. **Retirer notre candidature citée sous la réponse** (`ReplyText::clean`). Sans ça, le modèle verrait nos propres
   phrases dans chaque exemple : on parle de **fuite d'information** (*data leakage*), le modèle apprendrait un indice
   qui n'a rien à voir avec la réponse de l'entreprise.
3. **Vérifier le Message-ID avant de garder un texte.** Un UID IMAP peut changer de message : sans cette vérification,
   on pourrait stocker le texte d'un autre mail. Écarté : faire confiance à l'UID.

### À toi de coder

Dans `app/Services/Mail/ReplyText.php`, ajoute la coupe au marqueur anglais « Sent from my iPhone » (ce qui suit est
une signature automatique, pas du texte utile). Test à ajouter dans `tests/Unit/ReplyTextTest.php` :

```php
it('cuts the mobile signature', function () {
    expect(ReplyText::clean("Merci, je reviens vers vous.\nSent from my iPhone"))->toBe('Merci, je reviens vers vous.');
});
```

### Questions possibles

- *Pourquoi stocker `''` et `null` différemment ?* `null` = jamais téléchargé (on ne sait rien), `''` = téléchargé
  mais rien d'utile (tout était cité, ou trop gros). Confondre « inconnu » et « vide » fausse les statistiques.
- *Qu'est-ce qu'une écriture atomique, et pourquoi l'export en fait une ?* Écrire dans un fichier temporaire puis le
  renommer : un export interrompu ne laisse jamais un fichier à moitié écrit qu'on prendrait pour complet.

## J3 — Données réelles, anonymisation, étiquetage, synthétique

### Choix importants

1. **Anonymisation en quatre passes, mesurée à la main.** Regex, dictionnaire, spaCy, noms inconnus. Le contrôle
   automatique ne trouve que ce qu'il connaît : la relecture a trouvé 16 fuites dans la première version. Écarté :
   croire le contrôle automatique sur parole. Notion : **précision et rappel d'un anonymiseur** (rater un nom = fuite ;
   trop remplacer = texte abîmé, et le modèle perd les mots utiles).
2. **Le synthétique ne sert qu'à l'entraînement.** Écarté : mélanger réel et synthétique dans le test. Un modèle peut
   apprendre le *style* d'une IA au lieu du *sens* ; l'évaluer sur ce style donnerait un score trop beau.
3. **Plusieurs annotateurs et le kappa de Cohen.** Les étiquettes viennent de toi (prioritaire), d'un pré-étiquetage
   suivant le guide, et de ton tableau 2026. Leur accord mesure la fiabilité des étiquettes : un modèle ne peut pas
   être plus juste que ses étiquettes.

### À toi de coder

Dans `stagepilot_ml/label.py`, ajoute `accuracy_between(first, second) -> float` : la part de réponses communes où
deux annotateurs sont d'accord (l'« accord observé », sans correction du hasard). Test :

```python
from stagepilot_ml.label import accuracy_between

def test_accuracy_between() -> None:
    assert accuracy_between({"1": "refus", "2": "autre"}, {"1": "refus", "2": "refus", "3": "x"}) == 0.5
```

Compare ensuite avec `--stats` : 97 % d'accord, mais kappa de 0,49. Pourquoi ? (Réponse dans `docs/donnees.md`.)

### Questions possibles

- *Votre kappa est de 0,49 alors que l'accord est de 97 % : vos étiquettes sont-elles fiables ?* Paradoxe du kappa :
  avec 35 refus sur 36, l'accord dû au hasard est déjà très élevé ; il faut regarder les désaccords eux-mêmes
  (un seul ici, expliqué).
- *Pourquoi ne pas avoir publié les données anonymisées ?* L'anonymisation automatique n'est jamais garantie
  (ré-identification par recoupement : ville, métier, taille de l'entreprise) et le dépôt est public. Notions :
  **pseudonymisation vs anonymisation** (RGPD), ré-identification.

## J4 — Modèle de référence (TF-IDF + régression logistique)

### Choix importants

1. **Validation croisée groupée, pas un simple découpage 80/20.** Avec 87 réponses, un test de 17 réponses
   contiendrait peut-être zéro entretien. Et les copies presque identiques d'un même message automatique doivent
   rester du même côté : la première version du regroupement les séparait, et le score était **trop beau (0,69 au
   lieu de 0,61)**. Notion : **fuite de données** (*data leakage*).
2. **Macro-F1 plutôt qu'exactitude.** Répondre « refus » à tout donne déjà 70 % d'exactitude, mais un macro-F1 de
   0,16. Notions : **précision, rappel, F1, déséquilibre des classes**.
3. **Intervalle de confiance par bootstrap stratifié.** Le score exact est incertain avec si peu de données ; le
   bootstrap montre de combien il bouge. Écarté : annoncer un chiffre seul, à la deuxième décimale.

### À toi de coder

Ajoute dans `stagepilot_ml/evaluate.py` une fonction `majority_baseline(y_true) -> dict` qui renvoie le `report()`
d'un « modèle » qui répond toujours la classe la plus fréquente. Test :

```python
from stagepilot_ml.evaluate import majority_baseline

def test_majority_baseline() -> None:
    result = majority_baseline(["refus", "refus", "refus", "autre"])
    assert result["accuracy"] == 0.75
    assert result["par_classe"]["autre"]["rappel"] == 0.0
```

Puis ajoute sa ligne dans le tableau de la section 4 du notebook : c'est le score minimal à battre.

### Questions possibles

- *Qu'est-ce que TF-IDF ? Pourquoi « IDF » ?* Un poids par mot : fréquent dans ce texte (TF) mais rare dans les autres
  (IDF). « Bonjour », présent partout, ne distingue rien ; « disponibilités » distingue beaucoup.
- *Pourquoi votre score a-t-il baissé après une correction ? N'est-ce pas un échec ?* Non : le premier score était
  faux (fuite entre entraînement et test). Un score plus bas mais juste vaut mieux qu'un score flatteur. Notions :
  **validation croisée, fuite de données, groupes**.

## J5 — CamemBERT (apprentissage par transfert)

### Choix importants

1. **Affiner un modèle pré-entraîné plutôt qu'en entraîner un.** CamemBERT a appris le français sur 138 Go de
   texte ; on n'adapte que ses couches hautes à notre tâche. Écarté : un réseau entraîné de zéro (impossible avec
   quelques centaines d'exemples). Notion : **apprentissage par transfert**.
2. **Les protections contre le surapprentissage** : gel des 6 couches basses, arrêt précoce sur la validation,
   petit taux d'apprentissage, pénalité sur les poids, poids des classes. Notion : **surapprentissage** (le modèle
   apprend l'entraînement par cœur ; la perte de validation remonte pendant que celle d'entraînement baisse).
3. **Une comparaison honnête** : mêmes plis, mêmes réponses, mêmes données vues (réentraînement sur entraînement +
   validation, comme la baseline), ensemble de 3 graines, test de McNemar, et une **règle de décision écrite avant
   de voir les résultats**. Écarté : comparer le meilleur run de CamemBERT au score moyen de la baseline.

### À toi de coder

Dans `stagepilot_ml/evaluate.py`, ajoute `relative_cost(baseline_ms: float, candidate_ms: float) -> float`, qui
renvoie combien de fois le candidat est plus lent. Puis, dans la section 8 du notebook, affiche « CamemBERT est N fois
plus lent par réponse ». Test :

```python
from stagepilot_ml.evaluate import relative_cost

def test_relative_cost() -> None:
    assert relative_cost(0.5, 50.0) == 100.0
```

### Questions possibles

- *Pourquoi geler des couches ?* Moins de paramètres à ajuster sur peu d'exemples, donc moins de surapprentissage ;
  les couches basses portent des connaissances générales de la langue, utiles telles quelles.
- *CamemBERT fait mieux de 0,03 : pourquoi ne pas le mettre en production ?* Parce que l'écart n'est pas démontré
  (McNemar), que l'intervalle de confiance est large, et qu'il coûte des centaines de fois plus cher en mémoire et
  en temps. Notions : **significativité, compromis performance / coût, règle de décision fixée à l'avance**.

## J6 — Service de prédiction (FastAPI)

### Choix importants

1. **Pas de scikit-learn en production.** Le modèle est exporté en JSON et la prédiction refaite en Python pur
   (TF-IDF, normalisation, softmax), avec un test qui compare à scikit-learn à 10⁻⁹ près. Résultat : 3,9 Mo,
   moins de 0,3 ms par réponse, environ 40 Mo de mémoire, de quoi tenir dans un hébergement gratuit. Écarté : `joblib` + scikit-learn
   (dépendances lourdes, et un fichier pickle qui peut exécuter du code au chargement).
2. **Sécurité d'un service exposé** : jeton obligatoire (comparé en temps constant), taille des textes bornée,
   expressions régulières sans retour arrière quadratique (une relecture a trouvé qu'un texte piège de 12 000
   caractères bloquait le service 7 secondes : c'est un **déni de service par expression régulière**, ReDoS).
3. **Même préparation du texte qu'à l'entraînement** : le service masque emails, URL et téléphones comme
   l'anonymiseur. L'écart restant (noms en clair) a été **mesuré** : 87 réponses sur 87 gardent la même classe.
   Notion : *training-serving skew*.

### À toi de coder

Ajoute à `service/app.py` un endpoint `GET /version` qui renvoie le contenu de `models/model.meta.json` (date,
données, métriques), et 404 s'il n'existe pas. Test à ajouter dans `service/tests/test_service.py` :

```python
def test_version(client: TestClient) -> None:
    assert client.get("/version").status_code in (200, 404)
```

(Puis rends le test plus précis en écrivant un faux `model.meta.json` dans un dossier temporaire.)

### Questions possibles

- *Pourquoi ne pas avoir mis le modèle dans Git ?* Son vocabulaire vient des vrais mails (données personnelles) et le
  dépôt est public ; seules ses métadonnées (version, date, empreinte SHA-256, métriques) sont versionnées. Notion :
  **versionnement de modèle**, traçabilité.
- *Comment savez-vous que votre réécriture en Python donne le même résultat que scikit-learn ?* Un test compare les
  probabilités sur une centaine de textes, cas limites compris (texte vide, accents, ligatures, émojis).

## J7 — Intégration dans StagePilot

### Choix importants

1. **Une interface et un faux pour les tests** (`ReplyClassifier`, `FakeReplyClassifier`) : aucun test n'appelle le
   réseau, et un service absent (`NullReplyClassifier`) laisse le site tel qu'avant.
2. **File d'attente** : la prédiction se fait en arrière-plan, avec 3 essais ; une panne ne bloque ni la lecture
   des réponses ni l'écran. Notion : **traitement asynchrone, résilience**.
3. **La correction ne remplace pas la prédiction** : on garde les deux, pour mesurer les erreurs du modèle en
   production et réentraîner. Notion : **boucle de rétroaction** (*human in the loop*).

### Questions possibles

- *Que se passe-t-il si le service ML tombe ?* Le job réessaie 3 fois, puis note l'échec dans le journal ;
  l'étudiant voit sa réponse sans badge, rien d'autre ne change.
- *Comment empêchez-vous un étudiant de corriger la réponse d'un autre ?* La requête part de l'utilisateur connecté,
  et le service `ReplyCorrector` revérifie le propriétaire (testé).

## J8 — Livrables

Ce qu'il faut savoir présenter en 3 minutes : le problème, le protocole (vraies réponses uniquement, plis groupés),
le tableau des résultats avec ses intervalles, la fuite corrigée (0,69 → 0,61), la règle de décision CamemBERT, et
les limites (1 entretien réel, étiquettes à relire).

## Questions qu'un jury peut poser (et notions à maîtriser)

| Question | Notions |
|---|---|
| Pourquoi le macro-F1 et pas l'exactitude ? | précision, rappel, F1, moyenne macro / pondérée, **déséquilibre des classes** |
| Votre modèle a 82 % d'exactitude : c'est bien ? | **référence naïve** (« refus » à tout = 70 %), comparaison à une baseline |
| Qu'est-ce que TF-IDF ? Que fait la régression logistique ? | sac de mots, n-grammes, IDF, modèle linéaire, softmax, régularisation (`C`) |
| Pourquoi une validation croisée, et pourquoi « groupée » ? | **validation croisée**, stratification, **fuite de données**, quasi-doublons |
| Votre score a baissé de 0,69 à 0,61 : expliquez. | fuite de données, groupes, honnêteté de l'évaluation |
| Que vaut votre score avec 87 exemples ? | **intervalle de confiance**, bootstrap, variance de l'estimation |
| Pourquoi des données synthétiques ? Quels risques ? | **augmentation de données**, décalage de distribution (*domain shift*), évaluation sur le réel seulement |
| Comment avez-vous étiqueté ? Vos étiquettes sont-elles fiables ? | guide d'annotation, **accord inter-annotateurs**, kappa de Cohen, paradoxe du kappa |
| Qu'est-ce que le surapprentissage ? Comment l'avez-vous évité ? | **surapprentissage**, régularisation, arrêt précoce, gel de couches, courbes d'apprentissage |
| Qu'est-ce que le fine-tuning de CamemBERT ? | **apprentissage par transfert**, modèle pré-entraîné, tokenisation en sous-mots, tête de classification |
| CamemBERT est meilleur de 0,03 : pourquoi ne pas le garder ? | **significativité** (McNemar, p-value), coût (taille, latence, hébergement), règle fixée à l'avance |
| Comment choisissez-vous le seuil « à vérifier » ? | probabilité, **calibration**, compromis couverture / exactitude |
| Comment avez-vous protégé les données personnelles ? | **RGPD** (minimisation, finalité), pseudonymisation vs anonymisation, ré-identification |
| Votre anonymisation est-elle fiable ? | précision / rappel d'un anonymiseur, audit manuel, tests de non-régression |
| Comment le modèle passe-t-il en production ? | API REST, sérialisation, **versionnement de modèle**, conteneur Docker, jeton d'accès |
| Le modèle va-t-il se dégrader avec le temps ? | **dérive des données** (*data drift*), corrections des utilisateurs, réentraînement |
| Que feriez-vous avec plus de temps ? | plus de données étiquetées, relecture humaine, calibration, distillation / ONNX |
