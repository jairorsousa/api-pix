FROM composer:2.9 AS vendor

WORKDIR /app

COPY composer.json ./
COPY src ./src

RUN composer dump-autoload \
    --no-dev \
    --classmap-authoritative \
    --no-interaction

FROM php:8.4-apache-bookworm

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends curl libcurl4-openssl-dev libonig-dev; \
    docker-php-ext-install -j"$(nproc)" curl mbstring; \
    docker-php-ext-enable opcache; \
    a2enmod headers; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY --from=vendor /app/vendor ./vendor
COPY --chown=www-data:www-data composer.json bootstrap.php ./
COPY --chown=www-data:www-data public ./public
COPY --chown=www-data:www-data src ./src
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/entrypoint.sh /usr/local/bin/pix-bb-entrypoint

RUN set -eux; \
    chmod 0755 /usr/local/bin/pix-bb-entrypoint; \
    mkdir -p storage/cache storage/logs; \
    chown -R www-data:www-data storage; \
    chmod 0700 storage/cache storage/logs

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl --fail --silent --show-error http://127.0.0.1/health >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/pix-bb-entrypoint"]
CMD ["apache2-foreground"]
