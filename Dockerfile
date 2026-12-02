FROM php:8.2-apache

# Enable Apache modules and .htaccess overrides (protects /data/queue.json)
RUN a2enmod rewrite headers \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html

COPY . /var/www/html/

# Ensure writable data directory with clean initial state
RUN mkdir -p /var/www/html/data \
    && rm -f /var/www/html/data/queue.json \
    && chown -R www-data:www-data /var/www/html/data \
    && chmod 775 /var/www/html/data

# Render injects PORT dynamically (default 10000)
ENV PORT=10000
EXPOSE 10000

CMD ["sh", "-c", "sed -Ei \"s/^Listen [0-9]+/Listen ${PORT}/\" /etc/apache2/ports.conf && sed -Ei \"s/<VirtualHost \\*:[0-9]+>/<VirtualHost *:${PORT}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
