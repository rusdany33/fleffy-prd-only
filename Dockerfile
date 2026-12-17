# Satu image untuk versi online: website (React) dan API (PHP) lewat FrankenPHP.
FROM node:22-alpine AS web
WORKDIR /web
COPY apps/web/package.json apps/web/package-lock.json ./
RUN npm ci
COPY apps/web ./
RUN npm run build:api

FROM dunglas/frankenphp:1-php8.3-alpine
RUN install-php-extensions pdo_mysql && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /app
COPY Caddyfile /etc/caddy/Caddyfile
COPY apps/api/public ./api/public
COPY apps/api/src ./api/src
COPY apps/api/certs ./api/certs
COPY --from=web /web/dist ./web
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
