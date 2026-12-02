#!/bin/bash
# The web role answers its probes through nginx and PHP-FPM: starts both (entrypoint `web`), asks /healthz and expects
# 200 with `application/json` and `"status":"ok"`. A web server that serves index.php as a file fails here. Run in the
# image build (Dockerfile) and against a mounted checkout on the target PHP (docs/operations.md).
set -euo pipefail
clouddrive-entrypoint web >/tmp/probe-check.log 2>&1 &
for attempt in $(seq 1 50); do
    if curl -s -o /dev/null http://127.0.0.1:8080/healthz; then
        break
    fi
    sleep 0.2
done
headers=$(curl -s -D - -o /tmp/probe-body http://127.0.0.1:8080/healthz)
status=$(printf '%s' "$headers" | head -1)
contentType=$(printf '%s' "$headers" | tr -d '\r' | grep -i '^content-type:' | cut -d' ' -f2-)
body=$(cat /tmp/probe-body)
kill %1 2>/dev/null || true
wait 2>/dev/null || true
if [[ "$status" != *" 200"* || "$contentType" != application/json* || "$body" != *'"status":"ok"'* ]]; then
    echo "probe check failed: $status / $contentType / ${body:0:120}" >&2
    tail -20 /tmp/probe-check.log >&2
    exit 1
fi
echo "probe check ok: $status, $contentType, $body"
