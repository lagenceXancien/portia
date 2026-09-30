#!/usr/bin/env bash
# Backup of the database and of the user files (US-080, US-081).
#
#   BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/backup.sh
#
# A backup set is a directory named after its UTC date, for example
# 20260929T181500Z, that holds:
#   database.sql.gz.gpg    consistent dump of the database
#   files.tar.gz.gpg       public uploads and private files of the local
#                          disk. With the object storage, the versioning of
#                          the bucket protects the files and is checked
#                          here; files not migrated yet are still archived
#   integrity.tar.gz.gpg   row count and checksum of every table, SHA-256 of
#                          every file: what a restoration is compared with
#   configuration.tar.gz.gpg  the .env file, only on request
#   manifest.json          what the set contains; no personal data
#   SHA256SUMS             checksum of every artifact
# Everything but the manifest and the checksums is compressed and encrypted.

# Commands given to "sh -c" inside a container are written in single quotes
# on purpose: their variables belong to the container.
# shellcheck disable=SC2016

# shellcheck source=lib.sh
. "$(dirname "$(readlink -f "$0")")/lib.sh"

load_configuration
require_tools docker gzip gpg sha256sum tar find stat
assert_encryption

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
SET="$BACKUP_DIR/$STAMP"
WORK="$SET.partial"
STARTED="$(date +%s)"

INTEGRITY=""
DUMP=""
SCRATCH=""

cleanup() {
    local status=$?
    gpg_cleanup
    [ -z "$INTEGRITY" ] || rm -rf "$INTEGRITY"
    if [ "$status" -ne 0 ]; then
        rm -rf "$WORK"
        # Nothing of a failed backup stays in the database container.
        [ -z "$DUMP" ] || compose exec -T -e DUMP="$DUMP" db sh -c 'rm -f "$DUMP"' < /dev/null || true
        [ -z "$SCRATCH" ] || database_admin "" "DROP DATABASE IF EXISTS \`$SCRATCH\`" || true
        [ -n "${BACKUP_ALERTED:-}" ] \
            || alert "Avatawork backup: the backup started at $STAMP failed (exit code $status)"
    fi
}
trap cleanup EXIT

mkdir -p "$WORK"

# Value of a variable inside a container; empty when it is not set.
container_value() {
    compose exec -T "$1" sh -c "printf '%s' \"\${$2:-}\"" < /dev/null 2>/dev/null || true
}

DATABASE="$(database_name)"
DUMP="/tmp/avatawork-backup-$STAMP.sql"
SCRATCH="backup_verify_$(printf '%s' "$STAMP" | tr '[:upper:]' '[:lower:]')"
INTEGRITY="$(mktemp -d)"

log "backup $STAMP: database"
# One consistent snapshot, taken without locking the tables (InnoDB). The
# dump is written inside the database container, where the data already is
# in clear, and leaves it compressed and encrypted.
compose exec -T -e DUMP="$DUMP" db sh -c \
    'umask 077; MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump --user=root \
        --single-transaction --quick --routines --triggers --events --hex-blob \
        --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 \
        --result-file="$DUMP" "$MYSQL_DATABASE"' < /dev/null
compose exec -T -e DUMP="$DUMP" db sh -c 'tail -n 1 "$DUMP" | grep -q "^-- Dump completed"' < /dev/null \
    || fail "the dump of the database is incomplete"
compose exec -T -e DUMP="$DUMP" db sh -c 'cat "$DUMP"' < /dev/null \
    | gzip -6 | encrypt > "$WORK/database.sql.gz.gpg"

