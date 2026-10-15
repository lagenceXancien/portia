#!/usr/bin/env bash
#
# Deploiement isole de preview.avatawork.com sur Hostinger.
# Ce script tourne sur le serveur et n'ecrit jamais dans le domaine de production.
#
# Pour viser un autre serveur (variables GitHub DEPLOY_* et PREVIEW_*, 27/09) :
#   AVATAWORK_PROD_ROOT, AVATAWORK_PREVIEW_ROOT, AVATAWORK_PREVIEW_RELEASES,
#   AVATAWORK_PREVIEW_BACKUPS, AVATAWORK_PREVIEW_SITE
# Vides, elles gardent l'hebergement Hostinger actuel.
#
set -Eeuo pipefail
umask 077

PROD_ROOT="${AVATAWORK_PROD_ROOT:-/home/u667597667/domains/avatawork.com}"
PROD_LIVE="$PROD_ROOT/public_html"
ROOT="${AVATAWORK_PREVIEW_ROOT:-/home/u667597667/domains/preview.avatawork.com}"
LIVE="$ROOT/public_html"
RELEASES="${AVATAWORK_PREVIEW_RELEASES:-/home/u667597667/avatawork-preview-releases}"
BACKUPS="${AVATAWORK_PREVIEW_BACKUPS:-/home/u667597667/avatawork-preview-backups}"
SITE="${AVATAWORK_PREVIEW_SITE:-https://preview.avatawork.com}"

DEPLOY_SHA="${1:-}"
DEPLOY_REF="${2:-}"
REFRESH_FROM_PROD="${3:-}"
PREVIEW_SECRET_FILE="${4:-}"

RELEASE="$RELEASES/$DEPLOY_SHA"
PACKAGE="$RELEASE/package"
OPCACHE_HELPER="opcache-refresh-$DEPLOY_SHA-$$.php"
CRITICAL_STARTED=0
BACKUP=''
FIRST_DEPLOY=0

cleanup_secret() {
    if [[ -n "${PREVIEW_SECRET_FILE:-}" ]]; then
        rm -f -- "$PREVIEW_SECRET_FILE" 2>/dev/null || true
    fi
    unset PREVIEW_DB_NAME_B64 PREVIEW_DB_USER_B64 PREVIEW_DB_PASSWORD_B64
    unset PREVIEW_DB_NAME PREVIEW_DB_USER PREVIEW_DB_PASSWORD
}
trap cleanup_secret EXIT

fail_into_maintenance() {
    rm -f "$LIVE/$OPCACHE_HELPER" 2>/dev/null || true
    if [[ "$CRITICAL_STARTED" == '1' && -f "$PACKAGE/scripts/maintenance.php" ]]; then
        install -d -m 0755 "$LIVE" || true
        install -m 0644 "$PACKAGE/scripts/maintenance.php" "$LIVE/.index.php.failed.$$" || true
        mv -f "$LIVE/.index.php.failed.$$" "$LIVE/index.php" || true
        printf 'PREVERSION_LAISSEE_EN_MAINTENANCE\n' >&2
        [[ -z "$BACKUP" ]] || printf 'BACKUP=%s\n' "$BACKUP" >&2
    fi
}

die() {
    printf 'ERREUR: %s\n' "$1" >&2
    fail_into_maintenance
    exit 1
}

# Registre des modeles : var/registry/ depuis le 27/09 ; config/registry/ reste
# lu tant que l'application ne l'a pas deplace a sa premiere sauvegarde.
registry_file() {
    if [[ -f "$1/var/registry/registry.json" || ! -f "$1/config/registry/registry.json" ]]; then
        printf '%s' "$1/var/registry/registry.json"
    else
        printf '%s' "$1/config/registry/registry.json"
    fi
}

on_error() {
    local code=$?
    fail_into_maintenance
    exit "$code"
}

