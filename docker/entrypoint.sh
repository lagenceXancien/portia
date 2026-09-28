#!/bin/sh
set -e

# Ensure required directories exist
mkdir -p /var/www/html/var/cache \
         /var/www/html/var/log \
         /var/www/html/var/private/uploads \
         /var/www/html/var/private/embeddings \
         /var/www/html/public/uploads

# The application cache (route map, compiled templates, options) lives in a
# persistent volume: clear it at every start so a new release is never served
# with the previous release's cached route table.
find /var/www/html/var/cache -mindepth 1 -delete

# Ensure proper permissions for web server user
chown -R www-data:www-data /var/www/html/var /var/www/html/public/uploads

# Refuse to start with empty keyrings: the application would boot but fail
# at the first audited action (for example the login) with an HTTP 500.
keyring_missing() {
    # $1 = JSON keyring value, $2 = current version value
    case "$2" in
        ''|0) return 0 ;;
    esac
    case "$1" in
        ''|'{}') return 0 ;;
    esac
    return 1
}

if keyring_missing "$AUDIT_LOG_HMAC_KEYS" "$AUDIT_LOG_HMAC_CURRENT_VERSION" \
    || keyring_missing "$BYOK_KEK_KEYRING" "$BYOK_KEK_CURRENT_VERSION"; then
    echo "ERROR: AUDIT_LOG_HMAC_KEYS and BYOK_KEK_KEYRING must be configured (with their *_CURRENT_VERSION >= 1)." >&2
    echo "Generate them once with: php scripts/generate-env-secrets.php >> .env" >&2
    echo "(or: docker run --rm -v \"\${PWD}:/app\" php:8.2-cli php /app/scripts/generate-env-secrets.php >> .env)" >&2
    exit 1
fi

# Execute migrations if RUN_MIGRATIONS=true
if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Running database migrations..."
    php /var/www/html/bin/console migrations:migrate --no-interaction
    echo "Ensuring default admin account exists..."
    php /var/www/html/scripts/create_admin.php
fi

# Execute main command (Supervisor)
exec "$@"
