#!/bin/sh
# Bounded cron entrypoint for an installation with a private ClamAV scanner.
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
PHP_BIN=${PHP_BIN:-/usr/bin/php}
AV="$ROOT/var/antivirus"
mkdir -p "$ROOT/var/lock"
exec 9>"$ROOT/var/lock/shared-hosting-cron.lock"
flock -n 9 || exit 0

# Refresh at most every six hours. A failed update is retried after an hour;
# the scanner itself refuses definitions older than three days.
if [ -x "$AV/update" ]; then
    now=$(date +%s)
    last=0
    if [ -f "$AV/update-attempt" ]; then last=$(stat -c %Y "$AV/update-attempt"); fi
    interval=3600
    if [ -f "$AV/update-success" ] && [ "$AV/update-success" -nt "$AV/update-attempt" ]; then interval=21600; fi
    if [ "$((now - last))" -ge "$interval" ]; then
        touch "$AV/update-attempt"
        if timeout 180 "$AV/update" >> "$AV/log/update-cron.log" 2>&1; then
            touch "$AV/update-success"
        else
            printf '%s Antivirus signature update failed; file imports remain fail-closed.\n' "$(date -u +%FT%TZ)" >&2
        fi
    fi
fi

# Preserve the host's disabled functions, enabling only the process API used
# by Symfony Process to invoke the configured scanner without a shell.
disabled=$($PHP_BIN -r '$v=array_filter(array_map("trim",explode(",",ini_get("disable_functions"))),static fn($f)=>$f!=="proc_open");echo implode(",",$v);')
exec "$PHP_BIN" -d "disable_functions=$disabled" "$ROOT/cron.php"
