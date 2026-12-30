# Sefaresh Yar (Laravel) — one shared image for app / queue / scheduler.
# Base is Debian bookworm-slim (php:8.4-cli-bookworm). No Node build is
# needed: the panel and landing use static CSS in public/ and Filament
# assets are published by Composer's post-autoload script.
FROM php:8.4-cli-bookworm AS vendor
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libzip-dev libsqlite3-dev libonig-dev libxml2-dev \
        libcurl4-openssl-dev libicu-dev \
    && docker-php-ext-install pdo_sqlite zip mbstring xml curl bcmath intl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && php artisan filament:upgrade

FROM php:8.4-cli-bookworm AS app
RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev libsqlite3-dev libonig-dev libxml2-dev \
        libcurl4-openssl-dev libicu-dev \
    && docker-php-ext-install pdo_sqlite zip mbstring xml curl bcmath intl \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /var/www/html
COPY --from=vendor /var/www/html /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs storage/app/private \
        bootstrap/cache database/sqlite-data \
    && chown -R www-data:www-data storage bootstrap/cache database/sqlite-data
ENV APP_LOCALE=fa APP_FALLBACK_LOCALE=en APP_TIMEZONE=Asia/Tehran TZ=Asia/Tehran
EXPOSE 8050
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8050"]
