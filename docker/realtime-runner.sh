#!/bin/sh

# The PHP workers that tell Centrifugo who may connect (deploy/realtime).
# They only run when the event server is on: REALTIME_ENABLED, read the way
# the application reads it.
case "$(printf '%s' "${REALTIME_ENABLED:-}" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' | tr '[:upper:]' '[:lower:]')" in
    1|true|on|yes)
        exec /usr/local/bin/rr serve -w /var/www/html -c deploy/realtime/roadrunner.yaml
        ;;
esac

echo "Event server off (REALTIME_ENABLED): no realtime worker."
exec sleep infinity
