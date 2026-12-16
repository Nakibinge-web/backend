FROM php:8.5-apache

WORKDIR /var/www/html

# Install system utilities required by Composer and runtime tooling
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Install required PHP extensions (OPcache is built into PHP 8.5 core)
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions \
        pdo_mysql \
        zip \
        gd \
        intl \
        bcmath \
        exif \
        pcntl

# Ensure only mpm_prefork is loaded (required by mod_php) and enable rewrite/headers
RUN a2dismod mpm_event mpm_worker 2>/dev/null || true \
    && rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* \
    && a2enmod mpm_prefork rewrite headers

# Configure Apache DocumentRoot -> /var/www/html/public and production PHP settings
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
RUN printf '%s\n' \
        'ServerName localhost' \
        > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername \
    && printf '%s\n' \
        'memory_limit=256M' \
        'upload_max_filesize=10M' \
        'post_max_size=12M' \
        'max_execution_time=120' \
        'expose_php=Off' \
        'opcache.enable=1' \
        'opcache.memory_consumption=128' \
        'opcache.interned_strings_buffer=16' \
        'opcache.max_accelerated_files=10000' \
        'opcache.validate_timestamps=0' \
        > /usr/local/etc/php/conf.d/zz-railway.ini

# Install Composer 2
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install production PHP dependencies first for optimal Docker layer caching
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts

# Copy application source
COPY . .

# Finish autoload optimization and ensure writable Laravel storage/cache directories
RUN composer dump-autoload --no-dev --optimize \
    && mkdir -p storage/framework/cache/data \
                storage/framework/sessions \
                storage/framework/views \
                storage/logs \
                storage/app/public \
                bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwx storage bootstrap/cache

# Install entrypoint script (normalize Windows CRLF -> LF safely) and verify Apache config
COPY docker/railway-entrypoint.sh /usr/local/bin/railway-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/railway-entrypoint.sh \
    && chmod +x /usr/local/bin/railway-entrypoint.sh \
    && apache2ctl -t

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/railway-entrypoint.sh"]
CMD ["web"]
