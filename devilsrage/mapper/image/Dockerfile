# Devil's Rage: the mapper's image, built by the "Server" workflow on GitHub (deploy-mapper) and
# pulled by the server, which no longer builds anything (28 Dec).
# Follows upstream's dockerfiles/common/frankenPHP/Dockerfile (wormholesystems-containers); what
# differs: the app is copied from this repo, and what only the build needs (node_modules, the
# downloaded SDE) stays out of the final image, which has one copy of /app instead of two.
#   docker build -f devilsrage/mapper/image/Dockerfile .
FROM dunglas/frankenphp:builder-php8.4 AS builder

RUN apt-get update && apt-get install -y --no-install-recommends \
    autoconf \
    unzip \
    libpq-dev \
    libonig-dev \
    libssl-dev \
    libxml2-dev \
    libcurl4-openssl-dev \
    libicu-dev \
    libzip-dev \
    nodejs \
    npm \
    wget \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions bz2 pcntl pdo_mysql sockets zip redis \
    && rm -rf /tmp/* /var/tmp/*

RUN wget -q https://github.com/aptible/supercronic/releases/download/v0.2.38/supercronic-linux-amd64 -O /usr/bin/supercronic \
    && chmod +x /usr/bin/supercronic \
    && mkdir -p /etc/supercronic \
    && echo "*/1 * * * * php /app/artisan schedule:run --no-interaction" > /etc/supercronic/laravel

RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

WORKDIR /app
COPY . /app

RUN composer install --no-dev --prefer-dist --optimize-autoloader

ARG VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST \
    VITE_REVERB_PORT \
    VITE_REVERB_SCHEME
ENV VITE_REVERB_APP_KEY=${VITE_REVERB_APP_KEY} \
    VITE_REVERB_HOST=${VITE_REVERB_HOST} \
    VITE_REVERB_PORT=${VITE_REVERB_PORT} \
    VITE_REVERB_SCHEME=${VITE_REVERB_SCHEME}

RUN php artisan wayfinder:generate
RUN npm ci
RUN php artisan sde:download \
    && php artisan generate:static-data
RUN npm run build \
    && rm -rf node_modules storage/sde storage/app/sde /root/.npm /root/.composer

FROM dunglas/frankenphp:php8.4

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    libicu-dev \
    libzip-dev \
    procps \
    && apt-get autoremove -y && apt-get clean && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

COPY ./devilsrage/mapper/image/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]

RUN install-php-extensions bz2 pcntl pdo_mysql sockets zip redis \
    && rm -rf /tmp/* /var/tmp/*

WORKDIR /app

COPY --from=builder /usr/bin/supercronic /usr/bin/supercronic
COPY --from=builder /etc/supercronic/laravel /etc/supercronic/laravel
COPY --from=builder --chown=www-data:www-data /app /app

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
