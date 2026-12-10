# CommerceHub API image: PHP 8.5 with the extensions the backend needs.
# One image runs the api, queue and scheduler services in ../../../compose.yaml, which
# bind-mounts the backend source into /var/www/html.
FROM php:8.5-fpm-trixie

# Match the host user so files written to the bind mount stay editable on Linux hosts.
ARG UID=1000
ARG GID=1000

# gd is built with WebP to re-encode uploads (research R11); GD writes no EXIF on output.
# Intervention Image needs exif to auto-orient photos from their EXIF data before that.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libfreetype-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libpq-dev \
        libwebp-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" exif gd intl pcntl pdo_pgsql \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY docker/php/commercehub.ini "$PHP_INI_DIR/conf.d/commercehub.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN groupadd --gid "${GID}" app \
    && useradd --uid "${UID}" --gid app --create-home --shell /bin/bash app

WORKDIR /var/www/html

# compose.yaml mounts a named volume on vendor/. Docker gives a new volume the owner of the
# directory it is mounted over, so the app user can run composer install into it.
RUN mkdir vendor && chown app:app vendor

USER app
