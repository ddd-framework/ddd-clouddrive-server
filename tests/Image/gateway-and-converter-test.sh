#!/bin/bash
# The image's web gateway and converter limits against the shipped nginx, FPM and PHP configuration (H-D4, H-D5, H-D6,
# S-D2 spool part, R-D3 of the drive's 2.0.0 hardening; docs/operations.md › Web gateway, Converter isolation).
# Gated: runs only with DDD_CLOUDDRIVE_SERVER_IMAGE_TEST=1 and an image tag (default clouddrive-server:test, built
# from this checkout). Starts its own container (project name below) without a database: every admitted request that
# reaches the application after its body fails fast on the database (connection refused), which is all the gateway
# needs. Removes its container at the end.
#
#   docker build -t clouddrive-server:test . && DDD_CLOUDDRIVE_SERVER_IMAGE_TEST=1 tests/Image/gateway-and-converter-test.sh
set -euo pipefail
if [[ "${DDD_CLOUDDRIVE_SERVER_IMAGE_TEST:-}" != 1 ]]; then
    echo "skipped: set DDD_CLOUDDRIVE_SERVER_IMAGE_TEST=1"
    exit 0
fi
image="${DDD_CLOUDDRIVE_SERVER_IMAGE:-clouddrive-server:test}"
container="clouddrive-gateway-test-$$"
port="${DDD_CLOUDDRIVE_SERVER_IMAGE_TEST_PORT:-58080}"
credential="gateway-test-credential-0123456789abcdef"
credentialHash=$(printf '%s' "$credential" | shasum -a 256 | cut -d' ' -f1)
failures=0

check() {
    local name="$1" expected="$2" actual="$3"
    if [[ "$actual" == "$expected" ]]; then
        echo "ok   $name ($actual)"
    else
        echo "FAIL $name: expected $expected, got $actual"
        failures=$((failures + 1))
    fi
}

slots() {
    # the records of the slot file as "state:pid" words
    docker exec "$container" php -r '
        require "/srv/clouddrive/vendor/autoload.php";
        $slotFile = new DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile("/tmp/clouddrive-gateway/slots", 14);
        foreach ($slotFile->readRecords()->getElements() as $record) { echo $record->state, ":", $record->processId, " "; }'
}

countSlots() {
    slots | tr ' ' '\n' | grep -c "^$1:" || true
}

