FROM php:8.2-apache


RUN apt-get update && apt-get install -y libpq-dev \
    && docker-php-ext-install pdo pdo_pgsql pgsql


COPY . /var/www/html/


RUN mkdir -p /var/www/html/uploads/receipts \
    && chmod -R 777 /var/www/html/uploads