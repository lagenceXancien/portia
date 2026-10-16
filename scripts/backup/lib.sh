#!/usr/bin/env bash
# Functions shared by the backup scripts (US-080 to US-083). Sourced, never
# executed.
#
# Commands given to "sh -c" inside a container are written in single quotes
# on purpose: their variables belong to the container.
# shellcheck disable=SC2016

set -euo pipefail
umask 077

BACKUP_STAMP_PATTERN='^[0-9]{8}T[0-9]{6}Z$'

log() {
    printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

# Reports a failure to the operator, then stops.
fail() {
    log "ERROR: $*"
    alert "Avatawork backup: $*"
    export BACKUP_ALERTED=1
    exit 1
}

# A configuration that cannot be used is reported like a failure: a scheduled
# run that never starts must not stay silent.
misconfigured() {
    log "ERROR: $*"
    alert "Avatawork backup: $*"
    export BACKUP_ALERTED=1
    exit 2
}

# Runs BACKUP_ALERT_COMMAND with the message. An alert that cannot be sent
# never hides the original failure.
alert() {
    if [ -z "${BACKUP_ALERT_COMMAND:-}" ]; then
        return 0
    fi

    printf '%s\n' "$1" | BACKUP_ALERT_MESSAGE="$1" sh -c "$BACKUP_ALERT_COMMAND" \
        || log "WARNING: the alert command failed"
}

load_configuration() {
    local file="${BACKUP_CONFIG:-}"
    [ -n "$file" ] || { log "ERROR: BACKUP_CONFIG must point to the configuration file"; exit 2; }
    [ -r "$file" ] || { log "ERROR: $file cannot be read"; exit 2; }

    case "$(stat -c '%a' "$file")" in
        *[1-7][0-7]|*[0-7][1-7]) log "ERROR: $file is readable by others (chmod 600)"; exit 2 ;;
    esac

    # shellcheck disable=SC1090
    set -a && . "$file" && set +a

    : "${BACKUP_PROJECT_DIR:?BACKUP_PROJECT_DIR is required}"
    : "${BACKUP_DIR:?BACKUP_DIR is required}"
    BACKUP_COMPOSE_ARGS="${BACKUP_COMPOSE_ARGS:--f docker-compose.yml}"
    [ -f "$BACKUP_PROJECT_DIR/docker-compose.yml" ] \
        || { log "ERROR: no docker-compose.yml in $BACKUP_PROJECT_DIR"; exit 2; }

    # A backup nobody hears about and sets that pile up for ever are two
    # ways of losing data (C2-08): both settings are required, in every
    # environment. "true" is an acceptable alert command for a rehearsal.
    [ -n "${BACKUP_ALERT_COMMAND:-}" ] \
        || { log "ERROR: BACKUP_ALERT_COMMAND is required: a failed backup must reach someone"; exit 2; }
    [[ "${BACKUP_RETENTION_DAYS:-}" =~ ^[1-9][0-9]*$ ]] \
        || { log "ERROR: BACKUP_RETENTION_DAYS is required: a number of days, decided with the RPO (US-086)"; exit 2; }
}

require_tools() {
    local tool
    for tool in "$@"; do
        command -v "$tool" >/dev/null 2>&1 || misconfigured "$tool is required"
    done
}

# docker compose of the project. Warnings of Compose about unset variables
# are not errors of the backup.
compose() {
    # shellcheck disable=SC2086
    (cd "$BACKUP_PROJECT_DIR" && docker compose $BACKUP_COMPOSE_ARGS "$@")
}

# The off-site bucket is reached by the application image, which carries the
# S3 client. Its credentials are given to this command only.
vault() {
    compose exec -T \
        -e BACKUP_S3_BUCKET -e BACKUP_S3_REGION -e BACKUP_S3_ENDPOINT \
        -e BACKUP_S3_ACCESS_KEY_ID -e BACKUP_S3_SECRET_ACCESS_KEY \
        -e BACKUP_S3_USE_PATH_STYLE_ENDPOINT -e BACKUP_S3_SERVER_SIDE_ENCRYPTION \
        -e BACKUP_S3_INSECURE_ENDPOINT_ALLOWED \
        -u www-data app php bin/console app:backup:vault "$@"
}

# A directory private to this run, in memory (/dev/shm) when the system has
# one: what it holds, an imported private key included, does not survive a
# crash on disk (US-083).
private_dir() {
    if [ -d /dev/shm ] && [ -w /dev/shm ]; then
        mktemp -d -p /dev/shm avatawork-backup.XXXXXXXX
    else
        mktemp -d
    fi
}

# GnuPG works in a directory of its own, removed at the end: the keyring of
# the operator is never read nor changed.
gpg_home() {
    if [ -z "${BACKUP_GNUPGHOME:-}" ]; then
        BACKUP_GNUPGHOME="$(private_dir)"
        export BACKUP_GNUPGHOME
    fi
    printf '%s' "$BACKUP_GNUPGHOME"
}

