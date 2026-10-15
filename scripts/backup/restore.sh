#!/usr/bin/env bash
# Restoration of the database and of the user files (US-083).
#
#   BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/restore.sh --latest --yes
#   ... restore.sh --set 20260929T181500Z --yes
#   ... restore.sh --offsite 20260929T181500Z --yes      fetched from the bucket
#
# The stack must be running (docker compose up -d) with the secrets of the
# environment that was backed up: the keyrings of the .env file decrypt the
# data. The target must be empty; --replace-existing empties it first.
#
# Nothing is written before every artifact has been checked and decrypted.

# Commands given to "sh -c" inside a container are written in single quotes
# on purpose: their variables belong to the container.
# shellcheck disable=SC2016

# shellcheck source=lib.sh
. "$(dirname "$(readlink -f "$0")")/lib.sh"

usage() {
    sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

STAMP=""
OFFSITE=0
CONFIRMED=0
REPLACE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --latest) STAMP="latest" ;;
        --set) STAMP="${2:-}"; shift ;;
        --offsite) STAMP="${2:-}"; OFFSITE=1; shift ;;
        --yes) CONFIRMED=1 ;;
        --replace-existing) REPLACE=1 ;;
        *) usage ;;
    esac
    shift
done

load_configuration
require_tools docker gzip gpg sha256sum tar
assert_encryption

[ "$STAMP" != "latest" ] || STAMP="$(latest_set)"
[[ "$STAMP" =~ $BACKUP_STAMP_PATTERN ]] || { log "ERROR: no backup set selected"; usage; }
[ "$CONFIRMED" -eq 1 ] || { log "ERROR: a restoration replaces data: confirm with --yes"; exit 2; }

SET="$BACKUP_DIR/$STAMP"
STARTED="$(date +%s)"
PLAIN="$(mktemp -d)"

cleanup() {
    gpg_cleanup
    rm -rf "$PLAIN"
}
trap cleanup EXIT

# A restoration that stops half way, application stopped and database
# partly loaded, must reach someone at once (C2-08).
on_failure() {
    local status=$?
    alert "Avatawork restore: the restoration of $STAMP failed (exit code $status) at: $BASH_COMMAND"
    exit "$status"
}
trap on_failure ERR

if [ "$OFFSITE" -eq 1 ]; then
    log "restore $STAMP: fetching the set from the off-site bucket"
    mkdir -p "$SET"
    mapfile -t NAMES < <(vault list "$STAMP/" < /dev/null | cut -f1 | grep -E "^$STAMP/" | grep -v '/files.index$' || true)
    [ "${#NAMES[@]}" -gt 0 ] || { log "ERROR: the off-site bucket holds no set $STAMP"; exit 1; }
    for name in "${NAMES[@]}"; do
        vault fetch "$name" < /dev/null > "$SET/$(basename "$name")"
    done
fi

[ -d "$SET" ] || { log "ERROR: $SET does not exist"; exit 1; }

log "restore $STAMP: checking the artifacts"
verify_artifacts "$SET" || { log "ERROR: an artifact of $STAMP is missing or altered"; exit 1; }

