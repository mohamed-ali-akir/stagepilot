#!/usr/bin/env bash
# Runs composer with PHP 8.4 (required by composer.json).
# Uses the local PHP when it is 8.4+, otherwise the Docker image "stagepilot-php84" (official php:8.4-cli image
# with bcmath, pcntl and pdo_mysql) when it exists. CI always uses a full PHP 8.4.
set -euo pipefail
cd "${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}"

if command -v php >/dev/null 2>&1 && php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);'; then
    exec composer "$@"
fi

if command -v docker >/dev/null 2>&1 && docker image inspect stagepilot-php84 >/dev/null 2>&1; then
    exec docker run --rm --network host -e COMPOSER_ALLOW_SUPERUSER=1 \
        -v "$PWD":"$PWD" -w "$PWD" stagepilot-php84 composer "$@"
fi

echo "PHP 8.4 introuvable : installe PHP 8.4, ou construis l'image locale : docker build -t stagepilot-php84 -f .claude/hooks/php84.Dockerfile .claude/hooks" >&2
exit 1