cleanup() {
    docker rm -f "$container" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker run -d --name "$container" -p "127.0.0.1:${port}:8080" \
    -e CLOUDDRIVE_SERVER_API_KEYS="gateway-test:NORMAL:${credentialHash}" \
    -e CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS="gateway-test-not-a-secret-0123456789abcdef" \
    -e PLATFORM_DB_DEFAULT_HOST=127.0.0.1 -e PLATFORM_DB_DEFAULT_PORT=1 -e PLATFORM_DB_DEFAULT_DATABASE=none \
    -e PLATFORM_DB_DEFAULT_USER=none -e PLATFORM_DB_DEFAULT_PASSWORD=none \
    "$image" web >/dev/null
for attempt in $(seq 1 50); do
    curl -sf -o /dev/null "http://127.0.0.1:${port}/healthz" && break
    sleep 0.2
done
base="http://127.0.0.1:${port}"
auth="Authorization: Bearer ${credential}"

echo "== H-D4: refusals before any body byte"
check "probe without credential" 200 "$(curl -s -o /dev/null -w '%{http_code}' "$base/healthz")"
unknownResult=$(head -c $((64 * 1024 * 1024)) /dev/zero | curl -s -o /dev/null -w '%{http_code} %{size_upload}' -X PUT -H 'Authorization: Bearer unknown-credential-of-the-test' -H 'Content-Type: application/octet-stream' --data-binary @- "$base/drive-content/uploads/content" || true)
check "unknown credential, 64 MiB upload" 401 "${unknownResult%% *}"
uploadedBytes="${unknownResult##* }"
if [[ "${uploadedBytes%.*}" -lt $((8 * 1024 * 1024)) ]]; then echo "ok   body not read ($uploadedBytes bytes left the client)"; else echo "FAIL the 401 came after $uploadedBytes body bytes"; failures=$((failures + 1)); fi
check "chunked" 411 "$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" -H 'Transfer-Encoding: chunked' -H 'Content-Type: application/json' --data-binary '{}' "$base/api/drive/spaces")"
check "form" 415 "$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" --data 'a=b' "$base/api/drive/spaces")"
check "multipart" 415 "$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" -F 'a=b' "$base/api/drive/spaces")"
check "JSON POST above 1 MiB" 413 "$(head -c $((2 * 1024 * 1024)) /dev/zero | curl -s -o /dev/null -w '%{http_code}' -H "$auth" -H 'Content-Type: application/json' --data-binary @- "$base/api/drive/spaces")"
check "PUT above 64 MiB" 413 "$(head -c $((70 * 1024 * 1024)) /dev/zero | curl -s -o /dev/null -w '%{http_code}' -X PUT -H "$auth" -H 'Content-Type: application/octet-stream' --data-binary @- "$base/drive-content/uploads/content")"
putStatus=$(head -c $((10 * 1024 * 1024)) /dev/zero | curl -s -o /dev/null -w '%{http_code}' -X PUT -H "$auth" -H 'Content-Type: application/octet-stream' --data-binary @- "$base/drive-content/uploads/content")
if [[ "$putStatus" != 413 && "$putStatus" != 401 && "$putStatus" != 429 && "$putStatus" != 503 ]]; then echo "ok   10 MiB PUT admitted and read by the application ($putStatus)"; else echo "FAIL 10 MiB PUT refused by the gateway ($putStatus)"; failures=$((failures + 1)); fi
check "every slot free after the calls" 14 "$(countSlots F)"
longCredential=$(head -c 300 /dev/zero | tr '\0' 'a')
check "an Authorization header above 200 bytes: 401 before any limit key" 401 "$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer ${longCredential}" "$base/api/drive/spaces")"
if docker logs "$container" 2>&1 | grep -q "$longCredential"; then echo "FAIL the long credential reached a log"; failures=$((failures + 1)); else echo "ok   the long credential is in no log"; fi
check "a probe takes no POST" 405 "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data-binary '{}' "$base/healthz")"
check "a probe takes no body" 413 "$(curl -s -o /dev/null -w '%{http_code}' -X GET -H 'Content-Type: application/json' --data-binary '{}' "$base/readyz")"

echo "== H-D4 / H-D5: trickled bodies hold a slot only after the bind, end 408, release when the child is free"
trickle() {
    # $1 method, $2 path, $3 content type, $4 declared length, $5 fast prefix bytes; 1 KiB/s afterwards
    python3 - "$port" "$credential" "$@" <<'PYTHON'
import socket, sys, time
port, credential, method, path, contentType, length, prefix = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5], int(sys.argv[6]), int(sys.argv[7])
connection = socket.create_connection(("127.0.0.1", int(port)))
connection.sendall(f"{method} {path} HTTP/1.1\r\nHost: drive\r\nAuthorization: Bearer {credential}\r\nContent-Type: {contentType}\r\nContent-Length: {length}\r\nConnection: close\r\n\r\n".encode())
sent = 0
connection.settimeout(0.05)
started = time.time()
answer = b""
while sent < length and time.time() - started < 120:
    chunk = prefix if sent == 0 and prefix > 0 else 1024
    chunk = min(chunk, length - sent)
    try:
        connection.sendall(b"x" * chunk)
    except OSError:
        break
    sent += chunk
    try:
        answer += connection.recv(4096)
        if answer:
            break
    except socket.timeout:
        pass
    except OSError:
        break
    time.sleep(1)
connection.settimeout(60)
try:
    while True:
        data = connection.recv(4096)
        if not data:
            break
        answer += data
except OSError:
    pass
status = answer.split(b" ", 2)[1].decode() if answer.startswith(b"HTTP/") else "none"
print(f"{status} {round(time.time() - started)}")
PYTHON
}
trickle POST /api/drive/spaces application/json 200000 0 > /tmp/gateway-trickle-$$ &
tricklePid=$!
sleep 4
check "a JSON trickle holds one slot while it reads its body" 1 "$(countSlots R)"
boundPid=$(slots | tr ' ' '\n' | grep '^R:' | cut -d: -f2)
if docker exec "$container" test -d "/proc/$boundPid"; then echo "ok   the bound pid $boundPid is a live FPM child"; else echo "FAIL bound pid $boundPid is not alive"; failures=$((failures + 1)); fi
wait "$tricklePid" || true
trickleResult=$(cat /tmp/gateway-trickle-$$)
check "the trickle ends 408 at the minimum rate" 408 "${trickleResult%% *}"
sleep 1
check "its slot is free once the child is free" 14 "$(countSlots F)"

