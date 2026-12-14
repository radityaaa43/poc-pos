# Production image, built by Coolify from docker-compose.prod.yml (docs/deployment.md).
# FrankenPHP = Caddy + PHP 8.4 in one process. Local development uses docker/php/Dockerfile.

FROM node:22-bookworm-slim AS assets
WORKDIR /app
# puppeteer is in package.json but the app does not use it; its Chrome download fails on ARM64.
ENV PUPPETEER_SKIP_DOWNLOAD=true
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
ARG VITE_APP_NAME=POS
RUN npm run build

FROM dunglas/frankenphp:1-php8.4-bookworm
RUN install-php-extensions pdo_mysql gd zip intl bcmath exif pcntl opcache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' "memory_limit=512M" "upload_max_filesize=20M" "post_max_size=25M" \
        "opcache.validate_timestamps=0" > "$PHP_INI_DIR/conf.d/zz-app.ini"

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
COPY --from=assets /app/public/build ./public/build
# No scripts: package:discover would boot the app without its env; Laravel builds the manifest on first boot.
RUN composer dump-autoload --optimize --no-dev --no-scripts \
    && chmod +x docker/prod/start.sh

# TLS ends at Coolify's proxy; FrankenPHP serves plain HTTP on :80 inside the network.
ENV SERVER_NAME=:80
EXPOSE 80
ENTRYPOINT ["docker/prod/start.sh"]
CMD ["app"]
