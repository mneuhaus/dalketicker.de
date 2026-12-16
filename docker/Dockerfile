FROM dunglas/frankenphp:1-php8.4

# PHP extensions needed for Symfony + PostgreSQL
RUN install-php-extensions \
    pdo_pgsql \

# pdftotext: the sport check reads training plans that clubs publish as PDF.
RUN apt-get update \
    && apt-get install -y --no-install-recommends poppler-utils \
    && rm -rf /var/lib/apt/lists/*
    pgsql \
    intl \
    opcache \
    zip \
    gd \
    apcu

# Application PHP settings
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app

# FrankenPHP listens on :80 inside the container; Traefik terminates TLS.
EXPOSE 80
