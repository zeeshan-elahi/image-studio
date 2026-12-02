# One image running the web server, one queue worker and the scheduler.

FROM php:8.4-apache AS base

RUN apt-get update \
	&& apt-get install -y --no-install-recommends libpq-dev supervisor unzip \
	&& docker-php-ext-install pdo_pgsql pcntl \
	&& rm -rf /var/lib/apt/lists/* \
	&& cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /var/www/html


FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader


FROM node:24-slim AS assets

WORKDIR /build
COPY package.json package-lock.json .npmrc ./
RUN npm ci
COPY vite.config.js tailwind.config.js postcss.config.js ./
COPY resources ./resources
COPY public ./public
# The front end imports Ziggy, and Tailwind reads Laravel's pagination views, both from vendor.
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build


FROM base AS runtime

ENV APP_NAME="Image Studio" \
	APP_ENV=production \
	APP_DEBUG=false \
	LOG_CHANNEL=stderr \
	LOG_LEVEL=info \
	DB_CONNECTION=pgsql \
	SESSION_DRIVER=database \
	SESSION_SECURE_COOKIE=true \
	CACHE_STORE=database \
	QUEUE_CONNECTION=database \
	MAIL_MAILER=log \
	PORT=10000

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
COPY --from=assets /build/public/build ./public/build

# The writable folders are created empty, so no local logs, sessions or compiled views are copied in.
RUN mkdir -p storage/app storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache \
	&& composer dump-autoload --no-dev --optimize --no-interaction \
	&& chown -R www-data:www-data storage bootstrap/cache \
	&& cp docker/apache.conf /etc/apache2/sites-available/000-default.conf \
	&& echo 'Listen ${PORT}' > /etc/apache2/ports.conf

EXPOSE 10000

# The base image stops with SIGWINCH, which suits Apache alone. Here the supervisor is the first
# process, and it passes each program its own stop signal.
STOPSIGNAL SIGTERM

CMD ["sh", "/var/www/html/docker/start.sh"]
