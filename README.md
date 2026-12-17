# StagePilot

[![tests](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/tests.yml/badge.svg)](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/tests.yml)
[![security](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/security.yml/badge.svg)](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/security.yml)
[![démo en ligne](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/surveillance.yml/badge.svg)](https://github.com/mohamed-ali-akir/stagepilot/actions/workflows/surveillance.yml)

[![Parcours de la démo : accueil, tableau de bord, accroches à valider, candidatures, suivi, statistiques](docs/captures/stagepilot-demo.gif)](https://akir.alwaysdata.net)

*Parcours de la [démo publique](https://akir.alwaysdata.net) en 15 secondes (données fictives).*

Application web Laravel qui automatise la recherche de stage d'un étudiant : elle trouve les entreprises autour de lui, prépare une candidature personnalisée **et vérifiée** pour chacune, l'envoie depuis son Gmail après validation, puis suit les réponses.

Projet de BTS SIO option SLAM.

**▶ Essayer : https://akir.alwaysdata.net** → bouton « Essayer la démo » (sans inscription, données fictives, aucun mail envoyé).

![Page d'accueil](docs/screenshots/accueil.png)

| Tableau de bord | Accroches à valider | Suivi des candidatures |
|---|---|---|
| ![Tableau de bord](docs/screenshots/tableau-de-bord.png) | ![À valider](docs/screenshots/a-valider.png) | ![Candidatures](docs/screenshots/candidatures.png) |

| Suivi des réponses en colonnes (Vue 3, glisser-déposer) | Statistiques (Vue 3, graphiques SVG) |
|---|---|
| ![Suivi des réponses](docs/screenshots/suivi-vue.png) | ![Statistiques](docs/screenshots/statistiques-vue.png) |

## Ce que fait l'application

L'étudiant remplit un questionnaire (formation, dates de stage, adresse, expériences, compétences, CV). Ensuite, chaque jour :

1. **8 h – préparation** : recherche des entreprises du secteur dans son rayon (API publique `recherche-entreprises.api.gouv.fr`, filtrée sur les codes NAF de sa formation ; en SISR, aussi les organisations de 20 salariés ou plus de tout secteur, pour leur service informatique), de leur site web (gardé seulement s'il affiche le SIREN ou l'adresse) et de leur email ;
2. **accroche vérifiée** : une phrase personnalisée par entreprise, accompagnée d'un **extrait copié du site** que l'application retrouve elle-même sur la page, plus des règles d'honnêteté (pas de « seul », « expert », « j'ai développé »…) ;
3. **validation** : l'étudiant relit, corrige ou écarte chaque accroche (aucune accroche ne part sans cette relecture) ;
4. **9 h – envoi** depuis son Gmail : 20 par jour au maximum, 1 à 3 minutes d'écart, jamais le week-end ni les jours fériés (calculés pour chaque année), une seule relance à 7 jours ;
5. **réponses** : lecture IMAP (en lecture seule), tri des réponses automatiques et des adresses invalides, **brouillon de réponse** préparé dans Gmail (jamais envoyé) ;
6. un **résumé** par mail chaque matin.

![Liste des candidatures de la démo, avec leur statut](docs/captures/stagepilot-candidatures.png)

## Résultats réels : ma propre recherche de stage

Avant StagePilot, j'ai mené ma recherche de stage de 2e année avec des scripts Python (dépôt privé
`stage-bts`, archivé) qui faisaient déjà ce que StagePilot propose : prospection, candidatures
personnalisées envoyées depuis Gmail, relances, tri des réponses et résumé quotidien.
Bilan compté dans ma boîte mail, campagne du 9 au 23 octobre 2026 :

| Mesure | Valeur |
|---|---|
| Candidatures envoyées | 263 (environ 260 organismes) |
| Relances | 67 |
| Messages non remis | 8 |
| Réponses écrites par une personne | 69 (environ 26 %), dont environ 59 refus |
| Réponses positives | 3 : un accord de stage écrit, deux propositions d'échange |
| Issue | **stage obtenu** (du 4 janvier au 12 février 2027) dans une entreprise contactée par les scripts ; envois arrêtés automatiquement le 26/10 |

Ce que cette campagne m'a appris se retrouve dans StagePilot : chaque candidature est validée
avant envoi, et les réponses sont classées automatiquement.

## Architecture

```mermaid
flowchart LR
    subgraph Navigateur
        UI["Écrans Livewire + Flux UI<br/>(Dashboard, À valider, Candidatures, Questionnaire)"]
        VUE["Module Vue 3<br/>(Suivi en colonnes, Statistiques)"]
    end
    subgraph Laravel
        VUE -- "fetch JSON" --> API["API REST /api/v1<br/>Sanctum · Policy · Resources"]
        API --> S
        UI --> S["Services métier<br/>CompanySearch, WebsiteFinder, EmailFinder,<br/>ApplicationPreparer, ApplicationSender, ReplyChecker"]
        SCH["Planificateur<br/>8 h préparation · 9 h routine · 2 h 30 sauvegarde · 3 h démo"] --> J["File d'attente<br/>(jobs en base)"]
        J --> S
        S --> H["HookGenerator<br/>(patron Strategy)"]
        S --> M["Mailbox<br/>(interface)"]
        S --> DB[("MariaDB<br/>Eloquent")]
        J --> C["ClassifyReplyJob → ReplyClassifier<br/>(interface)"]
    end
    S --> GOUV["API de l'État<br/>recherche-entreprises · api-adresse"]
    H --> IA["Modèle de phrases · Groq · Ollama · Mistral · Claude"]
    M --> G["Gmail<br/>SMTP + IMAP"]
    C -- "HTTPS · POST /predict<br/>(jeton Bearer)" --> ML["Service de classement<br/>FastAPI (ml/service), facultatif"]
```

- **Services** : toute la logique métier est dans `app/Services`, les écrans Livewire ne font qu'appeler ces services.
- **Interfaces** : Gmail (`Mailbox`), l'écriture des accroches (`HookGenerator`) et le classement des réponses (`ReplyClassifier`) sont derrière des interfaces. En test, on les remplace par des faux : aucun mail n'est envoyé, aucune IA n'est appelée.
- **Deux fronts** : Livewire pour les formulaires et les listes (rendu côté serveur), Vue 3 pour le suivi en colonnes et les statistiques (rendu côté navigateur, données via l'API).
- **Tâches de fond** : la préparation et les envois espacés passent par la file d'attente de Laravel, déclenchée par le planificateur (une tâche cron toutes les 10 minutes en production). Si une longue préparation occupe la tâche à 8 h ou à 9 h, l'étape part au passage suivant, une seule fois par jour ; la sauvegarde (2 h 30) et la remise à zéro de la démo (3 h) suivent la même règle.

### Cycle de vie d'une candidature

```mermaid
stateDiagram-v2
    [*] --> pending_review : entreprise trouvée
    pending_review --> ready : accroche validée
    pending_review --> ignored : écartée / hors sujet
    ready --> sent : envoi à 9 h
    sent --> followed_up : relance à 7 jours
    sent --> reply_received : réponse lue (IMAP)
    followed_up --> reply_received
    reply_received --> interview
    reply_received --> positive
    reply_received --> negative
    interview --> internship_secured
    positive --> internship_secured
    internship_secured --> [*] : plus aucun envoi
```

### Modèle de données

```mermaid
erDiagram
    USER ||--|| PROFILE : "a"
    PROGRAM ||--o{ PROFILE : "suivie dans"
    PROGRAM }o--o{ NAF_CODE : "cible (priorité)"
    USER ||--o{ EXPERIENCE : "a"
    USER }o--o{ SKILL : "maîtrise (niveau)"
    USER ||--o{ JOB_APPLICATION : "envoie"
    COMPANY ||--o{ JOB_APPLICATION : "reçoit"
    JOB_APPLICATION ||--o{ SENT_EMAIL : "produit"
    JOB_APPLICATION ||--o{ REPLY : "reçoit"
    USER ||--o{ ACTIVITY_LOG : "journalise"
```

Détail des attributs, cardinalités, règles de gestion et MLD : [docs/MCD.md](docs/MCD.md).

## Classement automatique des réponses (machine learning)

Un module de machine learning classe chaque réponse d'entreprise (entretien, intérêt, refus, réponse automatique,
autre) : badge dans « Candidatures », « à vérifier » quand le modèle hésite, correction en un clic. Modèle TF-IDF +
régression logistique servi par un microservice FastAPI ; macro-F1 de 0,61 sur 87 vraies réponses, contre 0,27 pour
les règles écrites à la main. Données, méthode, résultats et limites : **[ml/README.md](ml/README.md)**.

## API REST

Une API versionnée `/api/v1` (Laravel Sanctum : cookie de session ou jeton personnel) expose les candidatures, les entreprises et les statistiques, avec pagination, validation, droits par Policy et limite de 60 requêtes par minute. Documentation : [docs/API.md](docs/API.md).

## Choix techniques

| Choix | Pourquoi |
|---|---|
| **Laravel 13 + Livewire 4** | Un seul langage (PHP) pour le serveur et la plupart des écrans interactifs. |
| **Vue 3 (deux pages)** | Le suivi par glisser-déposer et les graphiques sont des écrans très interactifs, côté navigateur : un petit module Vue qui consomme l'API, sans réécrire le reste de l'application. Graphiques dessinés en SVG et glisser-déposer natif du navigateur, sans bibliothèque. |
| **API REST + Sanctum** | Les données deviennent utilisables par un front JavaScript, un script ou une appli mobile, avec les mêmes règles métier (`ApplicationStatusChanger`) et les mêmes droits (`JobApplicationPolicy`). |
| **Eloquent + migrations** | Clés étrangères, contraintes d'unicité (une candidature par étudiant et par entreprise, `Message-ID` unique), suppressions en cascade. |
| **File d'attente + planificateur** | Les envois sont espacés de 1 à 3 minutes sans bloquer la page ; tout se déclenche seul à heure fixe. |
| **Chiffrement** | Le mot de passe d'application Gmail est stocké chiffré (cast `encrypted`), jamais affiché. |
| **Patron Strategy** | Le moteur des accroches se choisit dans `.env` sans toucher au code ; tous passent la même vérification. |
| **MariaDB en production, SQLite en local** | MariaDB (famille MySQL) chez alwaysdata ; SQLite pour développer sans rien installer. Les mêmes tests passent sur les deux (CI). Migration des données sans perte : [deploy/sqlite_to_mysql.php](deploy/sqlite_to_mysql.php). |
| **Inscription sur invitation + démo** | En ligne, personne ne peut créer de compte pour envoyer des mails ; la démo permet quand même de tout voir. |

### Qui écrit les accroches ? (`HOOK_PROVIDER`)

| Moteur | Coût | Résultat du test sur 9 vraies entreprises |
|---|---|---|
| `template` (par défaut) | gratuit, sans IA | honnête mais générique |
| `groq` (gpt-oss-120b) | gratuit (limite ~2/min) | le meilleur gratuit, exagère parfois le rôle de l'étudiant : relecture obligatoire |
| `ollama` (IA locale) | gratuit | invente des faits : relecture obligatoire |
| `claude` / `mistral` | payants | `claude` : le plus précis |

## Sécurité

L'application a fait l'objet d'un **audit de sécurité** selon l'OWASP Top 10 (2021) : 12 failles trouvées
(aucune critique ni haute, 8 moyennes, 4 faibles), 9 corrigées avec un test automatique chacune, 3 laissées en
recommandation. Rapport complet : [docs/OWASP.md](docs/OWASP.md). Pour signaler une
vulnérabilité : [SECURITY.md](SECURITY.md).

Audit OWASP Top 10 (2025) assisté par IA : [docs/OWASP.md](docs/OWASP.md), revue IA sur chaque PR
([`.github/workflows/audit-ia.yml`](.github/workflows/audit-ia.yml)).

- **En-têtes HTTP** sur chaque réponse : Content-Security-Policy avec un nonce par requête (compatible
  Livewire et Vue), HSTS, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`.
- **Comptes** : limitation de débit sur tous les formulaires (connexion, inscription, réinitialisation,
  confirmation du mot de passe) ; « mot de passe oublié » ne dit jamais si un compte existe ; un changement
  de mot de passe ferme les sessions des autres appareils ; les liens envoyés par mail partent toujours de
  `APP_URL`.
- **Fichiers** : seul un CV en PDF de 5 Mo au plus est accepté, dès l'envoi temporaire ; aucune route
  publique vers le disque privé.
- **API** : CORS fermé par défaut, jetons limités à un an au plus.

**Pipeline DevSecOps** ([`.github/workflows/security.yml`](.github/workflows/security.yml)) : à chaque pull
request, à chaque push sur `main` et chaque lundi, quatre contrôles tournent et échouent sur une faille haute
ou critique. Leurs rapports sont publiés en artefacts.

| Contrôle | Outil | Ce qu'il cherche |
|---|---|---|
| Analyse statique (SAST) | Semgrep | Injections, XSS, configuration risquée dans le code PHP et JavaScript |
| Dépendances (SCA) | `composer audit`, `npm audit`, `pip-audit` (module `ml/`) | Vulnérabilités connues dans les paquets (toute faille Python connue bloque : `pip-audit` ne donne pas de gravité) |
| Secrets | Gitleaks | Clés ou mots de passe dans les fichiers et dans tout l'historique git |
| Analyse dynamique (DAST) | OWASP ZAP baseline | En-têtes, cookies et formulaires de l'application démarrée dans la CI (jamais le site en ligne) |

## Garde-fous de l'application

- Chaque étudiant ne voit et ne modifie que ses propres candidatures (requêtes limitées à l'utilisateur connecté, testé).
- Au maximum 2 candidatures de la plateforme par entreprise et par mois ; « Ne pas contacter » arrête les envois de l'étudiant vers cette entreprise, et la bloque pour tous dès que deux étudiants l'ont choisi (l'étudiant peut revenir sur ce choix depuis « Candidatures »).
- Les envois sont **en pause** à la création du compte ; le statut « stage obtenu » arrête tout.
- L'accroche est revérifiée juste avant chaque envoi.
- **Texte des sites traité comme non fiable** : dans le prompt, il est balisé comme une donnée et jamais comme une consigne (injection de prompt), et toute accroche écrite par une IA attend la relecture de l'étudiant.
- **Pages téléchargées** : certificat TLS toujours vérifié ; adresses privées ou locales refusées, redirections comprises (SSRF) ; curl se connecte à l'IP vérifiée, sans redemander au DNS (DNS rebinding) ; taille bornée à 2 Mo, page décompressée comprise, et cache borné.
- **Boîte Gmail** : lecture bornée aux en-têtes des 300 messages les plus récents. Le corps n'est lu que dans deux cas : une erreur de remise de moins de 1 Mo (pour trouver l'adresse refusée, rien n'est gardé), et une réponse rattachée à une candidature (réponse ou réponse automatique, jamais les autres mails), une seule fois et si elle fait moins de 500 Ko. De cette réponse, seul le texte est gardé : notre candidature citée en dessous est retirée, il est coupé à 10 000 caractères, stocké pour le classement des réponses et supprimé avec le compte. `ml:export-replies` peut le copier vers le poste de l'administrateur pour entraîner le modèle (fichier lisible par son seul propriétaire, jamais versionné) ; un compte supprimé disparaît de l'export suivant.
- **API** : les jetons personnels expirent (30 jours par défaut) ; la lecture demande le droit `read`, le changement de statut le droit `write` (`--read-only` pour un jeton de lecture seule).
- **Compte démo** : 4 verrous indépendants empêchent tout envoi (pas de mot de passe Gmail, `canSendEmails()`, tâches du matin qui l'ignorent, `GmailMailbox` qui le refuse) ; paramètres du compte bloqués ; remise à zéro chaque nuit.
- Protection CSRF, mots de passe hachés, double authentification et clés d'accès (Fortify).

## Installation

```bash
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
php artisan migrate --seed          # tables + formations et codes NAF
php artisan stagepilot:demo-reset   # (facultatif) le compte démo
```

Dans `.env` : `HOOK_PROVIDER` (et la clé du moteur choisi), `INVITED_EMAILS` (adresses autorisées à s'inscrire, séparées par des virgules ; **vide = inscription ouverte à tous**, pratique en local mais à ne jamais laisser vide en ligne), `MAIL_MAILER`.

```bash
php artisan serve          # l'application, sur http://localhost:8000
php artisan queue:work     # les tâches en arrière-plan (préparation, envois espacés)
php artisan schedule:work  # le planning : 8 h préparation, 9 h routine, 2 h 30 sauvegarde, 3 h démo, 4 h jetons expirés
```

| Commande | Effet |
|---|---|
| `php artisan stagepilot:prepare --user=1 --now` | Prépare les prochaines candidatures d'un étudiant, tout de suite |
| `php artisan stagepilot:morning --user=1` | Lit les réponses, programme les envois du jour, envoie le résumé |
| `php artisan stagepilot:demo-reset` | Remet le compte démo à zéro |
| `php artisan stagepilot:backup` | Sauvegarde la base (fichier `.sql.gz` daté, les 14 derniers sont gardés ; lancée chaque nuit à 2 h 30) |
| `php artisan ml:classify-replies` | Envoie au service de classement les réponses pas encore classées (`--force` : toutes, sauf les corrigées) |
| `php artisan stagepilot:api-token etudiant@example.com --read-only` | Crée un jeton d'API personnel (affiché une seule fois, 30 jours par défaut) : voir [docs/API.md](docs/API.md) |
| `php artisan ml:export-replies --user=1` | Exporte le texte des réponses (hors adresses invalides) en JSON Lines dans `ml/data/raw/replies.jsonl`, ignoré par Git (`--output=` pour un autre fichier) |

Mise en ligne (alwaysdata) : [deploy/README.md](deploy/README.md).

## Tests et qualité

```bash
php artisan test        # 598 tests Pest (Gmail, les IA et le DNS sont simulés)
composer lint:check     # style de code (Laravel Pint)
composer types:check    # analyse statique (PHPStan / Larastan, niveau 7)
```

**GitHub Actions** lance à chaque push sur `main` et sur chaque pull request : les tests sur SQLite, **les mêmes tests sur MariaDB 11.8** (la base de la production), le style de code, l'analyse statique et l'audit des dépendances (`composer audit`, `npm audit`) (badge en haut de page). Un workflow de surveillance interroge la démo (`/up` et la page d'accueil) toutes les heures et passe au rouge si elle ne répond pas. Un workflow de sécurité tourne en parallèle (voir « Sécurité »), et le module `ml/` a le sien (ruff, mypy, pytest, image Docker du service) dès qu'un de ses fichiers change. Quand tout est vert sur `main`, un second workflow publie le site sur alwaysdata (le front est construit dans un job sans secret, voir `deploy/README.md`).

## Structure

| Dossier | Rôle |
|---|---|
| `app/Livewire` | Les écrans : `Onboarding` (questionnaire), `Dashboard`, `Review` (à valider), `Applications` (suivi) |
| `app/Services` | La logique métier, dont `DemoAccount` (le compte démo) |
| `app/Services/Hooks` | Les accroches : `HookRules` (règles d'honnêteté), `HookVerifier` (preuve sur le site), un `HookGenerator` par moteur |
| `app/Services/Mail` | L'accès à Gmail derrière l'interface `Mailbox` |
| `app/Services/Ml` | L'appel au service de classement des réponses, derrière l'interface `ReplyClassifier` |
| `ml` | Le module de machine learning (Python) : données, entraînement, service FastAPI, voir [ml/README.md](ml/README.md) |
| `app/Jobs`, `app/Console/Commands`, `routes/console.php` | Les tâches de fond et le planning |
| `app/Enums` | Statuts et types (candidature, expérience, réponse…) |
| `tests` | Les tests Pest : règles, vérification, recherche, envoi, réponses, écrans, démo |

## Limites connues

- Gmail seulement, avec un mot de passe d'application (validation en deux étapes obligatoire sur le compte Google).
- Entreprises françaises seulement : la recherche passe par l'API publique `recherche-entreprises.api.gouv.fr`.
- Pas de mode d'envoi automatique : chaque accroche est relue par l'étudiant avant l'envoi.
- Un site dont le certificat TLS est invalide n'est pas lu : l'entreprise est écartée faute de site ou d'email.
- L'email d'une entreprise est trouvé sur son site : il peut être absent ou ne pas être le bon service.
- Une page de plus de 2 Mo n'est pas lue ; seuls les 300 messages les plus récents de la boîte de réception sont lus à chaque vérification des réponses.

## Licence

[MIT](LICENSE).

---

Projet réalisé avec un développement assisté par IA : l'étudiant a défini le besoin, pris les décisions et validé chaque étape.
