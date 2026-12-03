# Local PHP 8.4 for machines that only have an older PHP (used by .claude/hooks/composer.sh).
# Build: docker build -t stagepilot-php84 -f .claude/hooks/php84.Dockerfile .claude/hooks
# Only extensions bundled with PHP: intl, gmp and zip are missing, the CI (full PHP 8.4) remains the reference.
FROM php:8.4-cli
RUN docker-php-ext-install -j4 bcmath pcntl pdo_mysql \
 && echo 'memory_limit=-1' > /usr/local/etc/php/conf.d/memory.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