validate_arguments() {
    [[ "$DEPLOY_SHA" =~ ^[0-9a-f]{40}$ ]] || die "Commit de deploiement invalide."
    [[ "$DEPLOY_REF" =~ ^[A-Za-z0-9._/-]+$ ]] || die "Nom de branche invalide."
    [[ "$REFRESH_FROM_PROD" == 'true' || "$REFRESH_FROM_PROD" == 'false' ]] \
        || die "Option de copie des donnees invalide."
    [[ "$ROOT" == /* && "$PROD_ROOT" == /* && "$ROOT" != *..* && "$PROD_ROOT" != *..* ]] \
        || die "Racine de preversion inattendue."
    [[ "$ROOT" != "$PROD_ROOT" && "$ROOT/" != "$PROD_ROOT/"* && "$PROD_ROOT/" != "$ROOT/"* \
        && "$LIVE" != "$PROD_LIVE" ]] \
        || die "La preversion ne doit jamais viser la production."
    [[ "$PREVIEW_SECRET_FILE" =~ ^"${HOME%/}"/\.avatawork-preview-[0-9]+-[0-9]+\.env$ ]] \
        || die "Chemin du fichier secret invalide."
    [[ -f "$PREVIEW_SECRET_FILE" ]] || die "Fichier secret de preversion absent."
}

load_preview_secrets() {
    # Le fichier ne contient que trois valeurs encodees en base64 et est detruit
    # des sa lecture. Les valeurs ne sont jamais affichees dans les journaux.
    set +u
    # shellcheck disable=SC1090
    . "$PREVIEW_SECRET_FILE"
    set -u
    rm -f -- "$PREVIEW_SECRET_FILE"

    : "${PREVIEW_DB_NAME_B64:?Nom de base de preversion absent}"
    : "${PREVIEW_DB_USER_B64:?Utilisateur de base de preversion absent}"
    : "${PREVIEW_DB_PASSWORD_B64:?Mot de passe de base de preversion absent}"
    PREVIEW_DB_NAME="$(printf '%s' "$PREVIEW_DB_NAME_B64" | base64 --decode)"
    PREVIEW_DB_USER="$(printf '%s' "$PREVIEW_DB_USER_B64" | base64 --decode)"
    PREVIEW_DB_PASSWORD="$(printf '%s' "$PREVIEW_DB_PASSWORD_B64" | base64 --decode)"

    [[ "$PREVIEW_DB_NAME" =~ ^u[0-9]+_[A-Za-z0-9_]+$ ]] \
        || die "Nom de base de preversion invalide."
    [[ "$PREVIEW_DB_USER" =~ ^u[0-9]+_[A-Za-z0-9_]+$ ]] \
        || die "Utilisateur de base de preversion invalide."
    [[ -n "$PREVIEW_DB_PASSWORD" && "$PREVIEW_DB_PASSWORD" != *$'\n'* ]] \
        || die "Mot de passe de preversion invalide."
    [[ "$PREVIEW_DB_PASSWORD" != *"'"* ]] \
        || die "Le mot de passe de preversion ne peut pas contenir d'apostrophe."

    unset PREVIEW_DB_NAME_B64 PREVIEW_DB_USER_B64 PREVIEW_DB_PASSWORD_B64
}

load_production_environment() {
    [[ -f "$PROD_ROOT/.env" ]] || die "Configuration de production absente."
    DOCUMENT_ROOT="$PROD_LIVE"
    set +u
    set -a
    # shellcheck disable=SC1091
    . "$PROD_ROOT/.env"
    set +a
    set -u

    PROD_DB_USER="${DB_USER:-}"
    PROD_DB_PASSWORD="${DB_PASSWORD:-}"
    # Le CLI MySQL de cet hebergement resout "localhost" vers ::1, alors que
    # les utilisateurs MySQL Hostinger sont autorises sur l'interface IPv4.
    # Le deploiement de production utilise la meme adresse explicite.
    PROD_DB_HOST='127.0.0.1'
    PROD_DB_PORT="${DB_PORT:-3306}"
    PROD_DB_NAME="${DB_NAME:-}"
    PROD_BUILD_SHA="${BUILD_SHA:-inconnu}"
    unset DB_USER DB_PASSWORD DB_HOST DB_PORT DB_NAME BUILD_SHA

    [[ -n "$PROD_DB_USER" && -n "$PROD_DB_PASSWORD" && -n "$PROD_DB_NAME" ]] \
        || die "Configuration MySQL de production incomplete."
    [[ "$PREVIEW_DB_NAME" != "$PROD_DB_NAME" ]] \
        || die "La base de preversion ne peut pas etre la base de production."
    [[ "$PREVIEW_DB_USER" != "$PROD_DB_USER" ]] \
        || die "L'utilisateur MySQL de preversion doit etre distinct de la production."
}

mysql_preview() {
    MYSQL_PWD="$PREVIEW_DB_PASSWORD" mysql \
        -h 127.0.0.1 -P 3306 -u "$PREVIEW_DB_USER" "$PREVIEW_DB_NAME" "$@"
}

mysql_production_dump() {
    MYSQL_PWD="$PROD_DB_PASSWORD" mysqldump \
        -h "$PROD_DB_HOST" -P "$PROD_DB_PORT" -u "$PROD_DB_USER" \
        --single-transaction --quick --skip-lock-tables --default-character-set=utf8mb4 \
        "$PROD_DB_NAME"
}

use_importing_user_as_definer() {
    # Les triggers de production sont exportes avec leur proprietaire. Sur
    # l'hebergement mutualise, l'utilisateur de preversion n'a volontairement
    # pas le privilege SET USER. CURRENT_USER conserve les triggers tout en
    # les rattachant au compte isole qui effectue l'import.
    LC_ALL=C sed -E 's/DEFINER=`[^`]+`@`[^`]+`/DEFINER=CURRENT_USER/g'
}

preview_table_count() {
    mysql_preview --batch --skip-column-names \
        -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE();"
}

run_console() {
    (
        cd "$ROOT"
        env -i PATH="$PATH" HOME="$HOME" php bin/console "$@"
    )
}

configure_preview_site() {
    (
        cd "$ROOT"
        env -i PATH="$PATH" HOME="$HOME" php scripts/configure-preview-site.php \
            "$PREVIEW_DB_NAME"
    )
}

health() {
    local endpoint="$1" attempt response
    for ((attempt = 1; attempt <= 24; attempt++)); do
        if response="$(curl -fsS --max-time 20 "$SITE/health/$endpoint?deploy=$DEPLOY_SHA&essai=$attempt")"; then
            printf '%s' "$response"
            return 0
        fi
        printf '[ATTENTE] /health/%s essai %s\n' "$endpoint" "$attempt" >&2
        sleep 5
    done
    return 1
}

preflight() {
    [[ -d "$PACKAGE" ]] || die "La release $DEPLOY_SHA n'a pas ete transferee."
    [[ -f "$PACKAGE/public/index.php" ]] || die "Point d'entree public absent."
    [[ -f "$PACKAGE/vendor/autoload.php" ]] || die "Dependances PHP absentes."
    [[ -f "$PACKAGE/public/.vite/manifest.json" ]] || die "Assets front absents."
    [[ ! -e "$PACKAGE/.env" ]] || die "La release contient un fichier .env."

    command -v rsync >/dev/null || die "rsync indisponible."
    command -v mysql >/dev/null || die "Client mysql indisponible."
    command -v mysqldump >/dev/null || die "mysqldump indisponible."
    command -v gzip >/dev/null || die "gzip indisponible."
    command -v base64 >/dev/null || die "base64 indisponible."
    command -v sed >/dev/null || die "sed indisponible."

    [[ -d "$PROD_LIVE/uploads" ]] || die "Uploads publics de production absents."
    [[ -d "$PROD_ROOT/public/uploads" ]] || die "Uploads applicatifs de production absents."
    [[ -d "$PROD_ROOT/var/private" ]] || die "Fichiers prives de production absents."
    [[ -f "$(registry_file "$PROD_ROOT")" ]] || die "Registre des modeles absent."

    find "$PACKAGE" -type d -exec chmod 0755 {} +
    find "$PACKAGE" -type f -exec chmod 0644 {} +
    [[ ! -f "$PACKAGE/bin/console" ]] || chmod 0755 "$PACKAGE/bin/console"
    # Le detail etait jete vers /dev/null : l'echec ne disait pas quelle
    # exigence manquait, donc rien n'etait reparable depuis le journal.
    local platform
    if ! platform="$(cd "$PACKAGE" && composer check-platform-reqs --no-dev 2>&1)"; then
        printf '%s\n' "$platform" | grep -Ev '\ssuccess\s*$' >&2
        printf '[PHP] %s\n' "$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo inconnu)" >&2
        die "La release ne tourne pas sur le PHP du serveur."
    fi

    local preview_identity prod_identity free_space
    preview_identity="$(mysql_preview --batch --skip-column-names -e 'SELECT DATABASE();')" \
        || die "Connexion a la base de preversion impossible."
    [[ "$preview_identity" == "$PREVIEW_DB_NAME" ]] \
        || die "La connexion MySQL ne cible pas la base attendue."
    prod_identity="$(MYSQL_PWD="$PROD_DB_PASSWORD" mysql \
        -h "$PROD_DB_HOST" -P "$PROD_DB_PORT" -u "$PROD_DB_USER" "$PROD_DB_NAME" \
        --batch --skip-column-names -e 'SELECT DATABASE();')" \
        || die "Lecture de la base de production impossible."
    [[ "$prod_identity" == "$PROD_DB_NAME" ]] || die "Base source de production inattendue."

    free_space="$(df -Pk "$ROOT" | awk 'NR == 2 {print $4}')"
    [[ "$free_space" =~ ^[0-9]+$ && "$free_space" -ge 4194304 ]] \
        || die "Moins de 4 Gio libres sur le disque."

    if [[ ! -f "$ROOT/.preview-initialized" ]]; then
        FIRST_DEPLOY=1
        REFRESH_FROM_PROD=true
        printf '[PREMIER_DEPLOIEMENT] La copie des donnees de production est obligatoire.\n'
    fi
    printf '[PREFLIGHT_OK] branche=%s commit=%s rafraichissement=%s\n' \
        "$DEPLOY_REF" "$DEPLOY_SHA" "$REFRESH_FROM_PROD"
}

backup_preview() {
    BACKUP="$BACKUPS/$(date -u +%Y%m%dT%H%M%SZ)-$DEPLOY_SHA"
    install -d -m 0700 "$BACKUP"

    [[ ! -f "$ROOT/.env" ]] || cp -p "$ROOT/.env" "$BACKUP/env.before"
    [[ ! -f "$LIVE/index.php" ]] || cp -p "$LIVE/index.php" "$BACKUP/live-index.php.before"
    [[ ! -f "$(registry_file "$ROOT")" ]] \
        || cp -p "$(registry_file "$ROOT")" "$BACKUP/model-registry.before"

    if [[ "$(preview_table_count)" -gt 0 ]]; then
        MYSQL_PWD="$PREVIEW_DB_PASSWORD" mysqldump \
            -h 127.0.0.1 -P 3306 -u "$PREVIEW_DB_USER" \
            --single-transaction --quick --skip-lock-tables --default-character-set=utf8mb4 \
            "$PREVIEW_DB_NAME" | gzip -9 > "$BACKUP/preview-before.sql.gz"
        gzip -t "$BACKUP/preview-before.sql.gz"
    else
        printf 'La base de preversion etait vide.\n' > "$BACKUP/preview-before.empty"
    fi

    printf 'branche=%s\ncommit=%s\nproduction_source=%s\nrafraichissement=%s\n' \
        "$DEPLOY_REF" "$DEPLOY_SHA" "$PROD_BUILD_SHA" "$REFRESH_FROM_PROD" \
        > "$BACKUP/deploiement.txt"
    chmod 600 "$BACKUP"/*
    printf '[BACKUP_OK] %s\n' "$BACKUP"
}

write_preview_environment() {
    local tmp="$ROOT/.env.preview.$$"
    # La preversion garde sa propre configuration (27/09). Son .env n'est
    # reconstruit depuis la production qu'avec une copie des donnees : la base
    # copiee doit alors retrouver les cles de chiffrement de la production.
    # Sinon seuls la base et le commit sont remis a jour.
    if [[ -f "$ROOT/.env" && "$REFRESH_FROM_PROD" != 'true' ]]; then
        awk -F= '$1 !~ /^(DB_USER|DB_PASSWORD|DB_HOST|DB_PORT|DB_NAME|BUILD_SHA|PUBLIC_URL)$/ { print }' \
            "$ROOT/.env" > "$tmp"
    else
        awk -F= '$1 !~ /^(DB_USER|DB_PASSWORD|DB_HOST|DB_PORT|DB_NAME|BUILD_SHA|PUBLIC_URL|WATCH_ORCHESTRATOR|SHAREPOINT_IMPORT_ORCHESTRATOR|SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS|SHAREPOINT_IMPORT_BATCH_SIZE|SHAREPOINT_IMPORT_BATCH_SECONDS|SHAREPOINT_SYNC_BATCH_ITEMS)$/ && $1 !~ /^(MICROSOFT_|PINECONE_|INTERNAL_KNOWLEDGE_MODELS$)/ { print }' \
            "$PROD_ROOT/.env" > "$tmp"
        # These integrations have credentials and private paths belonging to this
        # installation. Keep preview's values across releases, never copy prod's.
        if [[ -f "$ROOT/.env" ]]; then
            awk -F= '$1 ~ /^(MICROSOFT_|PINECONE_|INTERNAL_KNOWLEDGE_MODELS$)/ { print }' "$ROOT/.env" >> "$tmp"
        fi
        {
            printf "WATCH_ORCHESTRATOR='queued'\n"
            printf "SHAREPOINT_IMPORT_ORCHESTRATOR='standard'\n"
            printf "SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS=''\n"
            printf "SHAREPOINT_IMPORT_BATCH_SIZE='2'\n"
            printf "SHAREPOINT_IMPORT_BATCH_SECONDS='30'\n"
            printf "SHAREPOINT_SYNC_BATCH_ITEMS='20'\n"
        } >> "$tmp"
    fi
    {
        printf "DB_USER='%s'\n" "$PREVIEW_DB_USER"
        printf "DB_PASSWORD='%s'\n" "$PREVIEW_DB_PASSWORD"
        printf "DB_HOST='localhost'\n"
        printf "DB_PORT='3306'\n"
        printf "DB_NAME='%s'\n" "$PREVIEW_DB_NAME"
        printf "BUILD_SHA='%s'\n" "$DEPLOY_SHA"
    } >> "$tmp"
    chmod 600 "$tmp"
    mv -f "$tmp" "$ROOT/.env"
}

clear_preview_database() {
    local name views_file="$BACKUP/preview-views.txt" tables_file="$BACKUP/preview-tables.txt"
    # Le shell mutualise Hostinger n'expose pas /dev/fd : eviter mapfile avec
    # une substitution de processus et passer par des fichiers prives.
    mysql_preview --batch --skip-column-names \
        -e "SELECT table_name FROM information_schema.views WHERE table_schema = DATABASE();" \
        > "$views_file"
    mysql_preview --batch --skip-column-names \
        -e "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE';" \
        > "$tables_file"
    chmod 600 "$views_file" "$tables_file"
    {
        printf 'SET FOREIGN_KEY_CHECKS=0;\n'
        while IFS= read -r name; do
            [[ -z "$name" ]] && continue
            [[ "$name" =~ ^[A-Za-z0-9_]+$ ]] || die "Nom de vue MySQL inattendu."
            printf 'DROP VIEW IF EXISTS `%s`;\n' "$name"
        done < "$views_file"
        while IFS= read -r name; do
            [[ -z "$name" ]] && continue
            [[ "$name" =~ ^[A-Za-z0-9_]+$ ]] || die "Nom de table MySQL inattendu."
            printf 'DROP TABLE IF EXISTS `%s`;\n' "$name"
        done < "$tables_file"
        printf 'SET FOREIGN_KEY_CHECKS=1;\n'
    } | mysql_preview
    [[ "$(preview_table_count)" -eq 0 ]] || die "La base de preversion n'a pas ete entierement videe."
}

refresh_from_production() {
    [[ "$REFRESH_FROM_PROD" == 'true' ]] || return 0
    printf '[COPIE_PRODUCTION] Debut de la copie isolee des donnees.\n'

    mysql_production_dump | use_importing_user_as_definer | gzip -9 \
        > "$BACKUP/production-source.sql.gz"
    gzip -t "$BACKUP/production-source.sql.gz"
    if gzip -dc "$BACKUP/production-source.sql.gz" \
        | awk '/DEFINER=`/ { found = 1 } END { exit found ? 0 : 1 }'; then
        die "Le dump contient encore un proprietaire MySQL de production."
    fi
    clear_preview_database
    gzip -dc "$BACKUP/production-source.sql.gz" | mysql_preview

    install -d -m 0755 "$ROOT/public/uploads" "$LIVE/uploads"
    install -d -m 0700 "$ROOT/var/registry"
    install -d -m 0700 "$ROOT/var/private"
    rsync -a --delete "$PROD_ROOT/public/uploads/" "$ROOT/public/uploads/"
    rsync -a --delete "$PROD_LIVE/uploads/" "$LIVE/uploads/"
    rsync -a --delete "$PROD_ROOT/var/private/" "$ROOT/var/private/"
    install -m 0600 "$(registry_file "$PROD_ROOT")" "$ROOT/var/registry/registry.json"
    rm -f "$ROOT/config/registry/registry.json"
    printf '[COPIE_PRODUCTION_OK]\n'
}

reset_cache() {
    local replaced="$ROOT/var/cache.remplace.$$"
    [[ ! -d "$ROOT/var/cache" ]] || mv "$ROOT/var/cache" "$replaced"
    install -d -m 0775 "$ROOT/var/cache"
    [[ ! -d "$replaced" ]] || rm -rf -- "$replaced"
}

refresh_opcache() {
    cat > "$LIVE/.$OPCACHE_HELPER.tmp.$$" <<'PHP'
<?php

declare(strict_types=1);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$index = __DIR__ . '/index.php';
$invalidated = function_exists('opcache_invalidate') ? opcache_invalidate($index, true) : null;
$reset = function_exists('opcache_reset') ? opcache_reset() : null;

@unlink(__FILE__);

echo json_encode(['invalidated' => $invalidated, 'reset' => $reset], JSON_THROW_ON_ERROR);
PHP
    chmod 0644 "$LIVE/.$OPCACHE_HELPER.tmp.$$"
    mv -f "$LIVE/.$OPCACHE_HELPER.tmp.$$" "$LIVE/$OPCACHE_HELPER"

    local response
    response="$(curl -fsS --max-time 20 "$SITE/$OPCACHE_HELPER?deploy=$DEPLOY_SHA")" \
        || die "Impossible de vider le cache de code de la preversion."
    rm -f "$LIVE/$OPCACHE_HELPER"
    [[ "$response" == *'"reset":true'* ]] \
        || die "Le cache de code n'a pas confirme son vidage."
    printf '[OPCACHE_VIDE]\n'
}

# /health/ready exige un balayage Luma de moins de deux heures. En production
# une tache planifiee s'en charge ; la preversion n'en a aucune, donc le
# battement restait perime et le deploiement echouait a sa derniere etape,
# laissant le site en maintenance -- quel que soit le code deploye.
# Ce balayage rend la preversion autonome, sans dependre d'un cron.
prime_luma_heartbeat() {
    run_console app:security:sweep-luma-inputs --execute
}

prune_directory() {
    local directory="$1" old
    [[ "$directory" == "$RELEASES" || "$directory" == "$BACKUPS" ]] \
        || die "Repertoire de purge refuse."
    old="$(find "$directory" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
        | sort -rn | tail -n +6 | cut -d' ' -f2-)"
    [[ -z "$old" ]] || printf '%s\n' "$old" | xargs -r rm -rf --
}

deploy_application() {
    install -d -m 0755 "$ROOT" "$LIVE" "$ROOT/public" "$ROOT/config/registry"
    install -d -m 0775 "$ROOT/var/cache" "$ROOT/var/log"
    install -d -m 0700 "$ROOT/var/private"
    install -d -m 0755 "$ROOT/public/uploads" "$LIVE/uploads"

    backup_preview

    install -m 0644 "$PACKAGE/scripts/maintenance.php" "$LIVE/.index.php.maintenance.$$"
    mv -f "$LIVE/.index.php.maintenance.$$" "$LIVE/index.php"
    CRITICAL_STARTED=1
    trap on_error ERR
    printf '[MAINTENANCE_ACTIVE]\n'

    write_preview_environment
    refresh_from_production

    rsync -a \
        --exclude='.env' \
        --exclude='public/' \
        --exclude='var/' \
        --exclude='config/registry/registry.json' \
        "$PACKAGE/" "$ROOT/"

    # Ce que le depot a retire, le serveur ne doit plus le servir : Doctrine
    # scanne tout src/ pour ses entites et le routeur pour ses routes, donc un
    # fichier oublie reste charge. Releve du 8 septembre 2026 : 52 fichiers en
    # trop sur la preversion, 97 en production, herites de branches jamais
    # fusionnees dans main.
    #
    # Le nettoyage ne vaut que pour les dossiers que le depot possede en
    # entier. La racine porte des fichiers qui ne viennent pas de lui —
    # journaux, quarantaines d'incident, sauvegardes de deploiement,
    # public_html — et n'est jamais touchee. Sont aussi laisses de cote :
    # public/ pour les televersements, var/ pour l'etat du serveur, extra/
    # pour les extensions installees que le depot ignore volontairement
    # (.gitignore : /extra/extensions/*/*, soit le theme et Paystack en
    # production), et le registre chiffre de l'installation.
    for chemin in "$PACKAGE"/*/; do
        dossier="$(basename "$chemin")"

        case "$dossier" in
            public|var|extra) continue ;;
            config)
                rsync -a --delete --exclude='registry/registry.json' \
                    "$chemin" "$ROOT/config/"
                ;;
            *) rsync -a --delete "$chemin" "$ROOT/$dossier/" ;;
        esac
    done
    rsync -a --delete "$PACKAGE/vendor/" "$ROOT/vendor/"
    rsync -a --delete --exclude='uploads/' "$PACKAGE/public/" "$ROOT/public/"
    rsync -a --delete --exclude='uploads/' --exclude='index.php' "$PACKAGE/public/" "$LIVE/"

    chmod 0755 "$ROOT" "$ROOT/public" "$LIVE"
    chmod 0600 "$ROOT/.env" "$(registry_file "$ROOT")"
    chmod 0700 "$ROOT/var/private"
    chmod 0775 "$ROOT/var/cache" "$ROOT/var/log"
    printf '[FICHIERS_SYNCHRONISES]\n'

    run_console migrations:migrate --no-interaction 2>&1 | tee "$BACKUP/migrations.log"
    # Les styles fournis par Avatawork (data/styles.yml) : idempotent, sans lui la bibliotheque arrive vide.
    run_console app:sync:style-catalog 2>&1 | tee "$BACKUP/style-catalog.log"
    configure_preview_site 2>&1 | tee "$BACKUP/preview-identity.log"
    reset_cache
    run_console app:cache:warm 2>&1 | tee "$BACKUP/cache-warm.log"
    prime_luma_heartbeat 2>&1 | tee "$BACKUP/luma-sweeper.log"
    chmod 600 "$BACKUP"/*.log
    printf '[BASE_ET_CACHE_OK]\n'

    install -m 0644 "$PACKAGE/public/index.php" "$LIVE/.index.php.release.$$"
    mv -f "$LIVE/.index.php.release.$$" "$LIVE/index.php"
    printf '[SITE_REACTIF]\n'

    refresh_opcache
    sleep 5

    local live ready version
    live="$(health live)" || die "La preversion ne repond pas apres deploiement."
    ready="$(health ready)" || die "La preversion n'est pas prete apres deploiement."
    version="$(health version)" || die "La version de preversion est illisible."
    [[ "$live" == *'"status":"alive"'* ]] || die "Reponse de vie invalide."
    [[ "$ready" == *'"status":"ready"'* ]] || die "Reponse de disponibilite invalide."
    [[ "$version" == *"\"sha\":\"$DEPLOY_SHA\""* ]] \
        || die "La preversion ne sert pas le commit attendu."

    printf '%s\n' "$version" > "$BACKUP/health-version.after.json"
    printf 'branche=%s\ncommit=%s\nproduction_source=%s\ndeploye_le=%s\n' \
        "$DEPLOY_REF" "$DEPLOY_SHA" "$PROD_BUILD_SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
        > "$ROOT/.preview-initialized"
    chmod 600 "$BACKUP/health-version.after.json" "$ROOT/.preview-initialized"

    CRITICAL_STARTED=0
    trap - ERR
    prune_directory "$RELEASES"
    prune_directory "$BACKUPS"
    printf '[DEPLOIEMENT_PREVERSION_OK] branche=%s commit=%s backup=%s\n' \
        "$DEPLOY_REF" "$DEPLOY_SHA" "$BACKUP"
}

main() {
    validate_arguments
    load_preview_secrets
    load_production_environment
    preflight
    deploy_application
}

main "$@"
