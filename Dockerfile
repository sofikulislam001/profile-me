FROM php:8.3-apache

# PHP extensions (MySQL) and Apache rewrite
RUN docker-php-ext-install mysqli pdo pdo_mysql \
    && a2enmod rewrite

# Render gives the port through the PORT env var
ENV PORT=10000
RUN sed -i 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf

# index.php first, then index.html
RUN printf 'DirectoryIndex index.php index.html\n' > /etc/apache2/conf-available/dirindex.conf \
    && a2enconf dirindex

COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html

EXPOSE 10000