gpg_cleanup() {
    if [ -n "${BACKUP_GNUPGHOME:-}" ] && [ -d "$BACKUP_GNUPGHOME" ]; then
        gpgconf --homedir "$BACKUP_GNUPGHOME" --kill all >/dev/null 2>&1 || true
        rm -rf "$BACKUP_GNUPGHOME"
    fi
}

encryption_mode() {
    if [ -n "${BACKUP_GPG_PUBLIC_KEY_FILE:-}" ]; then
        printf 'public-key'
    elif [ -n "${BACKUP_PASSPHRASE_FILE:-}" ]; then
        printf 'passphrase'
    else
        printf 'none'
    fi
}

assert_encryption() {
    case "$(encryption_mode)" in
        public-key) [ -r "$BACKUP_GPG_PUBLIC_KEY_FILE" ] || misconfigured "$BACKUP_GPG_PUBLIC_KEY_FILE cannot be read" ;;
        passphrase) [ -s "$BACKUP_PASSPHRASE_FILE" ] || misconfigured "$BACKUP_PASSPHRASE_FILE is empty or missing" ;;
        *) misconfigured "set BACKUP_GPG_PUBLIC_KEY_FILE or BACKUP_PASSPHRASE_FILE: a backup is never written in clear" ;;
    esac
}

# Standard input to standard output.
encrypt() {
    local home
    home="$(gpg_home)"

    if [ "$(encryption_mode)" = "public-key" ]; then
        gpg --homedir "$home" --batch --quiet --no-tty --trust-model always \
            --cipher-algo AES256 --compress-algo none \
            --encrypt --recipient-file "$BACKUP_GPG_PUBLIC_KEY_FILE"
        return
    fi

    gpg --homedir "$home" --batch --quiet --no-tty --pinentry-mode loopback \
        --cipher-algo AES256 --compress-algo none --s2k-digest-algo SHA512 \
        --symmetric --passphrase-file "$BACKUP_PASSPHRASE_FILE"
}

# Standard input to standard output. GnuPG refuses a file that was altered.
decrypt() {
    local home
    home="$(gpg_home)"

    if [ "$(encryption_mode)" = "public-key" ]; then
        : "${BACKUP_GPG_PRIVATE_KEY_FILE:?BACKUP_GPG_PRIVATE_KEY_FILE is required to restore}"
        if [ ! -f "$home/.imported" ]; then
            gpg --homedir "$home" --batch --quiet --no-tty --import "$BACKUP_GPG_PRIVATE_KEY_FILE"
            : > "$home/.imported"
        fi
        gpg --homedir "$home" --batch --quiet --no-tty --pinentry-mode loopback \
            ${BACKUP_GPG_PRIVATE_KEY_PASSPHRASE_FILE:+--passphrase-file "$BACKUP_GPG_PRIVATE_KEY_PASSPHRASE_FILE"} \
            --decrypt
        return
    fi

    gpg --homedir "$home" --batch --quiet --no-tty --pinentry-mode loopback \
        --passphrase-file "$BACKUP_PASSPHRASE_FILE" --decrypt
}

# Runs SQL as the administrator of the database container. The password
# never leaves the container.
#   database_admin <database or ""> <statement>
database_admin() {
    compose exec -T db sh -c \
        'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --user=root --batch --skip-column-names --default-character-set=utf8mb4 ${0:+"$0"} --execute="$1"' \
        "$1" "$2" < /dev/null
}

database_name() {
    compose exec -T db sh -c 'printf "%s" "$MYSQL_DATABASE"' < /dev/null
}

# Name, row count and checksum of every table of a database, one per line.
# It is what a restored database is compared with.
table_integrity() {
    compose exec -T db sh -c '
        query() {
            MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --user=root --batch --skip-column-names \
                --default-character-set=utf8mb4 "$1" --execute="$2" < /dev/null
        }
        query "$0" "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \"BASE TABLE\" ORDER BY table_name" \
        | while read -r table; do
            rows="$(query "$0" "SELECT COUNT(*) FROM \`$table\`")"
            checksum="$(query "$0" "CHECKSUM TABLE \`$table\`" | cut -f2)"
            printf "%s\t%s\t%s\n" "$table" "$rows" "$checksum"
        done' "$1" < /dev/null
}

# Complete backup sets, oldest first. A set being written ends with .partial.
backup_sets() {
    [ -d "$BACKUP_DIR" ] || return 0
    find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' \
        | grep -E "$BACKUP_STAMP_PATTERN" | sort || true
}

latest_set() {
    backup_sets | tail -n 1
}

# Seconds since the epoch of a set name such as 20260929T181500Z.
stamp_epoch() {
    local stamp="$1"
    date -u -d "${stamp:0:4}-${stamp:4:2}-${stamp:6:2} ${stamp:9:2}:${stamp:11:2}:${stamp:13:2}" +%s
}

# Every artifact listed in the manifest has the recorded SHA-256.
verify_artifacts() {
    local directory="$1"
    [ -f "$directory/SHA256SUMS" ] || { log "ERROR: $directory has no SHA256SUMS"; return 1; }
    (cd "$directory" && sha256sum --check --strict --quiet SHA256SUMS)
}
