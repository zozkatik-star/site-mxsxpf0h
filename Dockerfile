FROM php:8.3-apache
RUN docker-php-ext-install mysqli pdo pdo_mysql && a2enmod rewrite
ENV PORT=10000
RUN sed -i 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf && sed -i 's/:80/:${PORT}/' /etc/apache2/sites-available/000-default.conf
COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html
EXPOSE 10000
