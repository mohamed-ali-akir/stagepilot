# Ce qu'il faut savoir expliquer

Notes de l'audit de sécurité, jalon par jalon : les choix importants, une tâche à coder soi-même, et des
questions d'entretien. Le rapport complet est dans [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md).

## J1 — Socle et outillage

**Choix**

- *Une seule commande de vérification* (`composer test` : Pint, PHPStan, Pest). Alternative écartée : lancer
  les trois à la main. Une commande unique peut être branchée sur un hook et sur la CI sans divergence.
- *Les interdits sont dans des hooks, pas dans des consignes.* Un Stop hook relance la vérification tant
  qu'elle échoue : c'est le même principe qu'une branche protégée, la règle ne dépend pas de la bonne volonté.

**À coder toi-même** : ajoute un script Composer `security` qui lance `composer audit --locked` puis
`npm audit --audit-level=high`. Il est réussi quand `composer security` sort avec 0 sur le dépôt actuel.

**Questions d'entretien**

1. Quelle différence entre un linter (Pint), une analyse statique (PHPStan) et un test (Pest) ?
2. Pourquoi une vérification automatique vaut-elle mieux qu'une règle écrite dans un document ?

## J2 — Cartographie et audit

**Choix**

- *Cartographier avant de chercher.* `php artisan route:list -v` donne chaque route avec ses middlewares :
  c'est là qu'on voit qu'une route n'a ni `auth` ni `throttle`. Alternative écartée : lire les fichiers de
  routes seuls, qui ne montrent pas les routes des paquets (Fortify, Livewire, Sanctum).
- *Classer avec CVSS 3.1.* Un score se calcule à partir de questions fixes (accès réseau ? compte nécessaire ?
  impact sur la confidentialité, l'intégrité, la disponibilité ?). Alternative écartée : une gravité « au
  ressenti », impossible à défendre devant un jury.
- *Dire ce qui est sain.* Aucune faille critique ou haute n'a été trouvée ; le rapport liste ce qui a été
  vérifié (IDOR, injections SQL, XSS, SSRF) avec la preuve, plutôt que de gonfler les résultats.

**À coder toi-même** : écris un test Pest qui prouve qu'un étudiant ne peut pas ouvrir le détail de la
candidature d'un autre dans l'écran « Candidatures » (composant `Applications`, action `show`). Il est réussi
quand `Livewire::actingAs($a)->test(Applications::class)->call('show', $idDeB)` laisse `selected` à `null`.

**Questions d'entretien**

1. Qu'est-ce qu'une faille IDOR, et comment Laravel aide-t-il à l'éviter (policies, requêtes passant par
   `Auth::user()->relation()`) ?
2. Que mesurent les trois lettres C, I, A d'un score CVSS ?

## J3 — Corrections

**Choix (SP-01, en-têtes et CSP)**

- *Une CSP avec un nonce par requête.* Le serveur tire un nombre aléatoire, le met dans l'en-tête et sur ses
  propres balises `<script>`. Un script injecté ne le connaît pas : le navigateur le refuse. Alternative
  écartée : `'unsafe-inline'`, qui autorise n'importe quel script en ligne et rend la CSP inutile contre le XSS.
- *`'unsafe-eval'` gardé, et assumé.* Alpine transforme les attributs `x-data` en fonctions. Sa version stricte
  casserait les composants passkeys. La concession est écrite dans le code et dans le rapport.
- *HSTS seulement en HTTPS.* Envoyé en HTTP il est ignoré, et il ne doit pas coller à `http://localhost`.

