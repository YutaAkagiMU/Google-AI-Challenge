#!/bin/sh
set -eu

# File-backed sessions are ephemeral on the demo host.
if [ -z "${APP_KEY:-}" ]; then
    APP_KEY="$(php -r 'echo "base64:", base64_encode(random_bytes(32));')"
    export APP_KEY
fi

if [ -z "${APP_URL:-}" ] && [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
    export APP_URL="$RENDER_EXTERNAL_URL"
fi

exec apache2-foreground
