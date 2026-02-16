FROM php:8.4-fpm-alpine

# 1. Обновляем индекс пакетов + добавляем нужные зависимости
RUN apk update --no-cache && apk upgrade --no-cache \
    && apk add --no-cache \
        git \
        unzip \
        libzip-dev \
        icu-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        rabbitmq-c-dev \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
    # 2. Конфигурируем и устанавливаем расширения
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        pdo_mysql \
        zip \
        intl \
        gd \
        bcmath \
    # 3. Устанавливаем pecl-расширения (amqp + redis)
    && pecl install amqp redis \
    && docker-php-ext-enable amqp redis \
    # 4. Чистим после себя (важно для уменьшения размера образа)
    && apk del .build-deps \
    && rm -rf /tmp/* /var/cache/apk/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Права
RUN chown -R www-data:www-data /var/www/html