if [ "${BACKUP_VERIFY_DUMP:-true}" = "true" ]; then
    log "backup $STAMP: the dump is loaded into a scratch database and measured"
    # Proof that this dump can be restored, and exact values to compare a
    # restoration with: they describe the dump, not the live database.
    database_admin "" "DROP DATABASE IF EXISTS \`$SCRATCH\`; CREATE DATABASE \`$SCRATCH\`"
    compose exec -T -e DUMP="$DUMP" -e SCRATCH="$SCRATCH" db sh -c \
        'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --user=root --default-character-set=utf8mb4 "$SCRATCH" < "$DUMP"' \
        < /dev/null || fail "the dump cannot be loaded: this backup is not restorable"
    table_integrity "$SCRATCH" > "$INTEGRITY/tables.tsv"
    printf 'dump\n' > "$INTEGRITY/source"
    database_admin "" "DROP DATABASE \`$SCRATCH\`"
else
    log "backup $STAMP: integrity data read from the live database"
    table_integrity "$DATABASE" > "$INTEGRITY/tables.tsv"
    printf 'live\n' > "$INTEGRITY/source"
fi
compose exec -T -e DUMP="$DUMP" db sh -c 'rm -f "$DUMP"' < /dev/null

STORAGE_DRIVER_VALUE="$(container_value app STORAGE_DRIVER)"
STORAGE_DRIVER_VALUE="${STORAGE_DRIVER_VALUE:-local}"
FILE_COUNT=0
FILE_BYTES=0
# What protects the user files: archive (this set), bucket-versioning,
# external (declared by the operator) or none.
FILES_PROTECTION="archive"

# Files of the local disk: all of them with the local storage, those not
# migrated yet with the object storage.
compose exec -T app sh -c '
    cd /var/www/html && find public/uploads var/private -type f \
        ! -name .htaccess ! -name .gitignore ! -name .gitkeep \
        ! -name "luma-input-sweeper-heartbeat.json" -print0 \
    | sort -z | xargs -0 -r sha256sum' < /dev/null > "$INTEGRITY/files.sha256"
FILE_COUNT="$(wc -l < "$INTEGRITY/files.sha256" | tr -d ' ')"

if [ "$STORAGE_DRIVER_VALUE" = "local" ] || [ "$FILE_COUNT" -gt 0 ]; then
    log "backup $STAMP: files ($FILE_COUNT)"
    FILE_BYTES="$(awk '{ total += $1 } END { print total + 0 }' < <(
        compose exec -T app sh -c 'cd /var/www/html && du -sb public/uploads var/private' < /dev/null 2>/dev/null
    ))"
    # tar answers 1 when a file changed while it was read: the archive is
    # complete, the file is the version read at that moment.
    status=0
    compose exec -T app tar -C /var/www/html \
        --exclude='luma-input-sweeper-heartbeat.json' \
        -cf - public/uploads var/private < /dev/null \
        | gzip -6 | encrypt > "$WORK/files.tar.gz.gpg" || status=$?
    [ "$status" -le 1 ] || fail "the archive of the files could not be written"
fi

if [ "$STORAGE_DRIVER_VALUE" != "local" ]; then
    # The files live in the bucket of the application. They are not copied
    # here: the versioning of the bucket keeps every version of every file,
    # and this script reads whether it is enabled.
    VERSIONING="$(compose exec -T -u www-data app php bin/console app:storage:check < /dev/null 2>/dev/null \
        | awk '$2 == "versioning" { print $3 }' | tr -d '\r' || true)"
    VERSIONING="${VERSIONING:-unknown}"
    log "backup $STAMP: files are in the object storage, versioning of the bucket: $VERSIONING"
    if [ "$VERSIONING" = "Enabled" ]; then
        FILES_PROTECTION="bucket-versioning"
    elif [ "${BACKUP_REQUIRE_BUCKET_VERSIONING:-true}" = "true" ]; then
        FILES_PROTECTION="none"
    else
        FILES_PROTECTION="external"
    fi
fi

tar -C "$INTEGRITY" -cf - tables.tsv files.sha256 source | gzip -6 | encrypt > "$WORK/integrity.tar.gz.gpg"

