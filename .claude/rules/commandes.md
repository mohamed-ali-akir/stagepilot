# Commandes du projet (toujours chargé)

Le `CLAUDE.md` racine est généré par Laravel Boost et ignoré par Git : les consignes versionnées sont ici.

| But | Commande |
|---|---|
| Installer | `composer install && npm install && npm run build && cp .env.example .env && php artisan key:generate && php artisan migrate --seed` |
| Lancer | `composer dev` (serveur, file d'attente, Vite) |
| Vérifier tout | `composer check` (Pint + PHPStan + Pest, puis `ml/check.py` : ruff + mypy + pytest) |
| Tests PHP seuls | `php artisan test --filter=NomDuTest` |
| Corriger le style PHP | `composer lint` |

- PHP 8.4 obligatoire. Sans PHP 8.4 en local : `.claude/hooks/composer.sh <script>` passe par l'image Docker
  `stagepilot-php84` : `docker build -t stagepilot-php84 -f .claude/hooks/php84.Dockerfile .claude/hooks`.
- Le Stop hook (`.claude/hooks/check.sh`) relance la vérification à chaque fin de tour s'il y a des changements.
- Branche de travail du module ML : `ml/classification-reponses`. Jamais de push sur `main`.
- Plan, jalons et décisions : `ml/SPEC.md`. Avancement en cours de session : `.claude/progress.md`.
