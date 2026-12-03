#!/bin/bash
# Runs ON THE SERVER after `git push alwaysdata main` (see deploy/README.md). Never touches the database content.
set -e
cd "$HOME/stagepilot"

git --git-dir="$HOME/stagepilot.git" --work-tree="$HOME/stagepilot" checkout -f main

if [ ! -f .env ]; then
    cp deploy/env.production .env
    echo ">> .env créé : ajoute les adresses invitées dans INVITED_EMAILS"
fi
mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache

# Company pages are downloaded with curl (checked IP, size limit): without the extension, every page stays empty
# and no website or email is found any more. A warning only: the site itself still works.
if ! php -r 'exit(extension_loaded("curl") ? 0 : 1);'; then
    echo ">> ATTENTION : extension PHP curl absente : les sites et les emails des entreprises ne seront plus trouvés."
    echo ">>             Activer l'extension curl de PHP sur le serveur, puis redéployer."
fi

composer install --no-dev --optimize-autoloader --no-interaction --no-progress
# after composer (artisan needs vendor/), and only once: a new key would make the stored Gmail passwords unreadable
# (with or without quotes: deploy/set_env.php writes its values between single quotes)
grep -qE "^APP_KEY=[\"']?base64:" .env || php artisan key:generate --force
# a copy of the database before changing its structure (only when a migration is waiting: the nightly backups
# are not pushed out by every deployment). A failed copy does not stop the deployment: the code is already in place.
if ! php artisan migrate:status --pending=1 > /dev/null 2>&1; then
    php artisan stagepilot:backup || echo ">> ATTENTION : sauvegarde impossible avant la migration"
fi
php artisan migrate --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan optimize
# The worker started by cron.sh can run for up to ~10 minutes with the OLD code in memory, against the database
# that was just migrated. This tells it to stop after its current job; the next cron run starts it with the new code.
php artisan queue:restart

echo ">> StagePilot à jour"
