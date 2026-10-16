#!/usr/bin/env bash
# Backup of the database and of the user files (US-080, US-081).
#
#   BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/backup.sh
#
# A backup set is a directory named after its UTC date, for example
# 20260929T181500Z, that holds:
#   database.sql.gz.gpg    consistent dump of the database
#   files.tar.gz.gpg       public uploads and private files of the local
#                          disk. With the object storage, the files are
#                          mirrored into the off-site bucket (C2-07) and the
#                          set lists them in files.index; files not migrated
#                          yet are still archived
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
SCRATCH=""

cleanup() {
    local status=$?
    gpg_cleanup
    [ -z "$INTEGRITY" ] || rm -rf "$INTEGRITY"
    if [ "$status" -ne 0 ]; then
        rm -rf "$WORK"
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
SCRATCH="backup_verify_$(printf '%s' "$STAMP" | tr '[:upper:]' '[:lower:]')"
INTEGRITY="$(mktemp -d)"

log "backup $STAMP: database"
# One consistent snapshot, taken without locking the tables (InnoDB). The
# dump streams from the database container straight into gzip and GnuPG:
# no file in clear is written anywhere, not even in the container (C2-08).
# Side branches read the same stream through pipes (never files): the last
# line tells whether mysqldump finished, and the scratch database proves
# that the dump loads. They run as jobs the script waits for, so neither is
# read before it has finished.
mkfifo "$INTEGRITY/last.pipe"
tail -n 1 < "$INTEGRITY/last.pipe" > "$INTEGRITY/dump.last" &
LAST_JOB=$!

VERIFY="${BACKUP_VERIFY_DUMP:-true}"
if [ "$VERIFY" = "true" ]; then
    # Proof that this dump can be restored, and exact values to compare a
    # restoration with: they describe the dump, not the live database. It is
    # loaded before encryption, so it also works with a public key, whose
    # private half is never on this server.
    # A run killed before its cleanup leaves a full copy of the data behind:
    # every scratch database left by an earlier run goes first.
    database_admin "" "SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE 'backup\\_verify\\_%'" \
        | while read -r leftover; do
            [[ "$leftover" =~ ^backup_verify_[0-9]{8}t[0-9]{6}z$ ]] || continue
            log "backup $STAMP: removing the scratch database $leftover left by an interrupted run"
            database_admin "" "DROP DATABASE \`$leftover\`"
        done
    database_admin "" "DROP DATABASE IF EXISTS \`$SCRATCH\`; CREATE DATABASE \`$SCRATCH\`"
    mkfifo "$INTEGRITY/verify.pipe"
    gzip --decompress --stdout < "$INTEGRITY/verify.pipe" \
        | compose exec -T -e SCRATCH="$SCRATCH" db sh -c \
            'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --user=root --default-character-set=utf8mb4 "$SCRATCH"' &
    VERIFY_JOB=$!
    log "backup $STAMP: the dump is loaded into a scratch database on its way to encryption"
fi

compose exec -T db sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump --user=root \
        --single-transaction --quick --routines --triggers --events --hex-blob \
        --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4 \
        "$MYSQL_DATABASE"' < /dev/null \
    | tee "$INTEGRITY/last.pipe" \
    | gzip -6 \
    | if [ "$VERIFY" = "true" ]; then tee "$INTEGRITY/verify.pipe"; else cat; fi \
    | encrypt > "$WORK/database.sql.gz.gpg"
wait "$LAST_JOB"
grep -q "^-- Dump completed" "$INTEGRITY/dump.last" \
    || fail "the dump of the database is incomplete"

if [ "$VERIFY" = "true" ]; then
    wait "$VERIFY_JOB" || fail "the dump cannot be loaded: this backup is not restorable"
    table_integrity "$SCRATCH" > "$INTEGRITY/tables.tsv"
    printf 'dump\n' > "$INTEGRITY/source"
    database_admin "" "DROP DATABASE \`$SCRATCH\`"
else
    log "backup $STAMP: integrity data read from the live database"
    table_integrity "$DATABASE" > "$INTEGRITY/tables.tsv"
    printf 'live\n' > "$INTEGRITY/source"
fi

# With a passphrase the artifact itself is read back: what was written
# decrypts. A public key cannot be checked here, by design.
if [ "$(encryption_mode)" = "passphrase" ]; then
    decrypt < "$WORK/database.sql.gz.gpg" | gzip --test         || fail "the encrypted dump cannot be read back: this backup is not restorable"
fi

STORAGE_DRIVER_VALUE="$(container_value app STORAGE_DRIVER)"
STORAGE_DRIVER_VALUE="${STORAGE_DRIVER_VALUE:-local}"
FILE_COUNT=0
FILE_BYTES=0
# What protects the user files: archive (this set), offsite-mirror (the
# bucket files copied into the off-site bucket, C2-07) or none.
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
    # The files live in the bucket of the application: they are copied into
    # the off-site bucket, another bucket with other credentials, whether or
    # not the application bucket is versioned (decision of 2026-10-04, C2-07).
    # Without an off-site bucket nothing protects them, and the backup says so.
    FILES_PROTECTION="none"
    if [ -n "${BACKUP_S3_BUCKET:-}" ]; then
        log "backup $STAMP: files are in the object storage, mirroring them off site"
        vault mirror-files "$STAMP" < /dev/null \
            || fail "the mirror of the user files into the off-site bucket failed"
        FILES_PROTECTION="offsite-mirror"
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

# Retention (C2-08): the local sets older than BACKUP_RETENTION_DAYS are
# deleted; the off-site sets too, when the credentials allow a deletion,
# otherwise the lifecycle rule of the bucket does it (BACKUP.md).
limit="$(( $(date +%s) - BACKUP_RETENTION_DAYS * 86400 ))"
for stamp in $(backup_sets); do
    if [ "$stamp" != "$STAMP" ] && [ "$(stamp_epoch "$stamp")" -lt "$limit" ]; then
        rm -rf "${BACKUP_DIR:?}/$stamp"
        log "backup $STAMP: set $stamp deleted, older than $BACKUP_RETENTION_DAYS days"
    fi
done
if [ -n "${BACKUP_S3_BUCKET:-}" ]; then
    vault prune "$BACKUP_RETENTION_DAYS" < /dev/null \
        || log "backup $STAMP: WARNING: the off-site sets could not be pruned; a lifecycle rule of the bucket must do it"
fi

printf '%s\n' "$STAMP"

# The database is saved; the operator still has to know that the files are not.
[ "$FILES_PROTECTION" != "none" ] \
    || fail "the database is saved in $STAMP, but the user files are in a bucket and no off-site bucket (BACKUP_S3_BUCKET) mirrors them"

log "backup $STAMP: done in $(( $(date +%s) - STARTED )) s"
