FROM php:8.3-apache

# mbstring is already built in; MySQL access is not.
RUN docker-php-ext-install pdo_mysql
