# Journal des modifications

Tous les changements notables du projet sont consignés ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet suit le [versionnage sémantique](https://semver.org/lang/fr/).

## [Non publié]

### Ajouté

- **Surveillance de la démo** : workflow planifié (toutes les heures) qui appelle `/up` et la page d'accueil avec un délai maximal ; badge d'état dans le README.
- **Accroche gratuite pour les SISR** : pour le service informatique d'une organisation hors du numérique (hôpital, mairie, lycée...), le modèle de phrases part de ce que l'organisation dit d'elle sur son site, au lieu de demander à l'étudiant d'écrire l'accroche.

### Sécurité

- **Quota d'IA partagé (LLM10-1)** : au plus 60 appels au moteur des accroches par étudiant et par jour, accroches refusées comprises.
- **« Ne pas contacter » (SP-11)** : n'arrête plus que les envois de l'étudiant qui le choisit ; l'entreprise est bloquée pour tous à partir de deux étudiants.
- **Inscription sur invitation (SP-09)** : l'adresse doit être confirmée par le lien envoyé par mail.

## [1.0.0] - 2026-12-05

Première version publiée. Elle regroupe tout l'historique du dépôt depuis le 9 octobre 2026.

### Ajouté

- **Application Laravel** : questionnaire de l'étudiant (formation, dates, adresse, expériences, compétences, CV), tableau de bord, écran « À valider » et suivi des candidatures, interface en français.
- **Préparation quotidienne** : recherche des entreprises du secteur dans le rayon de l'étudiant (API publique `recherche-entreprises.api.gouv.fr`, codes NAF de la formation), de leur site web et de leur email.
- **Accroches vérifiées** : une phrase par entreprise avec un extrait copié du site retrouvé sur la page, règles d'honnêteté, moteurs interchangeables (modèle de phrases par défaut, Groq, Ollama, Mistral, Claude), relecture obligatoire avant tout envoi.
- **Envoi depuis Gmail** : 20 envois par jour au maximum, 1 à 3 minutes d'écart, jamais le week-end ni les jours fériés (calculés pour chaque année), une seule relance à 7 jours, dans le fil de la candidature.
- **Suivi des réponses** : lecture IMAP en lecture seule, tri des réponses automatiques et des adresses invalides, brouillon de réponse préparé dans Gmail (jamais envoyé), résumé par mail chaque matin.
- **API REST `/api/v1`** (Laravel Sanctum) : candidatures, entreprises et statistiques, avec pagination, droits par Policy et limite de débit ; jetons personnels à durée de vie limitée.
- **Module Vue 3** : suivi des réponses en colonnes (glisser-déposer) et statistiques en graphiques SVG.
- **Classement automatique des réponses (module ML)** : modèle TF-IDF + régression logistique servi par un microservice FastAPI, badge « à vérifier », correction en un clic, notebook CamemBERT, export des réponses et import des corrections.
- **Démo publique** : bouton « Essayer la démo », données fictives, aucun mail envoyé, remise à zéro chaque nuit.
- **Exploitation** : mise en ligne sur alwaysdata, déploiement automatique après des tests réussis, sauvegardes nocturnes, script de migration de SQLite vers MySQL/MariaDB, suppression complète du compte, mentions légales.
- **Intégration continue** : tests Pest (dont sur MariaDB), PHPStan niveau 7, Pint, contrôles du module ML (ruff, mypy, pytest, pip-audit), workflow de sécurité (Semgrep, audits des dépendances, Gitleaks, OWASP ZAP), Dependabot.
- **Documentation** : README avec schémas Mermaid (architecture, cycle de vie, données), `docs/MCD.md`, `docs/API.md`, rapport d'audit `docs/SECURITY_AUDIT.md`, politique de signalement `SECURITY.md`, licence MIT.
- **Publication** : workflow de release GitHub sur les tags `v*`.

### Sécurité

- Audit OWASP Top 10 et correctifs (#13) : en-têtes HTTP et Content-Security-Policy, CORS fermé par défaut, limitation de débit sur l'inscription et la réinitialisation du mot de passe, « mot de passe oublié » qui ne révèle pas les comptes, fermeture des autres sessions au changement de mot de passe, téléversement limité au CV.
- Lecture des sites d'entreprises : certificat vérifié, adresses privées et redirections filtrées, connexion épinglée sur l'IP vérifiée (DNS rebinding), taille bornée.
- Texte des sites balisé comme donnée avant d'être transmis aux IA ; nom de l'étudiant jamais envoyé aux IA.
- Déploiement : clé SSH jamais exposée au code d'une pull request (#3), build du front séparé du job qui reçoit la clé.
- Service de classement : jeton Bearer, jamais de jeton ni de réponse en http hors de l'ordinateur local, image épinglée par empreinte.

### Corrigé

- Nombreux correctifs issus des audits de code (#4 à #7, #10, #12, #16, #17, #20) : requêtes N+1, routines du matin qui ne s'arrêtent plus à la première erreur, planificateur qui ne saute plus un jour, `Message-ID` unique par candidature, pages en ISO-8859-1 lues correctement, `replies_count` cohérent dans l'API.
- Redémarrage du worker de la file après chaque déploiement (#2).

[Non publié]: https://github.com/mohamed-ali-akir/stagepilot/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/mohamed-ali-akir/stagepilot/releases/tag/v1.0.0
