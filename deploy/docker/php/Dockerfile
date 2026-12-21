FROM php:8.4.27-fpm-alpine

RUN apk add --no-cache su-exec git postgresql17-client libpq-dev linux-headers icu-dev icu-libs $PHPIZE_DEPS \
    && docker-php-ext-install pdo_pgsql bcmath intl \
    && pecl install redis pcov \
    && docker-php-ext-enable redis pcov \
    && apk del $PHPIZE_DEPS linux-headers icu-dev

# Dev tooling (PHPStan/Infection) needs a large CLI memory limit. The stock image
# defaults to 128M, which crashes PHPStan's parallel workers.
RUN printf 'memory_limit=-1\n' > /usr/local/etc/php/conf.d/zz-intelliconops.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY deploy/docker/php/entrypoint.sh /usr/local/bin/intelliconops-entrypoint
RUN chmod +x /usr/local/bin/intelliconops-entrypoint \
    && mkdir -p storage/app/private \
    && chown -R www-data:www-data storage
USER www-data
HEALTHCHECK --interval=10s --timeout=5s --retries=12 \
    CMD php -r 'new PDO(sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE")), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));' || exit 1
ENTRYPOINT ["intelliconops-entrypoint"]
CMD ["php-fpm"]