**À coder toi-même** : ajoute la directive `frame-src 'none'` à la CSP (aucune iframe n'est utilisée) et le
test qui la vérifie dans `tests/Feature/Security/SecurityHeadersTest.php`.

**Questions d'entretien**

1. Quelle différence entre échapper une sortie (`{{ }}` dans Blade) et une Content-Security-Policy ? Pourquoi
   garder les deux ?
2. Que fait l'en-tête `X-Frame-Options: DENY`, et contre quelle attaque ?

**Choix (suite de J3)**

- *SP-10 : ne jamais faire confiance à l'en-tête `Host`.* Il est écrit par celui qui envoie la requête. Pour un
  lien envoyé par mail, l'adresse du site vient de la configuration (`APP_URL`), pas de la requête.
  Alternative écartée pour l'instant : `trustHosts()`, plus large mais qui coupe le site si `APP_URL` est faux.
- *SP-05 : une empreinte du mot de passe dans la session.* Laravel la compare à chaque requête ; si le mot de
  passe a changé ailleurs, la session est fermée. Alternative écartée : supprimer les sessions en base à la
  main, qui ne marche qu'avec le pilote `database`.
- *SP-04 : la même réponse dans tous les cas.* Un formulaire qui répond différemment selon que le compte existe
  est un annuaire. Alternative écartée : un CAPTCHA, qui ralentit sans corriger.
- *SP-02 : valider au plus tôt.* Le fichier était contrôlé à l'enregistrement du questionnaire, mais déjà écrit
  sur le disque avant. La règle (PDF, 5 Mo) s'applique maintenant dès l'envoi.
- *Ne pas appliquer une correction risquée.* Trois failles restent en recommandation parce que les corriger
  changerait une règle de gestion voulue. Savoir dire « je documente, je ne touche pas » fait partie du métier.

**Questions d'entretien (suite)**

3. Pourquoi « mot de passe oublié » doit-il répondre la même chose pour un compte existant ou non ?
4. Que se passe-t-il pour une session volée quand la victime change son mot de passe, avant et après SP-05 ?

## J4 — Pipeline DevSecOps

**Choix**

- *Quatre familles d'outils, parce qu'elles ne voient pas la même chose.* SAST (Semgrep) lit le code sans
  l'exécuter. SCA (`composer audit`, `npm audit`) compare les paquets à une base de vulnérabilités connues.
  La recherche de secrets (Gitleaks) lit l'historique git. DAST (OWASP ZAP) observe l'application qui tourne.
  Exemple : l'absence d'en-têtes (SP-01) est invisible pour le SAST et évidente pour le DAST.
- *Un seuil explicite.* Le pipeline échoue sur « haut » et « critique » seulement. Alternative écartée : échouer
  sur tout, qui pousse à désactiver l'outil au premier faux positif.
- *Trier les faux positifs par écrit.* Un commentaire `nosemgrep` dit pourquoi la règle ne s'applique pas ici.
  Alternative écartée : modifier le code juste pour faire taire l'outil.
- *Épingler les outils.* Version et empreinte (`@sha256:…`) : le pipeline d'hier et celui de demain exécutent
  le même outil, et Dependabot propose les mises à jour. C'est la protection contre une attaque sur la chaîne
  d'approvisionnement.
- *Jamais la production.* ZAP vise `php artisan serve` démarré dans le job, avec une base SQLite vide.

**À coder toi-même** : ajoute au job `zap` une étape qui échoue si l'en-tête `Content-Security-Policy` manque
sur `/login` (`curl -sI "$TARGET/login" | grep -qi '^content-security-policy:'`). Elle est réussie quand le
job reste vert, et qu'il devient rouge si tu retires le middleware dans une branche d'essai.

**Questions d'entretien**

1. Quelle différence entre SAST, DAST et SCA ? Donne une faille que chacun trouve et que les autres ne voient pas.
2. Qu'est-ce qu'un faux positif, et comment le traites-tu sans affaiblir le contrôle ?
3. Pourquoi chercher des secrets dans l'historique git, et pas seulement dans les fichiers actuels ?

## J5 — Rapport et politique de signalement

**Choix**

- *Un score CVSS se défend ligne par ligne.* Exemple SP-10 : réseau (AV:N), complexité haute parce qu'il faut
  un serveur qui transmette un `Host` inconnu (AC:H), aucun compte requis (PR:N), la victime doit cliquer
  (UI:R), confidentialité et intégrité hautes (prise du compte) : 6,8, donc « moyenne ».
- *Un rapport dit aussi ce qui va bien.* La section « Points vérifiés » liste les contrôles sans défaut, avec
  le test qui le prouve. Un audit qui ne trouve que des failles n'a pas regardé partout.
- *`SECURITY.md` : où signaler, quoi attendre, quoi ne pas faire.* Sans lui, un chercheur ouvre une issue
  publique, et la faille est connue de tous avant d'être corrigée.

**À relire toi-même** : la recommandation R7 est appliquée (`sanctum:prune-expired --hours=24` une fois par jour
dans `routes/console.php`, testé dans `tests/Feature/ScheduleTest.php`). Explique pourquoi la tâche peut partir de
4 h à 4 h 59 plutôt qu'à une minute précise, et pourquoi un jeton expiré est gardé encore 24 heures.

**Questions d'entretien**

1. Explique le vecteur CVSS d'une des failles du rapport : pourquoi ces valeurs et pas d'autres ?
2. Pourquoi trois failles sont-elles restées en « recommandé » plutôt que corrigées ?
3. Qu'est-ce que la divulgation responsable ?
