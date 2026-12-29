# Dev lokal saja. Laravel 5.8 / PHPUnit 7.5 butuh PHP 7.4 (lihat composer.json).
FROM composer:2 AS composer

FROM php:7.4-apache

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql gd zip intl bcmath exif pcntl opcache

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-uudp.ini

ENV APACHE_DOCUMENT_ROOT=/var/www/html/uudp/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && echo 'ServerName localhost' >> /etc/apache2/apache2.conf \
 && a2enmod rewrite headers

# Samakan UID www-data dengan user host supaya storage/ bisa ditulis dari dua sisi.
ARG HOST_UID=501
RUN usermod -o -u ${HOST_UID} www-data && chown www-data /var/www

WORKDIR /var/www/html/uudp
