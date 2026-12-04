FROM php:8.3-fpm-alpine

RUN apk add --no-cache \
    bash git curl unzip zip \
    libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev \
    oniguruma-dev icu-dev postgresql-dev linux-headers \
    $PHPIZE_DEPS

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql pgsql zip gd bcmath intl mbstring opcache pcntl exif

RUN pecl install redis && docker-php-ext-enable redis

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html
