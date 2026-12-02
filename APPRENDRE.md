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

*(La suite de J3, puis J4 et J5, est ajoutée au fil des jalons.)*