echo "== H-D5: a byte-scale trickle of a 64 MiB body (PHP's read blocks) is ended after one progress window"
python3 - "$port" "$credential" > /tmp/gateway-byte-trickle-$$ <<'PYTHON' &
import socket, sys, time
port, credential = sys.argv[1], sys.argv[2]
connection = socket.create_connection(("127.0.0.1", int(port)))
connection.sendall(f"PUT /drive-content/uploads/content HTTP/1.1\r\nHost: drive\r\nAuthorization: Bearer {credential}\r\nContent-Type: application/octet-stream\r\nContent-Length: {64 * 1024 * 1024}\r\nConnection: close\r\n\r\n".encode())
started = time.time()
connection.settimeout(0.1)
answer = b""
while time.time() - started < 90:
    try:
        connection.sendall(b"x")
    except OSError:
        break
    try:
        data = connection.recv(4096)
        if not data:
            break
        answer += data
        break
    except socket.timeout:
        pass
    except OSError:
        break
    time.sleep(5)
status = answer.split(b" ", 2)[1].decode() if answer.startswith(b"HTTP/") else "closed"
print(f"{status} {round(time.time() - started)}")
PYTHON
byteTricklePid=$!
sleep 4
check "the byte trickle reads its body under the progress rule" 1 "$(countSlots R)"
# one byte every 5 s instead of 64 KiB/s: the first judgement after the 30 s window ends it, not the declared length
# (a deadline from 64 MiB at the minimum rate would have been 1054 s); a later admission reconciles
sleep 30
curl -s -o /dev/null -H "$auth" -H 'Content-Type: application/json' --data-binary '{}' "$base/api/drive/spaces" || true
wait "$byteTricklePid" || true
byteTrickleResult=$(cat /tmp/gateway-byte-trickle-$$)
byteTrickleSeconds="${byteTrickleResult##* }"
if [[ "$byteTrickleSeconds" -lt 60 ]]; then echo "ok   the byte trickle was ended after ${byteTrickleSeconds} s (${byteTrickleResult%% *})"; else echo "FAIL the byte trickle ran ${byteTrickleSeconds} s"; failures=$((failures + 1)); fi
sleep 1
curl -s -o /dev/null -H "$auth" -H 'Content-Type: application/json' --data-binary '{}' "$base/api/drive/spaces" || true
check "its slot is free again" 14 "$(countSlots F)"

echo "== H-D4 / H-D6 / S-D2: every slot taken, the 15th call 429, probes still answer, a killed child's slot and spool"
for index in $(seq 1 14); do
    trickle PUT /drive-content/uploads/content application/octet-stream 5000000 40000 > /dev/null &
done
sleep 5
# the trickles are interactive calls: they take every slot but the background reserve (3, from 3.3.0)
check "eleven occupied slots, the background reserve free (bound, or admitted while the child boots)" 3 "$(countSlots F)"
check "the next call is refused before its body" 429 "$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" -H 'Content-Type: application/json' --data-binary '{}' "$base/api/drive/spaces")"
check "the probe answers with every slot taken" 200 "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$base/healthz")"
# the preview lane: 40 delivery reads at once with X-Drive-Call-Class preview reach the pool `preview` while every main
# slot is taken (a forged token: the application answers 403 TOKEN_INVALID, the gateway never 429); without the header 429
previewStatuses=$(seq 1 40 | xargs -P 40 -I{} curl -s -o /dev/null -w '%{http_code}\n' --max-time 20 -H "$auth" -H 'X-Drive-Call-Class: preview' "$base/drive-content/deliveries?token=forged.token")
check "40 preview reads at once, none refused by the gateway" 40 "$(echo "$previewStatuses" | grep -c '^403$' || true)"
check "the same read without the header waits for a main slot" 429 "$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" "$base/drive-content/deliveries?token=forged.token")"
check "the preview lane's slots are free again" 64 "$(docker exec "$container" php -r 'require "/srv/clouddrive/vendor/autoload.php"; echo (new DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile("/tmp/clouddrive-gateway/preview-slots", 64, null, 900, "/proc", 0, 0, "preview"))->readRecords()->countInState("F");')"
# FPM spawns its children one by one: wait until every admission is bound and reading (no record still ADMITTED)
for attempt in $(seq 1 20); do
    [[ "$(countSlots A)" == 0 ]] && break
    sleep 0.5
