ARG PHP_VERSION=8.1
FROM php:${PHP_VERSION}-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev libzip-dev libicu-dev unzip default-mysql-client \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j4 gd pdo_mysql zip intl exif \
 && a2enmod rewrite headers && rm -rf /var/lib/apt/lists/*
RUN { echo 'upload_max_filesize=32M'; echo 'post_max_size=40M'; echo 'memory_limit=512M'; echo 'display_errors=0'; echo 'log_errors=1'; echo 'error_log=/dev/stderr'; } > /usr/local/etc/php/conf.d/contentagent.ini
ENV APACHE_DOCUMENT_ROOT=/var/www/site/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g; s!/var/www/!/var/www/site/!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
 && printf '<Directory /var/www/site/public>\n AllowOverride All\n Require all granted\n Options FollowSymLinks\n</Directory>\n' > /etc/apache2/conf-enabled/site.conf
