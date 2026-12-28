# Webserver für eine Wegwerf-Installation der WoltLab Suite.
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 openssl libfreetype6-dev libjpeg62-turbo-dev \
        libpng-dev libwebp-dev libzip-dev libicu-dev \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && (php -m | grep -q 'Zend OPcache' || docker-php-ext-install opcache) \
 && docker-php-ext-install -j4 gd zip intl pdo_mysql exif bcmath \
 && a2enmod rewrite ssl headers \
 && a2dissite 000-default \
 && printf '%s\n' 'memory_limit=512M' 'max_execution_time=120' 'upload_max_filesize=64M' 'post_max_size=80M' \
        'date.timezone=Europe/Berlin' 'opcache.validate_timestamps=1' 'opcache.revalidate_freq=0' \
        'display_errors=0' 'log_errors=1' 'error_log=/dev/stderr' > /usr/local/etc/php/conf.d/mulink-wsc.ini
COPY site.conf /etc/apache2/sites-enabled/mulink-wsc.conf
COPY tools/ /srv/tools/