done
spoolBefore=$(docker exec "$container" sh -c 'ls /var/lib/clouddrive/spool | wc -l')
check "each admitted trickle above 16 KiB has its spool file" 11 "$(echo "$spoolBefore" | tr -d ' ')"
victimPid=$(slots | tr ' ' '\n' | grep -E '^(R|B):' | head -1 | cut -d: -f2)
docker exec -u 0 "$container" kill -9 "$victimPid"
sleep 1
# the next admission reconciles: the killed child's spool file is deleted first, then its slot is free
admitStatus=$(curl -s -o /dev/null -w '%{http_code}' -H "$auth" -H 'Content-Type: application/json' --data-binary '{}' "$base/api/drive/spaces")
if [[ "$admitStatus" != 429 ]]; then echo "ok   the killed child's slot was freed ($admitStatus)"; else echo "FAIL the killed child's slot stayed taken"; failures=$((failures + 1)); fi
check "the killed child's spool file is gone" 10 "$(docker exec "$container" sh -c 'ls /var/lib/clouddrive/spool | wc -l' | tr -d ' ')"
docker exec "$container" sh -c 'printf "broken" | dd of=/tmp/clouddrive-gateway/slots bs=1 seek=200 conv=notrunc status=none'
check "a broken record reads as occupied (never as free)" 1 "$(countSlots U)"
wait || true
sleep 2

echo "== R-D3: the runner's limits on the converter (as www-data, switched to the converter uid)"
runner=/usr/local/libexec/clouddrive/clouddrive-converter-run
jobDirectory=$(docker exec "$container" sh -c 'd=$(mktemp -d /tmp/rd3.XXXXXX); chmod 0777 "$d"; echo "$d"')
runLimited() {
    # $1 runner limit options, $2 shell script run by the converter uid in the job directory; prints the exit code
    docker exec -w "$jobDirectory" "$container" sh -c "$runner run $1 -- /bin/sh -c '$2' >/dev/null 2>&1; echo \$?"
}
# RLIMIT_FSIZE: the write beyond 1 MiB gets SIGXFSZ (128 + 25)
check "RLIMIT_FSIZE stops a large write" 153 "$(runLimited '--max-file-bytes 1048576' "head -c 5000000 /dev/zero > $jobDirectory/big")"
check "a small write passes the same limit" 0 "$(runLimited '--max-file-bytes 1048576' "head -c 1000 /dev/zero > $jobDirectory/small")"
# RLIMIT_NOFILE / RLIMIT_NPROC as the converter sees them (soft and hard)
check "RLIMIT_NOFILE set" 0 "$(runLimited '--max-open-files 16' 'grep -Eq "^Max open files +16 +16 " /proc/self/limits')"
# (grep as the converter itself: under 10 processes a shell may find no fork left, the limit counts the uid's processes)
check "RLIMIT_NPROC set" 0 "$(docker exec -w "$jobDirectory" "$container" sh -c "$runner run --max-processes 10 -- /bin/grep -Eq '^Max processes +10 +10 ' /proc/self/limits; echo \$?")"
# RLIMIT_NPROC: forks of the converter uid stop at the limit
check "RLIMIT_NPROC stops a fork flood" yes "$(runLimited '--max-processes 10' 'for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do sleep 3 & done; wait' | grep -qv '^0$' && echo yes || echo no)"
echo "== R-D3: a conversion under a supervised consumer's scratch directory (0700, the converter uid switched)"
scratchJob=$(docker exec "$container" sh -c 'root=/tmp/drive-render-test; mkdir -p -m 0700 "$root/host_drive_render"; chmod 0700 "$root"; d=$(mktemp -d "$root/host_drive_render/ddd-XXXXXX"); printf "hello" > "$d/in.txt"; chgrp -R clouddrive-converter "$d"; chmod 2770 "$d"; chmod 0660 "$d/in.txt"; echo "$d"')
check "without search access on the ancestors the converter cannot open its input" 1 "$(docker exec "$container" sh -c "$runner run -- /bin/cat $scratchJob/in.txt >/dev/null 2>&1; echo \$?")"
docker exec "$container" php -r 'require "/srv/clouddrive/vendor/autoload.php"; (new DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService())->grantConverterGroupTraversalOfAncestors($argv[1], (int)posix_getgrnam("clouddrive-converter")["gid"]);' "$scratchJob"
check "with search access it reads its input" hello "$(docker exec "$container" sh -c "$runner run -- /bin/cat $scratchJob/in.txt 2>/dev/null")"
check "and cannot list the consumer's scratch directory" 2 "$(docker exec "$container" sh -c "$runner run -- /bin/ls /tmp/drive-render-test/host_drive_render >/dev/null 2>&1; echo \$?")"
docker exec -w "$scratchJob" -e HOME="$scratchJob" -e TMPDIR="$scratchJob" "$container" sh -c "$runner run -- /usr/bin/soffice --headless --norestore -env:UserInstallation=file://$scratchJob/profile --convert-to pdf --outdir $scratchJob $scratchJob/in.txt >/dev/null 2>&1" || true
check "LibreOffice converts there as the converter uid" yes "$(docker exec "$container" sh -c "test -s $scratchJob/in.pdf && echo yes || echo no")"
check "the runner refuses a bad limit" 2 "$(docker exec "$container" sh -c "$runner run --max-file-bytes abc -- /bin/true >/dev/null 2>&1; echo \$?")"

