#!/usr/bin/env bash
# Tells whether a recent and complete backup exists (US-082). To be run by
# the scheduler, independently of backup.sh: it also sees the backup that
# never started.
#
#   BACKUP_CONFIG=/etc/avatawork/backup.env scripts/backup/check.sh
#
# Exit code 0 when the latest set is complete, unaltered and younger than
# BACKUP_MAX_AGE_HOURS; 1 otherwise and 2 when the configuration cannot be
# used, after BACKUP_ALERT_COMMAND was run.

# shellcheck source=lib.sh
. "$(dirname "$(readlink -f "$0")")/lib.sh"

load_configuration
require_tools sha256sum find

[ -n "${BACKUP_MAX_AGE_HOURS:-}" ] \
    || misconfigured "BACKUP_MAX_AGE_HOURS is not set: it follows from the recovery point objective"

STAMP="$(latest_set)"
[ -n "$STAMP" ] || fail "no backup set exists in $BACKUP_DIR"

SET="$BACKUP_DIR/$STAMP"
AGE_HOURS="$(( ( $(date +%s) - $(stamp_epoch "$STAMP") ) / 3600 ))"

[ -f "$SET/manifest.json" ] || fail "the latest set $STAMP has no manifest"
[ -f "$SET/database.sql.gz.gpg" ] || fail "the latest set $STAMP has no database dump"
verify_artifacts "$SET" || fail "an artifact of the latest set $STAMP is missing or altered"
! grep -q '"files_protection": "none"' "$SET/manifest.json" \
    || fail "the latest set $STAMP holds the database only: the user files of the bucket are not mirrored off site"

[ "$AGE_HOURS" -lt "$BACKUP_MAX_AGE_HOURS" ] \
    || fail "the latest backup $STAMP is $AGE_HOURS hours old, the limit is $BACKUP_MAX_AGE_HOURS hours"

if [ -n "${BACKUP_S3_BUCKET:-}" ]; then
    require_tools docker
    # Name and size of every file, on both sides.
    # files.index exists off site only: it lists the mirrored user files.
    REMOTE="$(vault list "$STAMP/" < /dev/null | grep -E "^$STAMP/" | cut -d/ -f2- | grep -v '^files.index' | LC_ALL=C sort || true)"
    LOCAL="$(find "$SET" -maxdepth 1 -type f -printf '%f\t%s\n' | LC_ALL=C sort)"
    [ "$REMOTE" = "$LOCAL" ] \
        || fail "the off-site copy of $STAMP differs from the local set ($(printf '%s' "$REMOTE" | grep -c . || true) file(s) against $(printf '%s' "$LOCAL" | grep -c . || true))"
fi

log "check: latest backup $STAMP, $AGE_HOURS hours old, complete ($(du -sh "$SET" | cut -f1))"
