
FROM php:8.3-apache

# Install system dependencies and PostgreSQL development libraries
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        unzip \
        libzip-dev \
        libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite headers expires deflate \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

# Copy Composer dependency files
COPY composer.json composer.lock ./

# Install production dependencies using the lock file
RUN php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');" \
    && php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer \
    && rm /tmp/composer-setup.php \
    && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

# Copy application files
COPY . .

# Create writable directories
RUN mkdir -p \
        /var/www/html/api/cache \
        /var/www/html/storage/backups \
        /var/www/html/public/uploads \
    && chown -R www-data:www-data \
        /var/www/html/api/cache \
        /var/www/html/storage \
        /var/www/html/public/uploads

# Configure Apache
COPY deploy/apache-joblink.conf /etc/apache2/sites-available/000-default.conf

# Configure application entrypoint
COPY deploy/entrypoint.sh /usr/local/bin/joblink-entrypoint

RUN chmod +x /usr/local/bin/joblink-entrypoint

EXPOSE 10000

CMD ["/usr/local/bin/joblink-entrypoint"]
