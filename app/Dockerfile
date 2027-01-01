# Une image pour web, worker, scheduler et migrate : seule la commande change.
FROM dunglas/frankenphp:1-php8.5-bookworm AS base
RUN install-php-extensions pdo_pgsql redis intl pcntl bcmath \
    && setcap -r /usr/local/bin/frankenphp
WORKDIR /app

FROM node:24-bookworm-slim AS node

# Wayfinder génère les routes typées avec artisan : PHP et Node dans la même étape.
FROM base AS build
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund
COPY . .
# La clé ne sert qu'à démarrer Laravel pour générer les routes : elle n'est écrite nulle part.
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-interaction \
    && APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" npm run build \
    && rm -rf node_modules renderer tests docker bin database/demo bootstrap/cache/*.php

FROM base
LABEL org.opencontainers.image.source=https://github.com/n-ramos/DomainPilot org.opencontainers.image.licenses=AGPL-3.0-only
ENV APP_ENV=production LOG_CHANNEL=stderr XDG_CONFIG_HOME=/tmp/caddy XDG_DATA_HOME=/tmp/caddy
COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-domainpilot.ini
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/domainpilot
COPY --from=build /app /app
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 8080
ENTRYPOINT ["sh", "/usr/local/bin/domainpilot"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