if [ "${BACKUP_INCLUDE_CONFIGURATION:-false}" = "true" ]; then
    log "backup $STAMP: configuration (.env)"
    tar -C "$BACKUP_PROJECT_DIR" -cf - .env | gzip -6 | encrypt > "$WORK/configuration.tar.gz.gpg"
fi

TABLE_COUNT="$(wc -l < "$INTEGRITY/tables.tsv" | tr -d ' ')"
ROW_COUNT="$(awk -F'\t' '{ total += $2 } END { print total + 0 }' "$INTEGRITY/tables.tsv")"
MYSQL_VERSION="$(database_admin "" 'SELECT VERSION()' | tr -d '\r')"
BUILD_SHA_VALUE="$(container_value app BUILD_SHA)"
APPLICATION_VERSION="$(compose exec -T app cat /var/www/html/VERSION < /dev/null 2>/dev/null | tr -d '\r\n' || true)"

(cd "$WORK" && sha256sum -- *.gpg > SHA256SUMS)

{
    printf '{\n'
    printf '  "format": 1,\n'
    printf '  "created_at": "%s",\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf '  "application_version": "%s",\n' "${APPLICATION_VERSION:-unknown}"
    printf '  "build_sha": "%s",\n' "${BUILD_SHA_VALUE:-unknown}"
    printf '  "mysql_version": "%s",\n' "$MYSQL_VERSION"
    printf '  "storage_driver": "%s",\n' "$STORAGE_DRIVER_VALUE"
    printf '  "files_protection": "%s",\n' "$FILES_PROTECTION"
    printf '  "encryption": "%s",\n' "$(encryption_mode)"
    printf '  "integrity_source": "%s",\n' "$(cat "$INTEGRITY/source")"
    printf '  "tables": %s,\n' "$TABLE_COUNT"
    printf '  "rows": %s,\n' "$ROW_COUNT"
    printf '  "files": %s,\n' "$FILE_COUNT"
    printf '  "file_bytes": %s,\n' "${FILE_BYTES:-0}"
    printf '  "duration_seconds": %s,\n' "$(( $(date +%s) - STARTED ))"
    printf '  "artifacts": {\n'
    first=1
    for artifact in "$WORK"/*.gpg; do
        [ "$first" -eq 1 ] || printf ',\n'
        first=0
        printf '    "%s": %s' "$(basename "$artifact")" "$(stat -c '%s' "$artifact")"
    done
    printf '\n  }\n}\n'
} > "$WORK/manifest.json"

mv "$WORK" "$SET"
log "backup $STAMP: written in $SET ($(du -sh "$SET" | cut -f1))"

if [ -n "${BACKUP_S3_BUCKET:-}" ]; then
    log "backup $STAMP: off-site copy"
    for artifact in "$SET"/*; do
        # The file is read here and written in the bucket, not on this disk.
        # shellcheck disable=SC2094
        vault store "$STAMP/$(basename "$artifact")" < "$artifact" \
            || fail "the off-site copy of $(basename "$artifact") failed; the local set $STAMP is kept"
    done
fi

if [ -n "${BACKUP_RETENTION_DAYS:-}" ]; then
    limit="$(( $(date +%s) - BACKUP_RETENTION_DAYS * 86400 ))"
    for stamp in $(backup_sets); do
        if [ "$stamp" != "$STAMP" ] && [ "$(stamp_epoch "$stamp")" -lt "$limit" ]; then
            rm -rf "${BACKUP_DIR:?}/$stamp"
            log "backup $STAMP: set $stamp deleted, older than $BACKUP_RETENTION_DAYS days"
        fi
    done
else
    log "backup $STAMP: BACKUP_RETENTION_DAYS is not set, no old set is deleted"
fi

printf '%s\n' "$STAMP"

# The database is saved; the operator still has to know that the files are not.
[ "$FILES_PROTECTION" != "none" ] \
    || fail "the database is saved in $STAMP, but the user files are in a bucket without versioning: nothing protects them"

log "backup $STAMP: done in $(( $(date +%s) - STARTED )) s"
