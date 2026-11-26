FROM php:8.2-apache-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j "$(nproc)" gd \
    && rm -rf /var/lib/apt/lists/*

FROM runtime AS dependencies

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html
COPY src/ ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install \
    --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader

FROM runtime

ENV APP_ENV=production \
    APP_DEBUG=false \
    CACHE_DRIVER=file \
    LOG_CHANNEL=stderr \
    SESSION_DRIVER=file \
    SESSION_SECURE_COOKIE=true \
    PORT=10000

WORKDIR /var/www/html
COPY --from=dependencies /var/www/html/ ./
COPY docker/render/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/render/ports.conf /etc/apache2/ports.conf
COPY --chmod=755 docker/render/start.sh /usr/local/bin/start-walk-quest

RUN a2enmod headers \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage/framework storage/logs bootstrap/cache

EXPOSE 10000
CMD ["start-walk-quest"]
