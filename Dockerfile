FROM php:8.3-fpm

WORKDIR /var/www/html

# Nginx and Supervisor let Render run a normal HTTP service while PHP-FPM
# handles Laravel requests.
RUN apt-get update && apt-get install -y \
    git \
    curl \
    nginx \
    supervisor \
    gettext-base \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    zip \
    unzip \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip

# Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Copy application
COPY . .

# Install dependencies (no dev)
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Permissions
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

COPY docker/nginx.conf /etc/nginx/templates/default.conf.template
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/nwaat-entrypoint

RUN chmod +x /usr/local/bin/nwaat-entrypoint \
    && rm -f /etc/nginx/sites-enabled/default

EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/nwaat-entrypoint"]
