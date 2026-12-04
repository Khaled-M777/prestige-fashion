FROM php:8.3-fpm-alpine

# مكتبات النظام
RUN apk add --no-cache \
    bash git curl unzip zip \
    libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev \
    oniguruma-dev icu-dev postgresql-dev linux-headers \
    $PHPIZE_DEPS

# إضافات PHP المطلوبة للمشروع
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql pgsql zip gd bcmath intl mbstring opcache pcntl exif

# Redis extension
RUN pecl install redis && docker-php-ext-enable redis

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY php.ini /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html
