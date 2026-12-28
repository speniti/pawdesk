# Tag floating pinnati a digest (#74): un rebuild produce lo stesso contenuto
# e un tag compromesso non può entrare nella build. Il digest è quello
# dell'index multi-arch; gli aggiornamenti li propone Dependabot (ecosistema
# docker). Digest PHP risolto il 2026-12-02 (#87), Node il 2026-11-26 via registry API.
FROM serversideup/php:8.6-frankenphp@sha256:37c8879e929f8c9f2920a7ef5a0d018df6a87bf5cc6abfc33234c1105593f627 AS dev

USER root

# gd serve ai canarini pixel di FaviconTest nel container dev (#260): ext-gd
# è in require-dev e il composer install --no-dev del target php-deps non la
# verifica, quindi la build production non dipende da gd — il guard Pest
# DockerPhpExtensionsTest è l'unica rete CI per le estensioni require-dev
# dell'immagine (#218, #260).
RUN install-php-extensions gd intl

USER www-data

FROM dev AS php-deps

USER root

COPY composer.json composer.lock ./
RUN composer install \
    --no-interaction \
    --no-plugins \
    --no-scripts \
    --prefer-dist \
    --no-dev \
    --optimize-autoloader \
    && composer clear-cache

# 24-alpine invece di lts-alpine: major esplicito, allineato alla CI
# (actions/setup-node usa node-version: 24).
FROM node:24-alpine@sha256:116b800c3754b440ee0aa3ed2f20f5bf3d99a554bfd9adeea09ea8017f6e85f5 AS node

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.mjs ./
COPY resources/ resources/
COPY app/ app/

# The Filament panel theme imports the base theme and scans views from vendor
COPY --from=php-deps /var/www/html/vendor/ vendor/

RUN npm run build

FROM dev AS production

USER root

COPY --from=php-deps /var/www/html/vendor/ vendor/

COPY . .

COPY --from=node /app/public/build public/build

RUN composer dump-autoload --optimize

RUN chown -R www-data:www-data /var/www/html/storage \
    && chown -R www-data:www-data /var/www/html/bootstrap/cache \
    && chown www-data:www-data /var/www/html/database \
    && chown www-data:www-data /var/www/html/public

USER www-data