log "restore $STAMP: decrypting"
for artifact in "$SET"/*.gpg; do
    name="$(basename "$artifact" .gpg)"
    decrypt < "$artifact" > "$PLAIN/$name" \
        || { log "ERROR: $name cannot be decrypted"; exit 1; }
    gzip --test "$PLAIN/$name" || { log "ERROR: $name is not a valid archive"; exit 1; }
done
mkdir -p "$PLAIN/integrity"
tar -C "$PLAIN/integrity" -xzf "$PLAIN/integrity.tar.gz"

DATABASE="$(database_name)"
EXISTING="$(database_admin "" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DATABASE'")"
if [ "$EXISTING" -gt 0 ] && [ "$REPLACE" -ne 1 ]; then
    log "ERROR: the database $DATABASE holds $EXISTING table(s): use --replace-existing to empty it first"
    exit 1
fi

log "restore $STAMP: stopping the application"
compose stop app >/dev/null

if [ "$EXISTING" -gt 0 ]; then
    log "restore $STAMP: emptying the database $DATABASE"
    database_admin "" "DROP DATABASE \`$DATABASE\`; CREATE DATABASE \`$DATABASE\`"
else
    # After a disaster the database itself may be gone (C2-09).
    database_admin "" "CREATE DATABASE IF NOT EXISTS \`$DATABASE\`"
fi

log "restore $STAMP: database"
gzip --decompress --stdout "$PLAIN/database.sql.gz" | compose exec -T db sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --user=root --default-character-set=utf8mb4 "$MYSQL_DATABASE"'

if [ -f "$PLAIN/files.tar.gz" ]; then
    log "restore $STAMP: files"
    # The volumes are written by a container of the application image: the
    # application itself stays stopped until the data is complete.
    compose run --rm --no-deps -T --entrypoint sh app -c '
        set -e
        cd /var/www/html
        if [ "$1" = "1" ]; then
            find public/uploads var/private -mindepth 1 ! -name .htaccess ! -name .gitignore ! -name .gitkeep -delete
        fi
        if [ -n "$(find public/uploads var/private -type f ! -name .htaccess ! -name .gitignore ! -name .gitkeep ! -name luma-input-sweeper-heartbeat.json | head -n 1)" ]; then
            echo "ERROR: the file storage is not empty: use --replace-existing to empty it first" >&2
            exit 3
        fi
        tar -xzf - --no-same-owner
        chown -R www-data:www-data public/uploads var/private
    ' sh "$REPLACE" < "$PLAIN/files.tar.gz"
else
    log "restore $STAMP: the set holds no file archive, the files are in the object storage"
fi

if [ -n "${BACKUP_S3_BUCKET:-}" ] && grep -q '"files_protection": "offsite-mirror"' "$SET/manifest.json"; then
    log "restore $STAMP: user files, from the off-site mirror into the application bucket"
    if [ "$REPLACE" -eq 1 ]; then
        vault restore-files "$STAMP" --replace-existing < /dev/null
    else
        vault restore-files "$STAMP" < /dev/null
    fi
fi

log "restore $STAMP: comparing with the integrity data of the backup"
FAILED=0

table_integrity "$DATABASE" > "$PLAIN/restored-tables.tsv"
SOURCE="$(cat "$PLAIN/integrity/source" 2>/dev/null || printf 'live')"

if ! diff -q "$PLAIN/integrity/tables.tsv" "$PLAIN/restored-tables.tsv" >/dev/null; then
    if [ "$SOURCE" = "dump" ]; then
        FAILED=1
        log "ERROR: tables differ from the backup (table, rows, checksum: backup then restored)"
    else
        # Values read from the live database a moment after the dump: a table
        # written in between differs without anything being lost.
        log "WARNING: tables differ from the values read at backup time (table, rows, checksum)"
    fi
    diff "$PLAIN/integrity/tables.tsv" "$PLAIN/restored-tables.tsv" >&2 || true
fi
TABLES="$(wc -l < "$PLAIN/restored-tables.tsv" | tr -d ' ')"
ROWS="$(awk -F'\t' '{ total += $2 } END { print total + 0 }' "$PLAIN/restored-tables.tsv")"

FILES=0
if [ -f "$PLAIN/files.tar.gz" ]; then
    FILES="$(wc -l < "$PLAIN/integrity/files.sha256" | tr -d ' ')"
    if [ "$FILES" -gt 0 ]; then
        compose run --rm --no-deps -T --entrypoint sh app -c \
            'cd /var/www/html && sha256sum --check --strict --quiet -' \
            < "$PLAIN/integrity/files.sha256" \
            || { FAILED=1; log "ERROR: files differ from the backup"; }
    fi
fi

log "restore $STAMP: starting the application"
compose up -d app >/dev/null

HEALTH="starting"
for _ in $(seq 1 60); do
    HEALTH="$(docker inspect "$(compose ps -q app)" --format '{{.State.Health.Status}}' 2>/dev/null || printf 'unknown')"
    [ "$HEALTH" != "healthy" ] || break
    sleep 3
done
[ "$HEALTH" = "healthy" ] || { FAILED=1; log "ERROR: the application is not healthy after the restoration ($HEALTH)"; }

DURATION="$(( $(date +%s) - STARTED ))"
log "restore $STAMP: $TABLES tables, $ROWS rows, $FILES files, application $HEALTH, $DURATION s"

if [ "$FAILED" -ne 0 ]; then
    alert "Avatawork restore: the restoration of $STAMP ended with differences, see the log"
    exit 1
fi

log "restore $STAMP: identical to the backup"
