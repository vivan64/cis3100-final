# ListingLab AI worker: receives Pub/Sub pushes (cloud) or polls Postgres (local), calls Vertex AI,
# and saves the results. Build from the repo root:  docker build -f ai-worker/Dockerfile -t listinglab-ai-worker .

# ---------- Stage 1: download the PHP libraries (Google Cloud SDKs) with Composer ----------
FROM composer:2 AS vendor
WORKDIR /build
COPY composer.json ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    --no-scripts '--ignore-platform-req=ext-*'

# ---------- Stage 2: Apache + PHP runtime ----------
FROM php:8.3-apache AS production

# PostgreSQL driver, bcmath (protobuf) and pcntl (so the local poller stops cleanly)
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql bcmath pcntl \
 && apt-mark manual libpq5 \
 && apt-get purge -y --auto-remove libpq-dev \
 && rm -rf /var/lib/apt/lists/*

# AI calls on videos can take a while, so allow longer requests than the web app
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf '%s\n' 'memory_limit = 512M' 'max_execution_time = 300' 'expose_php = Off' \
      > "$PHP_INI_DIR/conf.d/listinglab.ini"

ENV PORT=8080
ENV APACHE_DOCUMENT_ROOT=/var/www/html/ai-worker/public
RUN sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
 && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
 && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && printf '%s\n' 'ServerName localhost' 'ServerTokens Prod' 'ServerSignature Off' > /etc/apache2/conf-available/listinglab.conf \
 && a2enconf listinglab

RUN useradd --uid 1000 --user-group --no-create-home --shell /usr/sbin/nologin appuser \
 && mkdir -p /data/uploads \
 && chown -R appuser:appuser /var/run/apache2 /var/lock/apache2 /var/log/apache2 /data/uploads
ENV APACHE_RUN_USER=appuser APACHE_RUN_GROUP=appuser

WORKDIR /var/www/html
COPY --from=vendor /build/vendor ./vendor
COPY shared/ shared/
COPY db/ db/
COPY bin/ bin/
COPY ai-worker/ ai-worker/

USER appuser
EXPOSE 8080
# Cloud Run: Apache answers the Pub/Sub pushes. Locally, docker-compose runs the poller instead.
CMD ["apache2-foreground"]
