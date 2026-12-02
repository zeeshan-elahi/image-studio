#!/bin/sh
# Container start: check settings, cache, migrate, then run the three processes.
set -eu

cd /var/www/html

: "${APP_KEY:?APP_KEY is required}"
: "${APP_URL:?APP_URL is required}"
: "${DB_URL:?DB_URL is required}"

# Run artisan as the web user, so the files it writes stay writable by the app.
run_artisan() {
	runuser -u www-data -- php artisan "$@"
}

# Cached here and not at build time, because the settings only exist at run time.
run_artisan optimize
run_artisan migrate --force

exec supervisord -c /var/www/html/docker/supervisord.conf