echo "== OCR: tesseract reads a scanned line with the default languages (contentIndex.ocr)"
docker exec "$container" php -r '$picture = imagecreatetruecolor(400, 40); imagefill($picture, 0, 0, imagecolorallocate($picture, 255, 255, 255)); imagestring($picture, 5, 10, 12, "Invoice number 4711 paid", imagecolorallocate($picture, 0, 0, 0)); $scaled = imagescale($picture, 1600, 160); imagepng($scaled, "/tmp/ocr-probe.png");'
check "tesseract reads the line (deu+eng)" yes "$(docker exec "$container" sh -c 'tesseract /tmp/ocr-probe.png stdout -l deu+eng --psm 6 2>/dev/null | grep -q 4711 && echo yes || echo no')"
check "the German and English data are installed" "deu eng" "$(docker exec "$container" sh -c 'tesseract --list-langs 2>&1 | grep -x -e deu -e eng | sort | tr "\n" " " | sed "s/ $//"')"

echo "== H-D6 / S-D2: a restart after a crash empties the spool before it frees a slot; a spool it cannot empty stops the start"
# a crashed container: its spool (a volume that outlives the container) keeps orphans, its slot file occupied records
docker exec "$container" sh -c 'for name in phpORPHAN1 phpORPHAN2 phpORPHAN3; do head -c 100000 /dev/zero > /var/lib/clouddrive/spool/$name; done'
docker kill -s KILL "$container" >/dev/null
docker start "$container" >/dev/null
for attempt in $(seq 1 50); do
    curl -sf -o /dev/null "$base/healthz" && break
    sleep 0.2
done
check "the restarted container has no orphan in its spool" 0 "$(docker exec "$container" sh -c 'ls /var/lib/clouddrive/spool | wc -l' | tr -d ' ')"
check "and every slot free" 14 "$(countSlots F)"
docker exec "$container" sh -c 'head -c 100000 /dev/zero > /var/lib/clouddrive/spool/phpORPHAN4'
docker exec -u 0 "$container" chmod 0500 /var/lib/clouddrive/spool
docker kill -s KILL "$container" >/dev/null
docker start "$container" >/dev/null
sleep 3
check "a spool that cannot be emptied refuses the start" false "$(docker inspect -f '{{.State.Running}}' "$container")"
check "with a failed exit" 1 "$(docker inspect -f '{{.State.ExitCode}}' "$container")"
if docker logs "$container" 2>&1 | grep -q 'The spool directory cannot be emptied'; then echo "ok   the refusal names the spool"; else echo "FAIL the refusal is not in the log"; failures=$((failures + 1)); fi

echo
if [[ "$failures" -gt 0 ]]; then
    echo "$failures checks failed"
    exit 1
fi
echo "all checks passed"
