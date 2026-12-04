# Audit de sécurité de StagePilot

Audit réalisé en décembre 2026 sur la branche `security/audit-owasp`, à partir du commit `4501638` de `main`.
Référentiel : [OWASP Top 10 (2021)](https://owasp.org/Top10/), gravités notées avec
[CVSS 3.1](https://www.first.org/cvss/calculator/3.1).

## 1. Résumé

**Douze failles ont été trouvées : aucune critique, aucune haute, huit moyennes et quatre faibles.**
Neuf sont corrigées dans cette branche, chacune avec un test automatique qui échoue sans le correctif.
Trois restent en recommandation, parce que les corriger changerait un comportement voulu de l'application.

| Gravité | Score CVSS | Trouvées | Corrigées | Recommandées |
|---|---|---|---|---|
| Critique | 9,0 à 10,0 | 0 | 0 | 0 |
| Haute | 7,0 à 8,9 | 0 | 0 | 0 |
| Moyenne | 4,0 à 6,9 | 8 | 6 | 2 |
| Faible | 0,1 à 3,9 | 4 | 3 | 1 |
| **Total** | | **12** | **9** | **3** |

Le code avait déjà été durci par deux séries de correctifs (protection SSRF, droits par Policy, jetons d'API
limités). Les contrôles classiques n'ont rien donné : pas d'accès aux données d'un autre étudiant, pas
d'injection SQL, pas de XSS, pas de secret dans le dépôt, pas de dépendance vulnérable. Ce qui manquait
concernait surtout la configuration (en-têtes HTTP, CORS, sessions) et les formulaires publics.

La faille la mieux notée (SP-10, 6,8) permettait de faire envoyer à un étudiant un lien de réinitialisation
pointant vers un autre site. Son exploitation dépend de l'hébergeur, qui n'a pas été testé (hors périmètre).

## 2. Périmètre

| Inclus | Exclu |
|---|---|
| Code du dépôt : routes web, API `/api/v1`, composants Livewire, module Vue, services, jobs, commandes planifiées, configuration | Tout scan ou test du site en ligne (`akir.alwaysdata.net`) |
| Dépendances Composer et npm verrouillées | Configuration du serveur alwaysdata (Apache, PHP, proxy) |
| Historique git complet (recherche de secrets) | Dépôt `stage-bts` (prototype Python) |
| Workflows GitHub Actions | Gmail et les API externes elles-mêmes |

Tous les tests dynamiques ont visé l'application lancée en local (`php artisan serve`, base SQLite vide,
mode production, compte de démonstration et un compte d'essai).

## 3. Méthodologie

| Étape | Moyen | Résultat |
|---|---|---|
| Cartographie | `php artisan route:list -v`, lecture du code | Section 4 |
| Revue de code manuelle | Les dix catégories OWASP, fichier par fichier | 12 failles |
| Analyse statique (SAST) | Semgrep 1.187.0 : règles communautaires en local (PHP, Laravel, JavaScript, secrets, GitHub Actions), puis jeux de règles du registre dans la CI | Aucun résultat bloquant après tri (section 8) |
| Dépendances (SCA) | `composer audit --locked`, `npm audit` | 0 vulnérabilité |
| Secrets | Gitleaks 8.30.1 sur tout l'historique (151 commits au 3 décembre 2026) | 0 secret |
| Analyse dynamique (DAST) | OWASP ZAP 2.17.1, scan « baseline » (passif) | 0 alerte haute (section 8) |
| Vérification dans un navigateur | Chromium piloté par Playwright : 15 pages distinctes, deux sessions simultanées (script non versionné) | CSP sans violation, sessions fermées |
| Relecture indépendante | Second relecteur sur les correctifs, sans le raisonnement de l'auteur | 8 remarques, intégrées |

Chaque faille corrigée a suivi le même cycle : écrire un test qui prouve la faille (il échoue), corriger,
vérifier que le test passe, relancer toute la suite (`composer test` : Pint, PHPStan niveau 7, 403 tests Pest dont 68 dans `tests/Feature/Security/`).

## 4. Cartographie

### Routes et middlewares

| Groupe | Routes | Protection |
|---|---|---|
| Public | `/`, `/mentions-legales`, `/.well-known/passkey-endpoints` | Groupe `web` (session, CSRF) |
| Public | `POST /demo` | `web`, `guest`, 10 par minute |
| Public | `/up` (état du service) | Hors du groupe `web`, aucune donnée |
| Authentification (Fortify) | `login`, `register`, `forgot-password`, `reset-password`, `two-factor-challenge`, `passkeys/*`, `email/verify/*`, `user/confirm-password` | `guest` ou `auth` ; limiteurs `login`, `two-factor`, `passkeys`, et depuis l'audit `account-forms` |
| Questionnaire | `questionnaire` | `auth`, `verified` |
| Écrans Livewire | `dashboard`, `a-valider`, `candidatures` | `auth`, `verified`, `onboarded` |
| Pages Vue | `suivi`, `statistiques` | `auth`, `verified`, `onboarded` |
| Réglages | `settings/profile` | `auth`, `not-demo` |
| Réglages | `settings/security` | `auth`, `verified`, `not-demo`, `password.confirm` |
| Réglages | `settings/appearance` | `auth`, `verified` (ouvert au compte démo : thème d'affichage seulement) |
| API REST, lecture | `GET /api/v1/applications`, `…/{id}`, `/companies`, `/stats` | `auth:sanctum`, `throttle:api` (60 par minute), `abilities:read`, Policy sur `{id}` |
| API REST, écriture | `PATCH /api/v1/applications/{id}/status` | `auth:sanctum`, `throttle:api`, Policy et droit `write` dans `UpdateApplicationStatusRequest` |
| Livewire (technique) | `livewire-<empreinte>/update`, `/upload-file`, `/preview-file` | `web` ; instantané signé, adresse d'envoi signée |

### Contrôle d'accès

- `JobApplicationPolicy` (`view`, `update`) : seul le propriétaire, pour l'API.
- Écrans Livewire : toutes les requêtes passent par `Auth::user()->jobApplications()`.
- `UpdateApplicationStatusRequest` : Policy + droit `write` du jeton.
- Middlewares maison : `EnsureOnboarded`, `BlockDemo`, et depuis l'audit `SecurityHeaders`, `ThrottleAccountForms`.

### Points d'entrée utilisateur

| Entrée | Où | Validation |
|---|---|---|
| Questionnaire (5 étapes) | `Livewire\Onboarding` | Règles par étape, coordonnées verrouillées (`#[Locked]`) |
| CV (PDF) | `Livewire\Onboarding` | `mimes:pdf`, 5 Mo, disque privé |
| Accroche modifiée | `Livewire\Review` | `HookRules`, statut vérifié côté serveur |
| Recherche, filtre de statut | `Livewire\Applications`, API | Longueur bornée, énumération, `LIKE` échappé |
| Statut d'une candidature | Livewire, API `PATCH` | Liste fermée des statuts manuels |
| Nom, email, mot de passe | Fortify, `Settings\Profile`, `Settings\Security` | Règles Laravel, mot de passe fort en production |
| Contenu externe | Sites d'entreprises, annuaire de l'État, emails reçus (IMAP) | `PageFetcher` (anti-SSRF), tailles bornées, sortie échappée |

### Secrets et données sensibles

| Donnée | Stockage |
|---|---|
| Mot de passe du compte | Haché (bcrypt, cast `hashed`) |
| Mot de passe d'application Gmail | Chiffré en base (cast `encrypted`, AES-256-CBC avec `APP_KEY`), masqué du JSON (`#[Hidden]`) |
| Secret et codes de secours 2FA | Chiffrés par Fortify |
| Jetons d'API Sanctum | Empreinte SHA-256 en base, affichés une seule fois |
| `APP_KEY`, mots de passe de base et SMTP, clés des IA | `.env` du serveur, jamais dans le dépôt (`deploy/set_env.php` lit la valeur sur l'entrée standard) |
| Clé SSH de déploiement | Secret GitHub, lu par un job qui n'exécute aucun paquet |

L'application n'utilise pas OAuth pour Gmail : elle se connecte en SMTP et IMAP avec un mot de passe
d'application, certificat TLS vérifié.

### Jobs et tâches planifiées

| Élément | Rôle | Garde-fous |
|---|---|---|
| `stagepilot:prepare` (8 h) → `PrepareApplicationsJob` | Sites, emails, accroches | Jamais pour la démo, unique par étudiant, limite par jour |
| `stagepilot:morning` (9 h) → `SendApplicationJob` | Lecture des réponses, envois | Quota, jours ouvrés, tout est revérifié à l'envoi |
| `stagepilot:backup` (2 h 30) | Sauvegarde de la base | Mot de passe passé par l'environnement, 14 fichiers gardés |
| `stagepilot:demo-reset` (3 h) | Remise à zéro de la démo | Seulement si la démo est activée |
| `stagepilot:api-token` | Création d'un jeton | Expiration de 1 à 365 jours, droits au choix, jamais pour la démo |

## 5. Tableau des failles

| ID | Titre | OWASP | Gravité | CVSS 3.1 | Fichier concerné | Statut |
|---|---|---|---|---|---|---|
| SP-10 | Liens des emails construits avec l'en-tête `Host` de la requête | A05 | Moyenne | 6,8 | `app/Providers/FortifyServiceProvider.php` | Corrigé |
| SP-01 | Aucun en-tête HTTP de sécurité | A05 | Moyenne | 5,4 | `app/Http/Middleware/SecurityHeaders.php` | Corrigé |
| SP-02 | Téléversement temporaire sans restriction, ouvert au compte démo | A04 | Moyenne | 5,3 | `config/livewire.php`, `app/Livewire/Onboarding.php` | Corrigé |
| SP-03 | Formulaires de compte sans limitation de débit | A07 | Moyenne | 5,3 | `app/Http/Middleware/ThrottleAccountForms.php` | Corrigé |
| SP-04 | Énumération des comptes par la réinitialisation du mot de passe | A07 | Moyenne | 5,3 | `app/Providers/FortifyServiceProvider.php` | Corrigé |
| SP-09 | Inscription sur invitation sans preuve de possession de l'adresse | A07 | Moyenne | 4,8 | `app/Actions/Fortify/CreateNewUser.php` | Recommandé |
| SP-11 | « Ne pas contacter » d'un étudiant bloque l'entreprise pour tous | A04 | Moyenne | 4,3 | `app/Services/ApplicationStatusChanger.php` | Recommandé |
| SP-05 | Sessions des autres appareils conservées après un changement de mot de passe | A07 | Moyenne | 4,2 | `bootstrap/app.php` | Corrigé |
| SP-07 | Routes publiques vers les fichiers privés | A05 | Faible | 3,3 | `config/filesystems.php` | Corrigé |
| SP-08 | Jetons d'API sans durée de vie maximale | A07 | Faible | 3,3 | `config/sanctum.php` | Corrigé |
| SP-06 | CORS ouvert à toutes les origines sur l'API | A05 | Faible | 3,1 | `config/cors.php` | Corrigé |
| SP-12 | Sauvegardes de la base non chiffrées | A02 | Faible | 2,3 | `app/Console/Commands/BackupDatabase.php` | Recommandé |

## 6. Détail des failles

### SP-10 — Liens des emails construits avec l'en-tête `Host` (Moyenne, 6,8)

`CVSS:3.1/AV:N/AC:H/PR:N/UI:R/S:U/C:H/I:H/A:N` · CWE-640 · A05 Security Misconfiguration

- **Description.** Laravel construit ses URL à partir de l'en-tête `Host` de la requête, que l'expéditeur
  choisit. Le lien de réinitialisation du mot de passe et le lien de confirmation d'adresse étaient écrits ainsi.
- **Preuve.** `curl -H 'Host: evil.example' http://127.0.0.1:8000/forgot-password` renvoyait un formulaire dont
  l'action était `http://evil.example/forgot-password`. Le test `EmailLinksHostTest` montrait un lien
  `http://site-pirate.example/reset-password/<jeton>` dans le mail.
- **Impact.** Un attaquant demande une réinitialisation pour la victime avec son propre domaine dans `Host`.
  La victime reçoit un vrai mail de StagePilot ; si elle clique, le jeton part chez l'attaquant, qui change le
  mot de passe. Il faut que le serveur transmette un `Host` inconnu à l'application, ce qui dépend de
  l'hébergeur (non vérifié) : d'où la complexité « haute ».
- **Correction.** Ces deux liens sont toujours écrits avec `APP_URL`, comme l'était déjà le lien du résumé
  quotidien. Le lien de confirmation est signé : sa signature reste calculée sur l'adresse que l'application
  voit, pour qu'il fonctionne aussi derrière un proxy qui lui cache le HTTPS. Avec un `Host` falsifié, le lien
  pointe vers le vrai site et sa signature n'y correspond à rien. Vérifié de bout en bout : avec
  `Host: evil.example`, le mail contient `http://127.0.0.1:8000/reset-password/…`.
- **Test.** `tests/Feature/Security/EmailLinksHostTest.php`.
- **Reste à faire.** Refuser les hôtes inconnus pour toute l'application (section 9, R1).

### SP-01 — Aucun en-tête HTTP de sécurité (Moyenne, 5,4)

`CVSS:3.1/AV:N/AC:L/PR:N/UI:R/S:U/C:L/I:L/A:N` · CWE-1021, CWE-693 · A05

- **Description.** Les réponses ne portaient ni `Content-Security-Policy`, ni `X-Frame-Options`, ni
  `Strict-Transport-Security`, ni `X-Content-Type-Options`, ni `Referrer-Policy`.
- **Preuve.** `curl -I http://127.0.0.1:8000/` ne renvoyait que `Cache-Control` et les cookies.
- **Impact.** Le site pouvait être affiché dans une iframe par un autre site (détournement de clic sur
  « Activer les envois » ou « Ne pas contacter »). Rien ne limitait les scripts exécutés si une faille XSS
  apparaissait un jour.
- **Correction.** Le middleware `SecurityHeaders`, premier de la liste globale, ajoute sur chaque réponse :
  - une CSP avec un nonce aléatoire par requête (`script-src 'self' 'nonce-…' 'unsafe-eval'`), reprise par Vite,
    Livewire, `@fonts` et Flux ; `frame-ancestors 'none'`, `object-src 'none'`, `base-uri 'self'`, `form-action 'self'` ;
  - `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`,
    `Permissions-Policy`, `Cross-Origin-Opener-Policy` et `Cross-Origin-Resource-Policy` ;
  - `Strict-Transport-Security` (un an) et `upgrade-insecure-requests`, en HTTPS seulement.

  `public/.htaccess` ajoute `nosniff` aux fichiers servis directement par Apache. L'en-tête `X-Powered-By`,
  par lequel PHP annonce sa version, est retiré (vérifié à la main avec `expose_php=On` : un en-tête natif de
  PHP ne se teste pas dans Pest). `CSP_REPORT_ONLY=true` passe la politique en mode rapport, sans rien bloquer.
- **Vérification.** Chromium a parcouru 15 pages distinctes (public, démo, compte réel, fenêtre 2FA, pages Vue, navigation
  Livewire, `npm run dev`) : 0 violation. À l'inverse, un `<script>` injecté, un `onerror=` et un script d'un
  autre site ont été bloqués tous les trois.
- **Limites, assumées.** `'unsafe-eval'` est nécessaire à Alpine (dans Livewire et Flux). Du HTML injecté
  portant des attributs Alpine (`<div x-data x-init="…">`) s'exécuterait donc encore : la CSP est une seconde
  barrière, la première reste l'échappement `{{ }}`. Les styles en ligne sont autorisés (Flux).
- **Test.** `tests/Feature/Security/SecurityHeadersTest.php` (15 cas).

### SP-02 — Téléversement temporaire sans restriction (Moyenne, 5,3)

`CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:N/A:L` · CWE-770, CWE-434 · A04 Insecure Design

- **Description.** Livewire enregistre chaque fichier choisi dans `storage/app/private/livewire-tmp` avant la
  validation du formulaire. Par défaut : tout type de fichier, 12 Mo, 60 envois par minute. Le compte démo
  (un clic, sans inscription) ouvre le questionnaire et pouvait donc obtenir une adresse d'envoi signée.
- **Preuve.** Avant le correctif, un fichier `outil.exe` et un PDF de 6 Mo recevaient une réponse 200 et
  étaient écrits sur le disque (tests rouges conservés dans l'historique de la branche).
- **Impact.** N'importe qui pouvait remplir le disque du serveur : jusqu'à 720 Mo par minute et par adresse IP.
  Les fichiers ne sont supprimés qu'après 24 heures. Ils ne sont ni exécutés ni servis : l'impact est sur la
  disponibilité.
- **Correction.** `config/livewire.php` applique dès l'envoi les règles du questionnaire (PDF, 5 Mo) et limite
  à 10 envois par minute. `Onboarding::_startUpload` ne donne aucune adresse d'envoi au compte démo.
- **Vérification.** Dans le navigateur : vrai PDF accepté (200), faux PDF refusé (422).
- **Test.** `tests/Feature/Security/TemporaryUploadTest.php`.

### SP-03 — Formulaires de compte sans limitation de débit (Moyenne, 5,3)

`CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:L/A:N` · CWE-307, CWE-770 · A07 Identification and Authentication Failures

- **Description.** Seuls la connexion, le code à deux facteurs et les passkeys étaient limités. L'inscription,
  « mot de passe oublié », le nouveau mot de passe, la confirmation du mot de passe et la vérification du mot
  de passe actuel dans les réglages acceptaient un nombre illimité d'essais.
- **Preuve.** `php artisan route:list -v` : aucun `ThrottleRequests` sur `POST /register`, `/forgot-password`,
  `/reset-password`, `/user/confirm-password`.
- **Impact.** Envoi d'emails en rafale à une victime, création de comptes en boucle, et, avec une session
  volée, essais illimités du mot de passe.
- **Correction.** `ThrottleAccountForms` (déclaré dans `config/fortify.php`, donc compatible avec le cache des
  routes) : 6 requêtes par minute, par formulaire et par visiteur. Dans les réglages : 5 essais du mot de
  passe actuel par minute et par compte.
- **Test.** `tests/Feature/Security/AccountFormsThrottleTest.php`.
- **À vérifier après déploiement.** Le compteur est par adresse IP : voir R6.

### SP-04 — Énumération des comptes (Moyenne, 5,3)

`CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:L/I:N/A:N` · CWE-204 · A07

- **Description.** « Mot de passe oublié » répondait « aucun utilisateur n'a été trouvé » pour une adresse
  inconnue, et « veuillez patienter » seulement pour un compte existant. Le formulaire de nouveau mot de passe
  distinguait aussi « aucun utilisateur » de « jeton invalide ».
- **Impact.** Savoir quelles adresses ont un compte : première étape d'un hameçonnage ciblé ou d'essais de
  mots de passe.
- **Correction.** Même réponse dans tous les cas : « Si un compte existe pour cette adresse, un lien de
  réinitialisation vient de lui être envoyé. » Un refus de réinitialisation répond toujours « jeton invalide ».
- **Limites.** L'inscription dit encore qu'une adresse est déjà utilisée (voir SP-09). Le temps de réponse
  peut différer quand un mail part réellement ; le broker de Laravel impose déjà une durée minimale de 200 ms.
- **Test.** `tests/Feature/Security/PasswordResetEnumerationTest.php`.

### SP-05 — Sessions conservées après un changement de mot de passe (Moyenne, 4,2)

`CVSS:3.1/AV:N/AC:H/PR:L/UI:N/S:U/C:L/I:L/A:N` · CWE-613 · A07

- **Description.** Changer son mot de passe, ou le réinitialiser par email, ne fermait pas les sessions
  ouvertes sur d'autres appareils.
- **Impact.** Une session volée (ordinateur partagé, cookie dérobé) gardait l'accès que l'étudiant croyait
  avoir coupé en changeant de mot de passe.
- **Correction.** `authenticateSessions()` dans `bootstrap/app.php` : chaque session garde une empreinte du mot
  de passe, comparée à chaque requête. L'appareil qui fait le changement reste connecté.
- **Vérification.** Deux sessions dans Chromium : après le changement, la session A reste sur le tableau de
  bord, la session B est renvoyée vers `/login` et l'API lui répond 401.
- **Test.** `tests/Feature/Security/SessionInvalidationTest.php`.

### SP-06 — CORS ouvert à toutes les origines (Faible, 3,1)

`CVSS:3.1/AV:N/AC:H/PR:N/UI:R/S:U/C:L/I:N/A:N` · CWE-942 · A05

- **Description.** Sans `config/cors.php`, Laravel répondait `Access-Control-Allow-Origin: *` sur `/api/*`.
- **Impact.** Limité : les cookies ne sont pas envoyés avec `*`. Un site tiers pouvait toutefois lire l'API
  depuis le navigateur d'un visiteur avec un jeton récupéré ailleurs.
- **Correction.** Aucune origine étrangère par défaut ; `CORS_ALLOWED_ORIGINS` permet d'en déclarer une.
- **Test.** `tests/Feature/Security/CorsTest.php`.

### SP-07 — Routes publiques vers les fichiers privés (Faible, 3,3)

`CVSS:3.1/AV:N/AC:H/PR:H/UI:N/S:U/C:L/I:L/A:N` · CWE-1188 · A05

- **Description.** L'option `serve` du disque privé ajoutait `GET` et `PUT /storage/{path}`, protégées par une
  signature faite avec `APP_KEY`. L'application ne crée jamais de tels liens.
- **Impact.** Aucun sans la clé. Avec une clé qui aurait fui : lecture de tous les CV et écriture de fichiers.
- **Correction.** `'serve' => false`.
- **Test.** `tests/Feature/Security/PrivateFilesRouteTest.php`.

### SP-08 — Jetons d'API sans durée de vie maximale (Faible, 3,3)

`CVSS:3.1/AV:N/AC:H/PR:H/UI:N/S:U/C:L/I:L/A:N` · CWE-613 · A07

- **Description.** La commande `stagepilot:api-token` impose une expiration, mais `sanctum.expiration` valait
  `null` : un jeton créé autrement restait valable sans fin.
- **Correction.** Un an au plus ; la date la plus proche s'applique.
- **Test.** `tests/Feature/Security/ApiTokenLifetimeTest.php`.

### SP-09 — Inscription sur invitation sans preuve de possession (Moyenne, 4,8) — recommandé

`CVSS:3.1/AV:N/AC:H/PR:N/UI:N/S:U/C:N/I:L/A:L` · CWE-287 · A07

- **Description.** Quand `INVITED_EMAILS` est renseigné, une adresse invitée est marquée comme vérifiée dès
  l'inscription, sans mail de confirmation (`CreateNewUser`).
- **Impact.** Quelqu'un qui connaît ou devine une adresse invitée, avant que son propriétaire ne s'inscrive,
  crée le compte à sa place : il contourne l'invitation et consomme les recherches et les appels à l'IA. Il
  ne peut pas envoyer de mails (il faut le mot de passe d'application Gmail de la victime). Le message
  « adresse déjà utilisée » révèle aussi quelles adresses invitées sont inscrites.
- **Pourquoi non appliqué.** Exiger la confirmation par email change le parcours d'inscription voulu
  (« l'administrateur s'est porté garant de l'adresse ») et suppose un envoi de mail fiable en production.
- **Recommandation.** Supprimer la vérification automatique dans `CreateNewUser` (les lignes
  `forceFill(['email_verified_at' => now()])`) : Fortify enverra alors le mail de confirmation, dont le lien
  est déjà protégé par SP-10.

### SP-11 — Blocage d'une entreprise partagé entre étudiants (Moyenne, 4,3) — recommandé

`CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:U/C:N/I:L/A:N` · CWE-284 · A04

- **Description.** Le statut « ne pas contacter » posé par un étudiant met `companies.blocked` à vrai pour
  tous (`ApplicationStatusChanger`). C'est une règle de gestion voulue.
- **Impact.** Un étudiant invité malveillant peut retirer des entreprises à tous les autres. Le compte démo
  n'est pas concerné : ses entreprises sont fictives.
- **Recommandation.** Garder le blocage par étudiant, et ne bloquer pour tous qu'à partir de deux
  signalements ou d'une adresse revenue en erreur ; journaliser qui bloque.

### SP-12 — Sauvegardes non chiffrées (Faible, 2,3) — recommandé

`CVSS:3.1/AV:L/AC:L/PR:H/UI:N/S:U/C:L/I:N/A:N` · CWE-312 · A02 Cryptographic Failures

- **Description.** `stagepilot:backup` écrit des fichiers `.sql.gz` en clair dans `storage/app/backups`.
- **Impact.** Faible tant qu'ils restent sur le serveur (hors de la racine web). Une copie emportée ailleurs
  expose noms, adresses, téléphones et empreintes de mots de passe. Les mots de passe Gmail y restent chiffrés.
- **Recommandation.** Chiffrer chaque sauvegarde (`age` ou `gpg`, clé publique sur le serveur, clé privée
  ailleurs) et en garder une copie hors du serveur.

## 7. Points vérifiés, sans défaut

| Contrôle | Résultat | Preuve |
|---|---|---|
| IDOR par l'API | 403 sur la candidature d'un autre, listes filtrées par propriétaire | `ApplicationsApiTest` |
| IDOR par Livewire | Propriétés publiques et actions limitées aux données de `Auth::user()` | `VerifiedDefencesTest` |
| Injection SQL | Deux `whereRaw`, tous deux avec paramètres liés et `LIKE` échappé | `VerifiedDefencesTest`, `ApplicationsApiTest` |
| XSS Blade | Un seul `{!! !!}` (QR code 2FA produit par le serveur) ; sujets d'emails reçus échappés | `VerifiedDefencesTest` |
| XSS Vue | Aucun `v-html` ni `innerHTML` | Recherche dans `resources/js` |
| Liens externes | Sites et preuves limités à `http(s)` à l'enregistrement | `WebFindersTest`, `HookVerifierTest` |
| Injection d'en-têtes mail | Un retour à la ligne dans le nom ou le sujet n'ajoute aucun en-tête | `VerifiedDefencesTest` |
| SSRF | IP publiques seulement, redirections revérifiées, IP épinglée (anti DNS rebinding), taille bornée | `PageFetcherTest` |
| Mass assignment | `#[Fillable]` explicites ; `is_demo`, `email_verified_at`, `gmail_app_password` non assignables | `VerifiedDefencesTest` |
| Chiffrement | Mot de passe Gmail chiffré en base, masqué du JSON | `VerifiedDefencesTest` |
| CSRF | Groupe `web`, Livewire et API en mode session protégés ; aucune exception déclarée | `bootstrap/app.php` |
| Cookies | `HttpOnly`, `SameSite=Lax`, `Secure` en production | `config/session.php`, `deploy/env.production` |
| TLS vers Gmail | Certificat vérifié en SMTP et IMAP | `GmailTlsTest` |
| Débogage | `APP_DEBUG=false` et journal au niveau `warning` en production | `deploy/env.production` |
| Workflows | Actions épinglées par SHA, `contents: read`, clé SSH isolée dans un job sans paquet | `.github/workflows/` |

## 8. Résultats des outils

### Semgrep

Aucun résultat bloquant. En local, les règles communautaires ont donné sept résultats, dont trois de gravité
`ERROR`, justifiés sur place par un commentaire `nosemgrep`. Dans la CI, les jeux de règles du registre
(`p/php`, `r/php.laravel`, `p/javascript`, `p/owasp-top-ten`) en donnent neuf, tous de gravité moyenne.

| Règle | Fichier | Décision |
|---|---|---|
| `laravel-cookie-secure-set` (ERROR, local) | `config/session.php` | Faux positif : `Secure` vaut `true` en production par `SESSION_SECURE_COOKIE` |
| `laravel-cookie-null-domain` (ERROR, local) | `config/session.php` | Faux positif : le domaine est `null` sauf variable explicite |
| `weak-crypto` (ERROR, local) | `app/Providers/FortifyServiceProvider.php` | Faux positif : ce `sha1` de l'adresse est imposé par Fortify, qui le compare tel quel ; le lien est protégé par sa signature HMAC-SHA256 |
| `workflow-run-target-code-checkout` ×2 (WARNING) | `.github/workflows/deploy.yml` | Maîtrisé : le workflow ne s'exécute que pour un push sur `main` de ce dépôt |
| `symfony-non-literal-redirect` (WARNING, local) | `Settings/DeleteUserForm.php` | Faux positif : la cible est la chaîne `'/'` |
| `no-stringify-keys` (WARNING, local) | `resources/js/vue/api.js` | Faux positif : aucune clé d'objet n'est produite |
| `dependabot-missing-cooldown` ×6 (MEDIUM, CI) | `.github/dependabot.yml` | À étudier : un délai de 5 jours est déjà réglé sur chaque entrée, la règle en attend sans doute davantage |
| `npm-missing-minimum-release-age` (MEDIUM, CI) | `.npmrc` | Recommandation R11 : refuser les paquets publiés depuis moins de quelques jours |

Les jeux de règles du registre ne sont pas versionnés : une règle ajoutée par Semgrep peut faire échouer le job
sans changement de code. C'est le comportement voulu pour un contrôle hebdomadaire.

### OWASP ZAP (baseline, 2.17.1)

Scan de l'application en mode production, en local puis dans la CI. Le robot parcourt aussi des pages
connectées (tableau de bord, « À valider », candidatures, suivi) en envoyant le formulaire de démonstration ;
le workflow vérifie d'abord que ce formulaire ouvre bien le compte démo. Dans la CI : 55 règles passées,
13 avertissements, aucune alerte haute.

| Risque | Alerte | Décision |
|---|---|---|
| Moyen | CSP : `script-src 'unsafe-eval'` | Limite assumée (Alpine), voir SP-01 |
| Moyen | CSP : `style-src 'unsafe-inline'` | Limite assumée (Flux), voir SP-01 |
| Faible | Cookie sans `HttpOnly` | Attendu : `XSRF-TOKEN` doit être lu par le JavaScript pour l'en-tête anti-CSRF |
| Faible | `X-Powered-By` (CI seulement) | Corrigé après ce scan : l'en-tête est retiré par le middleware |
| Faible | `X-Content-Type-Options` ou `Permissions-Policy` absents sur des fichiers statiques | Corrigé pour Apache (`public/.htaccess`, `nosniff`) ; reste visible dans la CI, dont le serveur PHP intégré sert ces fichiers sans passer par Laravel |
| Faible | `Cross-Origin-Embedder-Policy` absent | Non ajouté : `require-corp` peut bloquer des ressources, pour un gain nul sans `SharedArrayBuffer` |
| Faible | Redirection volumineuse | Corps HTML standard des redirections de Laravel, sans donnée sensible |
| Info | Commentaires, application moderne, requêtes d'authentification, contenu non mis en cache, attribut contrôlable | Informatif (valeur du filtre échappée) |

### Gitleaks, composer audit, npm audit

Aucun secret sur 151 commits (`gitleaks git --log-opts="--all"`). Aucune vulnérabilité connue dans les paquets verrouillés. Contrôle du
détecteur : un jeton factice ajouté puis supprimé dans un dépôt d'essai est bien retrouvé dans l'historique.

## 9. Recommandations restantes

| N° | Recommandation | Lié à |
|---|---|---|
| R1 | Refuser les hôtes inconnus, dans `bootstrap/app.php` : `$middleware->trustHosts(at: fn () => ['^'.preg_quote((string) parse_url(config('app.url'), PHP_URL_HOST)).'$'], subdomains: false)`. La fonction est nécessaire (la configuration n'est pas encore chargée à cet endroit) et le motif doit être ancré par `^` et `$`. Non appliqué : un `APP_URL` mal réglé sur le serveur rendrait tout le site inaccessible (erreur 400). À activer après avoir vérifié `APP_URL` en production. | SP-10 |
| R2 | Confirmation par email pour les inscriptions sur invitation. | SP-09 |
| R3 | Blocage d'entreprise par étudiant, partagé seulement après recoupement. | SP-11 |
| R4 | Sauvegardes chiffrées et copiées hors du serveur. | SP-12 |
| R5 | Passer Livewire en `csp_safe` pour retirer `'unsafe-eval'` : demande de réécrire les expressions Alpine des composants passkeys. | SP-01 |
| R6 | Vérifier en production que l'application voit la vraie adresse IP du visiteur et le HTTPS (`TRUSTED_PROXIES`). Sinon tous les visiteurs partagent les compteurs de débit (un seul robot peut alors bloquer l'inscription ou « mot de passe oublié » pour tous), et HSTS n'est pas envoyé. | SP-01, SP-03 |
| R7 | Appliquée : `sanctum:prune-expired --hours=24` tourne une fois par jour, de 4 h à 4 h 59 (`routes/console.php`, test dans `tests/Feature/ScheduleTest.php`). Les jetons expirés depuis plus d'un jour sont supprimés de la base. | SP-08 |
| R8 | Répondre 404 plutôt que 403 sur la candidature d'un autre, pour ne pas confirmer qu'un identifiant existe. | — |
| R9 | Proposer, voire imposer, l'authentification à deux facteurs : le compte donne accès à l'envoi de mails depuis Gmail. | — |
| R10 | Faire dépendre la mise en ligne du workflow `security` : aujourd'hui `deploy.yml` n'attend que `tests`. Un push sur `main` avec une faille haute rend `security` rouge, mais le site est déployé quand même. Le plus simple : protéger `main` et exiger les deux workflows sur chaque Pull Request. | — |
| R11 | Chaîne d'approvisionnement : délai minimal avant d'installer un paquet npm tout juste publié (`min-release-age`, npm 11), relevé par Semgrep. | — |

### Après la fusion

1. Ouvrir le site et la console du navigateur : aucune erreur « Content Security Policy » ne doit apparaître.
   En cas de doute, `CSP_REPORT_ONLY=true` dans le `.env` du serveur désactive le blocage sans retirer l'en-tête.
2. Vérifier les en-têtes : `curl -sI https://<site>/login` doit montrer `strict-transport-security` et
   `content-security-policy`. Si HSTS manque, voir R6.
3. Personne n'a besoin de se reconnecter. Une session ouverte avant la mise en ligne reçoit son empreinte de
   mot de passe à sa première requête suivante ; SP-05 la protège à partir de là.
4. Changer d'adresse email dans les réglages et cliquer sur le lien de confirmation reçu : il doit fonctionner
   (SP-10 a changé la façon dont ce lien est écrit).

## 10. Pipeline DevSecOps

`.github/workflows/security.yml` relance ces contrôles à chaque Pull Request, à chaque push sur `main` et
chaque lundi. Chaque job publie son rapport en artefact et échoue au-dessus de son seuil. Il signale ; il
n'empêche la mise en ligne que si `main` est protégée (R10). Exécuté sur la Pull Request de cet audit : les
quatre jobs sont verts.

| Job | Outil | Seuil d'échec |
|---|---|---|
| `semgrep` | Semgrep (règles PHP, Laravel, JavaScript, OWASP Top 10) | Un résultat `ERROR` (haut ou critique) |
| `dependencies` | `composer audit`, `npm audit`, `pip-audit` (paquets de `ml/`, versions exactes) | Une vulnérabilité haute ou critique, ou sans gravité connue ; pour Python, toute vulnérabilité connue |
| `secrets` | Gitleaks, historique complet | Tout secret |
| `zap` | OWASP ZAP baseline sur l'application démarrée dans le job | Une alerte de risque « High », le niveau maximal de ZAP |

Les versions de Semgrep, pip-audit, Gitleaks et ZAP sont épinglées dans `.github/security/` et suivies par Dependabot.
