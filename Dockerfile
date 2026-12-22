# The service's one image: FrankenPHP serves HTTP; the same image runs the migrations and the
# worker (outbox relay, event consumer, scheduled jobs).
FROM dunglas/frankenphp:1.14.1-php8.5-alpine AS base
RUN install-php-extensions pdo_pgsql apcu opcache sockets pcntl intl zip opentelemetry amqp
COPY --from=composer:2.11.3 /usr/bin/composer /usr/bin/composer
# Errors go to the log, never into an answer: PHP's default prints them, and an answer with an error
# printed in it is a 200, so /health would say all is well with the database down
RUN printf 'display_errors=0\nlog_errors=1\n' > "$PHP_INI_DIR/conf.d/errors.ini"
ENV APP_ENV=prod SERVER_NAME=":8080" COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

FROM base AS dev
# Tests and static analysis: the source is mounted, dependencies include the dev tools.
ENV APP_ENV=test

FROM base AS prod
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY . .
# var/traces made here, owned by www-data: an empty volume mounted on it (compose.yaml) starts
# with its owner, so the service can write the runs it keeps
RUN composer dump-autoload --no-dev --classmap-authoritative \
 && mkdir -p var/traces \
 && chown -R www-data:www-data /data/caddy /config/caddy var
COPY Caddyfile /etc/frankenphp/Caddyfile
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=5s --retries=20 CMD wget -q -O /dev/null http://127.0.0.1:8080/health || exit 1
