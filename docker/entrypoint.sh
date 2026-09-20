#!/bin/sh
set -e

# Ensure required directories exist
mkdir -p /var/www/html/var/cache \
         /var/www/html/var/log \
         /var/www/html/var/private/uploads \
         /var/www/html/var/private/embeddings \
         /var/www/html/public/uploads

# Execute migrations if RUN_MIGRATIONS=true
if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Running database migrations..."
    php /var/www/html/bin/console migrations:migrate --no-interaction || true
    echo "Ensuring default admin account exists..."
    php /var/www/html/scripts/create_admin.php || true
fi

# Ensure proper permissions for web server user (www-data)
chown -R www-data:www-data /var/www/html/var /var/www/html/public/uploads
chmod -R 775 /var/www/html/var /var/www/html/public/uploads

# Execute main command (Supervisor)
exec "$@"
