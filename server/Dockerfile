# The release: the website, the workers and the clock. The server before it is in front.Dockerfile, the database in db.Dockerfile.
# Every version is written out, so the same commit gives the same release next year.

FROM php:8.5.14-fpm-trixie AS php
ADD --checksum=sha256:2f9a863fcf606b8180893334724f6bd5cb1581fbbe168d433432334d250b3161 --chmod=0755 \
    https://github.com/mlocati/docker-php-extension-installer/releases/download/2.13.4/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql redis gd exif intl pcntl bcmath zip
COPY server/php.ini /usr/local/etc/php/conf.d/zz-poshora.ini
COPY server/fpm.conf /usr/local/etc/php-fpm.d/zz-poshora.conf
WORKDIR /app

FROM composer:2.11.4 AS composer

FROM php AS packages
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress
COPY . .
RUN rm -rf server package.json package-lock.json tsconfig.json vite.config.js resources/js resources/css \
    && composer dump-autoload --no-dev --no-scripts --classmap-authoritative \
    && mkdir -p bootstrap/cache storage/app storage/logs storage/framework storage/reports public/photos shared \
    && chown -R www-data:www-data bootstrap/cache storage public/photos shared

FROM node:24.24.0-trixie-slim AS pages
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY . .
RUN npm run build

# The code belongs to root, and the website runs as somebody else. So it cannot change itself.
FROM php AS app
COPY --from=packages /app /app
COPY --from=pages /app/public/build /app/public/build
COPY --chmod=0755 server/start.sh /usr/local/bin/start
COPY --chmod=0755 server/publish.sh /usr/local/bin/publish
USER www-data
ENTRYPOINT ["start"]
CMD ["php-fpm"]

