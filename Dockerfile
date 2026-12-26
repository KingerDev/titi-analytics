# ---- 1. composer závislosti ----
FROM serversideup/php:8.4-cli AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# ---- 2. build frontend assetov ----
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# ---- 3. aplikácia ----
FROM serversideup/php:8.4-fpm-nginx
ENV AUTORUN_ENABLED=false
ENV SSL_MODE=off
USER root
RUN install-php-extensions gd exif
# Tunel k databáze e-shopu (docker/db-tunel/run)
RUN apt-get update && apt-get install -y --no-install-recommends openssh-client && rm -rf /var/lib/apt/lists/*
COPY --chmod=644 docker/db_tunel_known_hosts /etc/ssh/db_tunel_known_hosts
COPY --chmod=755 docker/db-tunel /etc/s6-overlay/s6-rc.d/db-tunel
RUN touch /etc/s6-overlay/user-bundles.d/user/contents.d/db-tunel
USER www-data
WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --chown=www-data:www-data . .
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
RUN composer dump-autoload --optimize --no-dev