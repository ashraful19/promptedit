# Production image. Local development uses Sail (compose.yaml).

FROM serversideup/php:8.5-fpm-nginx AS app
ENV PHP_OPCACHE_ENABLE=1
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY --chown=www-data:www-data . .
RUN composer dump-autoload --no-dev --optimize

FROM node:22-alpine AS assets
WORKDIR /app
ENV VITE_APP_NAME=PromptEdit
COPY package.json package-lock.json .npmrc ./
RUN npm ci
COPY . .
# app.js imports Ziggy from vendor/.
COPY --from=app /var/www/html/vendor/tightenco/ziggy vendor/tightenco/ziggy
RUN npm run build

FROM app
COPY --chown=www-data:www-data --from=assets /app/public/build public/build
