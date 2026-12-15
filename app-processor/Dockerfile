# ListingLab web front end (app-processor): login + 2FA, uploads, dashboard, search, admin.
# Build from the repo root:  docker build -f app-processor/Dockerfile -t listinglab-app-processor .

# ---------- Stage 1: download the PHP libraries (Google Cloud SDKs) with Composer ----------
FROM composer:2 AS vendor
WORKDIR /build
COPY composer.json ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    --no-scripts '--ignore-platform-req=ext-*'

# ---------- Stage 2: Apache + PHP with only what we need ----------
FROM php:8.3-apache AS base

# PostgreSQL driver (+ bcmath for the protobuf library). Build tools are removed afterwards.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql bcmath \
 && apt-mark manual libpq5 \
 && apt-get purge -y --auto-remove libpq-dev \
 && rm -rf /var/lib/apt/lists/*

# PHP settings: 15 MB uploads, hide the PHP version, production error handling
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf '%s\n' 'upload_max_filesize = 16M' 'post_max_size = 20M' 'memory_limit = 256M' \
      'max_execution_time = 120' 'expose_php = Off' > "$PHP_INI_DIR/conf.d/listinglab.ini"

# Apache: listen on $PORT (Cloud Run uses 8080), serve only the public folder, no version banners
ENV PORT=8080
ENV APACHE_DOCUMENT_ROOT=/var/www/html/app-processor/public
RUN a2enmod headers \
 && sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
 && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
 && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && printf '%s\n' 'ServerName localhost' 'ServerTokens Prod' 'ServerSignature Off' \
      'Header always set X-Content-Type-Options "nosniff"' 'Header always set Referrer-Policy "same-origin"' \
      > /etc/apache2/conf-available/listinglab.conf \
 && a2enconf listinglab

# A normal user to run as (not root). Port 8080 doesn't need root.
RUN useradd --uid 1000 --user-group --no-create-home --shell /usr/sbin/nologin appuser \
 && mkdir -p /data/uploads \
 && chown -R appuser:appuser /var/run/apache2 /var/lock/apache2 /var/log/apache2 /data/uploads
ENV APACHE_RUN_USER=appuser APACHE_RUN_GROUP=appuser

# The code is owned by root and read-only for appuser, so a bug can't rewrite it.
WORKDIR /var/www/html
COPY --from=vendor /build/vendor ./vendor
COPY shared/ shared/
COPY db/ db/
COPY bin/ bin/
COPY app-processor/public/ app-processor/public/
COPY docker/app-entrypoint.sh /usr/local/bin/app-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/app-entrypoint.sh && chmod 755 /usr/local/bin/app-entrypoint.sh

# ---------- Stage 3: test image (PHPUnit + the tests). docker compose --profile test run --rm tests ----------
FROM base AS test
ADD https://phar.phpunit.de/phpunit-10.phar /usr/local/bin/phpunit
RUN chmod 755 /usr/local/bin/phpunit
COPY tests/ tests/
COPY phpunit.xml ./
USER appuser
CMD ["phpunit", "--testdox"]

# ---------- Stage 4: production (what Cloud Run runs) ----------
FROM base AS production
USER appuser
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . (getenv("PORT") ?: "8080") . "/healthz.php") === false ? 1 : 0);'
ENTRYPOINT ["app-entrypoint.sh"]
