#!/bin/bash
# The web role answers its probes through nginx and PHP-FPM: starts both (entrypoint `web`), asks /healthz and expects
# 200 with `application/json` and `"status":"ok"`. A web server that serves index.php as a file fails here. Run in the
# image build (Dockerfile) and against a mounted checkout on the target PHP (docs/operations.md).
set -euo pipefail
clouddrive-entrypoint web >/tmp/probe-check.log 2>&1 &
webPid=$!
for attempt in $(seq 1 50); do
    if curl -sf --max-time 2 -o /dev/null http://127.0.0.1:8080/healthz; then
        break
    fi
    sleep 0.2
done
headers=$(curl -s --max-time 10 -D - -o /tmp/probe-body http://127.0.0.1:8080/healthz || true)
# the web gateway answers before any body byte (docs/operations.md › Web gateway): an unknown credential 401 from the
# admit pool, a chunked body 411, a form body 415
unknownStatus=$(curl -s --max-time 10 -o /dev/null -w '%{http_code}' -H 'Authorization: Bearer probe-check-unknown-credential' http://127.0.0.1:8080/api/drive/spaces || true)
chunkedStatus=$(curl -s --max-time 10 -o /dev/null -w '%{http_code}' -H 'Transfer-Encoding: chunked' --data-binary probe http://127.0.0.1:8080/api/drive/spaces || true)
formStatus=$(curl -s --max-time 10 -o /dev/null -w '%{http_code}' --data 'a=b' http://127.0.0.1:8080/api/drive/spaces || true)
status=$(printf '%s' "$headers" | head -1)
contentType=$(printf '%s' "$headers" | tr -d '\r' | { grep -i '^content-type:' || true; } | cut -d' ' -f2-)
body=$(cat /tmp/probe-body 2>/dev/null || true)
# stop the web role and everything it started (nginx and FPM run on as its children or daemons)
kill "$webPid" 2>/dev/null || true
pkill -QUIT nginx 2>/dev/null || true
pkill -QUIT php-fpm 2>/dev/null || true
sleep 1
pkill -KILL nginx 2>/dev/null || true
pkill -KILL php-fpm 2>/dev/null || true
if [[ "$status" != *" 200"* || "$contentType" != application/json* || "$body" != *'"status":"ok"'* || "$unknownStatus" != 401 || "$chunkedStatus" != 411 || "$formStatus" != 415 ]]; then
    echo "probe check failed: $status / $contentType / ${body:0:120} / gateway $unknownStatus $chunkedStatus $formStatus" >&2
    tail -20 /tmp/probe-check.log >&2
    exit 1
fi
echo "probe check ok: $status, $contentType, $body; gateway 401 / 411 / 415"
