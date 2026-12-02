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

1. `make -C ml check` (ruff + mypy + pytest) passe en local et dans la CI.
2. `composer test` (Pint + PHPStan + Pest) passe dans la CI, sur SQLite et MariaDB.
3. `git ls-files ml/data` ne liste que `synthetic/`, des `.gitkeep` et la doc ; un test vérifie que `raw/` et `anonymized/` sont ignorés.
4. Un contrôle automatique de fuite (`python -m stagepilot_ml.anonymize --check`) ne trouve ni email, ni téléphone, ni URL, ni nom d'entreprise connu dans les données anonymisées.
5. Les deux notebooks s'exécutent de bout en bout (`01` ici, `02` sur Colab) avec le même découpage (`ml/data/splits.json`).
6. `ml/README.md` donne les macro-F1 baseline / CamemBERT / règles actuelles, sur les **vraies** données de test.
7. Le service répond à `/health` et `/predict` (tests pytest + vérification dans la CI qu'un modèle se charge et prédit).
8. Une nouvelle réponse dans StagePilot déclenche le job, la prédiction s'affiche en badge, « à vérifier » sous le seuil, la correction est enregistrée (tests Pest).
9. PR ouverte depuis `ml/classification-reponses` vers `main`, avec résumé.

## Jalons

### J1 — Socle Python
- Livrable : `ml/` (pyproject, paquet `stagepilot_ml`, ruff, mypy, pytest, `Makefile`), `.gitignore` des données, `ml/CLAUDE.md`, workflow `.github/workflows/ml.yml`.
- Critères : un test passe ; `raw/`, `anonymized/`, `models/` ignorés.
- Vérification : `make -C ml check`

### J2 — Corps des réponses et export (Laravel)
- Livrable : migration `replies.body` (texte, nullable) ; `GmailMailbox` télécharge le corps texte **seulement** pour une réponse rattachée à une candidature, coupé à 10 000 caractères, citation de notre candidature retirée ; commande `ml:export-replies` → `ml/data/raw/replies.jsonl`.
- Critères : tests Pest (corps borné, citation retirée, export JSONL, aucun corps pour les mails non rattachés).
- Vérification : `composer test` (CI)

### J3 — Données réelles, anonymisation, étiquetage, synthétique
- Livrable : extraction Gmail (ici, en lecture seule) → `raw/` ; `anonymize.py` (regex + spaCy `fr_core_news_md` + dictionnaire des entreprises contactées) → `anonymized/` ; `label` (CLI) pré-rempli avec tes statuts du tableau `prospects_chalon.xlsx` ; jeu synthétique 300 exemples (60 par classe) + fiche de données.
- Critères : contrôle de fuite à zéro ; tests de l'anonymiseur (cas pièges) ; étiquettes revues.
- Vérification : `make -C ml check && python -m stagepilot_ml.anonymize --check`

### J4 — Baseline
- Livrable : découpage figé `splits.json` ; `01_baseline.ipynb` (exploration, TF-IDF + régression logistique, validation croisée stratifiée, métriques, matrice de confusion, analyse d'erreurs, comparaison avec les règles actuelles) ; `reports/baseline.json`.
- Vérification : `make -C ml notebooks` (exécution sans erreur) + tests du module d'évaluation.

### J5 — CamemBERT (Colab)
- Livrable : `02_camembert.ipynb` (même découpage, early stopping, gel des couches basses, plusieurs graines) ; tu l'exécutes sur Colab, j'intègre `reports/camembert.json` et le tableau comparatif.
- Vérification : notebook validé par `nbformat` + exécution Colab (par toi).

### J6 — Service FastAPI
- Livrable : `ml/service/` (`/predict`, `/health`), modèle exporté en JSON avec inférence en Python pur (pas de scikit-learn en production), métadonnées de version, Dockerfile, CI qui entraîne un modèle sur le synthétique puis vérifie qu'il se charge et prédit.
- Vérification : `make -C ml check` (inclut les tests du service) + `docker build` dans la CI.

### J7 — Intégration Laravel
- Livrable : interface `ReplyClassifier` (HTTP + faux pour les tests), job `ClassifyReplyJob`, colonnes de prédiction et de correction, badge + « à vérifier » + correction dans « Candidatures », config `ML_SERVICE_URL` / `ML_REVIEW_THRESHOLD`, et export des corrections.
- Vérification : `composer test` (CI)

### J8 — Mise en ligne et livrables
- Livrable : procédure alwaysdata (site Python + stockage du modèle hors Git), `ml/README.md`, schéma Mermaid, PR.
- Vérification : tous les critères de « terminé » repassés avec preuve.

## Décisions prises (et pourquoi)

- **Évaluation uniquement sur des vraies réponses.** Le synthétique (écrit par une IA) sert seulement à l'entraînement : un modèle testé sur du texte écrit par une IA mesurerait sa capacité à reconnaître ce style, pas de vraies réponses.
- **Citation retirée** : une réponse contient souvent notre candidature citée en dessous ; sans nettoyage, le modèle apprendrait notre propre texte.
- **Comparaison à trois** : règles actuelles (regex) / TF-IDF / CamemBERT. Le ML doit prouver qu'il fait mieux que l'existant.
- **Production légère** : la régression logistique est exportée en JSON (vocabulaire, IDF, coefficients) et prédite en Python pur ; un test garantit le même résultat que scikit-learn. Le service tient dans l'offre gratuite d'alwaysdata.
- **Pré-étiquetage par tes propres statuts** (tableau 2026) puis revue : les étiquettes viennent de toi, pas du modèle.

## Écarts avec le prompt d'origine (et pourquoi)

- **Pas de données réelles anonymisées dans Git** (le prompt l'autorisait) : le repo est public, et l'anonymisation automatique n'est jamais parfaite (ré-identification par le contexte : ville, métier, signature). `anonymized/` est donc ignoré aussi ; seuls le synthétique et des **statistiques agrégées** sont versionnés. Le modèle entraîné sur les vraies données n'est pas versionné non plus (son vocabulaire contient des mots des vrais mails).
- **Source des vraies données** : Gmail (recherche faite avec `stage-bts`) via le connecteur, car la base StagePilot ne contient pas le corps des réponses. `ml:export-replies` sert pour les réponses futures.
- **Bounces exclus** du classement ; `auto_reply` gardé comme filet de sécurité derrière les règles d'en-têtes.
- **Modèle servi : la baseline**, sauf si CamemBERT apporte un gain net (à décider en J5) : CamemBERT ne tient pas dans l'offre gratuite d'alwaysdata.
- **Branche** `ml/classification-reponses` comme demandé.
- `SPEC.md` et `CLAUDE.md` dans `ml/` : le `CLAUDE.md` racine est ignoré par Git (généré par Laravel Boost).
