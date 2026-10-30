FROM php:8.2-apache
RUN docker-php-ext-install mysqli && mkdir -p /var/lib/tracker && chown www-data:www-data /var/lib/tracker
COPY public/ /var/www/html/
