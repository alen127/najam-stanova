FROM dunglas/frankenphp:1-php8.6 AS base

RUN install-php-extensions intl opcache pdo_sqlite zip
COPY --from=composer/composer:2-bin /composer /usr/bin/composer
WORKDIR /app

# compose.yaml builds this one.
FROM base AS dev

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader
COPY . .
# compose.yaml runs the app as the owner of the checkout, who must be able to rebuild the cache.
RUN composer dump-autoload && composer run-script auto-scripts \
    && mkdir -p var/data \
    && chmod -R a+rwX var

# The web server by default, the worker with `bin/console messenger:consume scheduler_default -vv`. Everything they
# write goes to var/data/ (a volume) or /tmp, so the root filesystem can be read-only.
FROM base AS prod

# The build writes the container and the warmed caches to var/cache/prod/. The cache that the app writes while it
# runs (Doctrine's query cache, the readers that JsonStreamer generates for a new type) goes to /tmp/cache/prod/.
ENV APP_ENV=prod \
    APP_BUILD_DIR=var/cache \
    APP_CACHE_DIR=/tmp/cache \
    SERVER_NAME=:8080 \
    XDG_CONFIG_HOME=/tmp/caddy \
    XDG_DATA_HOME=/tmp/caddy
# Without the capability to bind ports below 1024, the binary also runs in a container that drops all capabilities.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && setcap -r /usr/local/bin/frankenphp \
    && useradd --uid 1000 --no-create-home app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader --no-dev
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && composer run-script auto-scripts \
    && bin/console asset-map:compile \
    && mkdir -p var/data \
    && chown app:app var/data \
    && rm -rf /tmp/cache
USER app
EXPOSE 8080
