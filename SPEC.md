# StagePilot — audit de sécurité OWASP et démarche DevSecOps

## Objectif

Auditer la sécurité de StagePilot (Laravel 13, Livewire 4, Vue 3, Sanctum, Fortify, MariaDB), corriger ce qui
peut l'être sans risque, et mettre en place un pipeline DevSecOps dans GitHub Actions. Le projet est présenté
sur un CV de BTS SIO SLAM et doit pouvoir être expliqué à l'oral (entretien, épreuve E6).

## Utilisateurs et cas d'usage

- L'auteur du projet : il relit la Pull Request, la fusionne, et présente le travail à l'oral.
- Un recruteur ou un jury : il lit `docs/SECURITY_AUDIT.md`, `SECURITY.md` et la section « Sécurité » du README.
- Un chercheur en sécurité : il suit `SECURITY.md` pour signaler une vulnérabilité.

## Périmètre (inclus / exclu)

Inclus : le code du dépôt `stagepilot` (routes web, API Sanctum, composants Livewire, module Vue, jobs,
commandes planifiées, configuration, workflows GitHub Actions), ses dépendances Composer et npm, son historique git.

Exclu : tout scan ou test contre le site de production (https://akir.alwaysdata.net), la configuration du
serveur alwaysdata, le dépôt `stage-bts` (prototype Python).

## Contraintes techniques

- Branche `security/audit-owasp`, Pull Request à la fin, rien sur `main`.
- `composer test` (Pint, PHPStan niveau 7, Pest) passe à la fin ; aucun test existant affaibli.
- Une correction risquée ou qui change un comportement fonctionnel n'est pas appliquée : elle est documentée
  comme recommandation.
- Commits petits, un sujet par commit, messages en français.
- PHP 8.4 obligatoire (le conteneur cloud a PHP 8.3 : wrapper `p84`, PHP 8.4 dans Docker).

## Définition de « terminé » (critères vérifiables)

1. Chaque faille corrigée a un test Pest qui échoue sans le correctif et passe avec.
2. `composer test` sort avec 0 (preuve : sortie de la commande).
3. `.github/workflows/security.yml` lance Semgrep, composer audit, npm audit, Gitleaks (historique inclus) et
   OWASP ZAP baseline contre l'application démarrée dans la CI ; il échoue sur les failles hautes et critiques
   et publie les rapports en artefacts (preuve : exécution de la CI sur la Pull Request).
4. `docs/SECURITY_AUDIT.md`, `SECURITY.md` et la section « Sécurité » du README existent ; chaque faille a un
   identifiant, une gravité, un score CVSS 3.1, un fichier, un statut.
5. La Pull Request est ouverte avec un résumé clair.
6. Le message final donne le nombre de failles par gravité, 2 ou 3 lignes de CV, et les points à savoir expliquer.

## Jalons

### J1 — Socle et outillage ✅

- Livrable : commande unique de vérification, Stop hook, hook de formatage, permissions, agent relecteur,
  règles ciblées, CLAUDE.md, SPEC.md, APPRENDRE.md.
- Critères vérifiables : le Stop hook sort avec 2 quand un test échoue et avec 0 sur un arbre propre ; le hook
  de formatage reformate un fichier PHP mal indenté.
- Commande de vérification : `composer test` (`p84 composer test` dans le conteneur cloud).
- Dépend de : —
- Effort conseillé : medium
- Preuve : `.claude/hooks/check.sh` → code 2 avec 4 tests rouges (`Tests: 4 failed, 1 skipped, 350 passed`),
  code 0 sur un arbre propre ; `.claude/hooks/format.sh` a reformaté un fichier d'essai.

### J2 — Cartographie et audit OWASP Top 10 ✅ (analyse) — rédaction dans J5

- Livrable : inventaire des routes, middlewares, policies, entrées utilisateur, secrets, jobs et tâches
  planifiées ; liste des failles classées par gravité avec un score CVSS 3.1.
- Critères vérifiables : chaque faille retenue a une preuve reproductible (test, requête, sortie d'outil).
- Commande de vérification : `php artisan route:list -v`, `composer audit --locked`, `npm audit`,
  `gitleaks git --log-opts="--all"`, `semgrep scan`.
- Dépend de : J1
- Effort conseillé : high (contrôle d'accès, authentification, données sensibles)
- Preuve : 335 tests verts avant toute modification ; composer audit et npm audit sans vulnérabilité ;
  Gitleaks : tout l'historique, aucun secret ; Semgrep (règles communautaires PHP, Laravel, JavaScript, secrets,
  GitHub Actions) : 6 résultats, tous triés comme faux positifs.

### J3 — Corrections et tests de non-régression ✅

- Livrable : un commit par faille corrigée, chacun avec son test Pest.
- Critères vérifiables : pour chaque faille, le test échoue avant le correctif et passe après.
- Commande de vérification : `composer test`.
- Dépend de : J2
- Parallélisable avec : J4 (fichiers différents, sauf le tri Semgrep dans `config/session.php`)
- Effort conseillé : high (sessions, authentification, téléversement)
- Preuve : `composer test` → code 0, `Tests: 1 skipped, 403 passed (1340 assertions)`, PHPStan `[OK] No errors`.
- Corrigées (9) :
  - [x] SP-01 En-têtes de sécurité et CSP (Chromium : 0 violation sur 15 pages distinctes, scripts injectés bloqués)
  - [x] SP-02 Téléversement temporaire Livewire non restreint, atteignable depuis le compte démo
  - [x] SP-03 Formulaires de compte sans limitation de débit
  - [x] SP-04 Énumération de comptes par la réinitialisation du mot de passe
  - [x] SP-05 Sessions des autres appareils conservées après un changement de mot de passe
  - [x] SP-06 CORS ouvert à toutes les origines sur l'API
  - [x] SP-07 Routes de fichiers signées (`storage/{path}`) exposées sans usage
  - [x] SP-08 Jetons Sanctum sans expiration par défaut
  - [x] SP-10 Liens des emails construits avec l'en-tête `Host` (trouvée pendant J4, la mieux notée : 6,8)
- Recommandées, non appliquées (3) : SP-09 inscription sur invitation sans confirmation, SP-11 blocage
  d'entreprise partagé, SP-12 sauvegardes non chiffrées.
- Relecture indépendante (agent neuf, lecture seule) : 8 remarques, toutes traitées — énumération par
  `/reset-password`, en-têtes absents sur 503 / pré-requête CORS, `npm run dev` en IPv6, page de débogage,
  état bloqué en démo, limite de débit sur la confirmation et la vérification du mot de passe.

### J4 — Pipeline DevSecOps ✅

- Livrable : `.github/workflows/security.yml`, images et versions suivies par Dependabot, tri des faux
  positifs Semgrep.
- Critères vérifiables : le workflow passe sur la Pull Request ; il échoue sur une faille haute ou critique
  (seuils écrits dans le workflow) ; les rapports sont publiés en artefacts.
- Commande de vérification : exécution locale de chaque outil (Semgrep, Gitleaks, ZAP en Docker) puis la CI.
- Dépend de : J3 (ZAP doit voir les en-têtes de SP-01)
- Effort conseillé : medium
- Preuve locale : Semgrep 0 résultat bloquant (4 avertissements triés) ; Gitleaks « no leaks found » et
  code 1 sur un dépôt d'essai contenant un jeton supprimé ; ZAP `FAIL-NEW: 0 WARN-NEW: 9 PASS: 53` sur 23
  adresses ; chaque seuil testé avec un rapport réel (code 0) puis truqué (code 1).

### J5 — Livrables ✅

- Livrable : `docs/SECURITY_AUDIT.md`, `SECURITY.md`, section « Sécurité » du README, APPRENDRE.md complet.
- Critères vérifiables : chaque faille du tableau renvoie à un fichier et à un test ; les nombres par gravité
  sont cohérents entre le rapport, le README et la Pull Request.
- Commande de vérification : relecture par un agent neuf ; `composer test`.
- Dépend de : J3, J4
- Effort conseillé : medium

### J6 — Pull Request et clôture ✅

- Livrable : branche poussée, Pull Request ouverte, CI vérifiée, message final.
- Critères vérifiables : URL de la Pull Request ; état des workflows `tests` et `security`.
- Dépend de : J5
- Effort conseillé : medium
- Preuve : https://github.com/mohamed-ali-akir/stagepilot/pull/13, fusionnable sans conflit. Sur GitHub, les
  9 jobs sont verts (`tests` : Pest SQLite, Pest MariaDB 11.8, Pint + PHPStan, audit ; `security` : Semgrep,
  dépendances, Gitleaks, ZAP) et les 4 rapports sont publiés en artefacts.
- Seconde relecture indépendante (workflow et documents) : 12 remarques. Corrigées : extrait de code de R1 qui
  aurait cassé le site, lien de confirmation invalide derrière un proxy (SP-10), cartographie, point « Après la
  fusion », nombres. Notées en recommandation : R10 (la mise en ligne n'attend pas `security`), R11.

### Ce qui reste à l'auteur

- Relire la Pull Request et la fusionner (personne d'autre ne le fera).
- Après la mise en ligne : les quatre points « Après la fusion » de `docs/SECURITY_AUDIT.md`.
- Dans les réglages du dépôt : activer le signalement privé des vulnérabilités, protéger `main` (R10).
- Décider si `SPEC.md` et `APPRENDRE.md` restent dans le dépôt public.

## Décisions prises (et pourquoi)

- **Parallélisme : non.** Les champs du message de reprise n'étaient pas remplis ; J3, J4 et J5 se suivent
  (ZAP dépend des en-têtes, le rapport dépend des correctifs) et un subagent par jalon coûterait plus qu'il ne
  rapporte.
- **Mode apprentissage : oui.** Le prompt d'origine parle du CV et de l'oral E6 : `APPRENDRE.md` est tenu à
  chaque jalon.
- **Commande de vérification : `composer test`, déjà présente.** Elle enchaîne Pint, PHPStan et Pest ; ajouter
  un alias `composer check` n'apportait rien à une Pull Request de sécurité. Le build Vite n'en fait pas
  partie : il télécharge une police sur fonts.bunny.net, bloqué dans le conteneur cloud ; la CI le lance.
- **`.claude/` et `CLAUDE.md` restent locaux.** Le `.gitignore` du dépôt (squelette Laravel) les ignore ; ils
  ne sont pas forcés dans git. SPEC.md et APPRENDRE.md sont suivis, dans des commits séparés, pour pouvoir être
  retirés de la Pull Request avant fusion.
- **CSP : `'unsafe-eval'` et styles en ligne conservés.** Alpine (dans Livewire et Flux) évalue les attributs
  `x-data` ; sa version stricte n'accepte pas les expressions des vues (passkeys). La politique bloque quand même
  les scripts injectés (vérifié dans Chromium).
- **Aucune faille critique ou haute inventée.** Le code avait déjà été durci par deux séries de correctifs
  (SSRF, IDOR, jetons) ; le rapport le dit et liste ce qui a été vérifié sans défaut.
- **SP-10 corrigée de façon ciblée.** Les liens des emails partent de `APP_URL` ; `trustHosts()` reste une
  recommandation, parce qu'un `APP_URL` mal réglé sur le serveur rendrait tout le site inaccessible.
- **Tri Semgrep par `nosemgrep` justifié** plutôt que par un changement de `config/session.php` qui aurait
  fait taire la règle sans rien sécuriser.
- **Outils de sécurité épinglés dans `.github/security/`** (Dockerfile et requirements.txt), sur le modèle de
  `.github/mariadb/Dockerfile`, pour que Dependabot les suive.
- **Seuil ZAP : risque « High ».** ZAP n'a pas de niveau « critique » ; composer audit et npm audit bloquent sur
  `high` et `critical` (et Composer sur un avis sans gravité), Gitleaks sur tout secret, Semgrep sur `ERROR`.

## Écarts avec le prompt d'origine (et pourquoi)

- **« Tokens OAuth Gmail »** : l'application n'utilise pas OAuth mais un mot de passe d'application Gmail
  (SMTP + IMAP), chiffré en base. L'audit porte sur ce qui existe.
- **Recommandations non appliquées** (changement de comportement) : vérification de l'email à l'inscription
  sur invitation, blocage partagé des entreprises, chiffrement des sauvegardes, restriction des hôtes de
  confiance (`TrustHosts`). Elles sont décrites dans le rapport, avec le code à ajouter quand il tient en une ligne.
- **PHP 8.4 absent du conteneur** : les dépendances sont installées depuis des clones git superficiels et les
  commandes passent par Docker (`p84`). Sans effet sur le dépôt.
