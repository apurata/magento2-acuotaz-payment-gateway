# Local dev image: Magento 2.4.8 runtime (PHP 8.3 + Apache). Code lives in the mg_apurata_html volume.
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libxslt1-dev libzip-dev libpng-dev libjpeg62-turbo-dev \
        libfreetype6-dev libwebp-dev libsodium-dev default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl pdo_mysql soap xsl zip sockets ftp opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN { \
      echo 'memory_limit=4G'; \
      echo 'max_execution_time=1800'; \
      echo 'realpath_cache_size=10M'; \
      echo 'opcache.memory_consumption=512'; \
      echo 'opcache.max_accelerated_files=60000'; \
    } > /usr/local/etc/php/conf.d/magento.ini \
    && sed -ri 's!/var/www/html!/var/www/html/pub!g; s!<VirtualHost \*:80>!<VirtualHost *:8082>!' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!^Listen 80$!Listen 8082!' /etc/apache2/ports.conf \
    && printf '<Directory /var/www/html/pub>\n  AllowOverride All\n</Directory>\n' > /etc/apache2/conf-enabled/magento.conf

WORKDIR /var/www/html
