FROM dunglas/frankenphp:1-php8.6

RUN install-php-extensions intl opcache pdo_sqlite zip
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload && composer run-script auto-scripts
