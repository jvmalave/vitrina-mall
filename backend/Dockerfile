FROM php:8.4-fpm-alpine

# Instalar dependencias del sistema operativo y herramientas de compilación
RUN apk add --no-cache \
    postgresql-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libwebp-dev \
    icu-dev \
    libzip-dev \
    zip \
    unzip \
    git \
    curl \
    linux-headers \
    $PHPIZE_DEPS

# Configurar y compilar extensiones oficiales de PHP requeridas por la arquitectura
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        pgsql \
        gd \
        intl \
        bcmath \
        zip \
        opcache

# Instalar extensión phpredis mediante PECL
RUN pecl install redis \
    && docker-php-ext-enable redis

# Instalar Composer versión 2 oficial
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Configurar directorio de trabajo
WORKDIR /var/www/html

# Exponer el puerto estándar de PHP-FPM hacia la red interna de Docker
EXPOSE 9000

CMD ["php-fpm"]