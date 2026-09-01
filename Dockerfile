# ==============================================================================
# Stage 1: Build Frontend Assets (Vite)
# ==============================================================================
FROM node:20-alpine AS frontend-builder

WORKDIR /app

# Copy dependency files
COPY package.json package-lock.json vite.config.mjs ./
COPY resources ./resources
COPY public ./public

# Install dependencies and build assets
RUN npm ci
RUN npm run build

# ==============================================================================
# Stage 2: Production PHP Application with Nginx & Supervisor
# ==============================================================================
FROM php:8.2-fpm-bookworm

# Install system dependencies & Nginx & Supervisor
RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx \
    supervisor \
    git \
    unzip \
    libpq-dev \
    curl \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions helper
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# Install required PHP extensions
RUN install-php-extensions \
    pdo_mysql \
    pdo_sqlite \
    gd \
    intl \
    bcmath \
    zip \
    opcache \
    sodium \
    mbstring \
    exif

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy application source code
COPY . .

# Copy built frontend assets from frontend-builder stage
COPY --from=frontend-builder /app/public /var/www/html/public

# Install PHP dependencies without dev packages
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Copy configurations
COPY docker/nginx.conf /etc/nginx/sites-available/default
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/cron-runner.sh /usr/local/bin/cron-runner.sh

# Set executable permissions
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/cron-runner.sh

# Ensure storage directories exist with correct permissions
RUN mkdir -p var/cache var/log var/private/uploads var/private/embeddings public/uploads \
    && chown -R www-data:www-data /var/www/html/var /var/www/html/public/uploads

# Expose HTTP port
EXPOSE 80

# Configure health check for Coolify
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
