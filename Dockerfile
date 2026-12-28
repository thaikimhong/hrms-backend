FROM php:8.3-apache

# mbstring is already built in; MySQL access is not.
RUN docker-php-ext-install pdo_mysql

# The code is inside the image, so it runs without a bind mount.
# (hrms-backend/docker-compose.yml still mounts over it for development.)
# The folder name is part of the URL, see public/.htaccess.
COPY . /var/www/html/hrms-backend
RUN chown -R www-data:www-data /var/www/html/hrms-backend/storage
