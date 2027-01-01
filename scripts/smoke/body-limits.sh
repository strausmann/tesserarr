#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Smoke test of both request-body limit stages on a built image (Go audit #3).
#
#   scripts/smoke/body-limits.sh [image]     default image: tesserarr:dev
#
#   1. body above 1.25 MiB on a non-API path   -> 413 from Caddy (request_body max_size)
#   2. body above 64 KiB on /api/...        -> 413 from the app ({"error":"payload_too_large"})
#   2b. multipart above 64 KiB on /api/...  -> 415 (PHP parses it before the app; php://input is empty)
#   2c. chunked multipart on /api/...        -> 415 (411 only where a route allows multipart)
#   2d. body above 64 KiB on POST /login     -> 413 from the app (auth routes by name)
#   3. body sent at 1 byte/s                -> connection closed within 12 s (read_body 10s
#                                              plus Connection: close, see docker/Caddyfile)
#   4. 40 bodies that stop after one byte   (the server runs with 8 PHP threads here) -> /up still gets an answer at once: PHP only gets complete requests
#   5. every one of those bodies after 10 s -> 408 from Caddy
#   6. a body that reads like the matcher   -> reaches the app like any other
#      a complete non-ASCII body after 9 s   -> reaches the app
#   7. chunked body: complete -> app; above 1.25 MiB -> 413; never ended -> 408, not passed on
#
# No database is needed: both stages answer before routing reaches one.
set -euo pipefail

image="${1:-tesserarr:dev}"
name="tesserarr-smoke-body-$$"
work="$(mktemp -d)"

cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

docker run -d --name "$name" -p 127.0.0.1::8080 \
    -e APP_ENV=production -e APP_DEBUG=false \
    -e "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)" -e DB_PASSWORD=smoke-only \
    -e "FRANKENPHP_CONFIG=num_threads 8" \
    -e TESSERARR_PII_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e TESSERARR_BLIND_INDEX_KEY="base64:$(head -c 32 /dev/urandom | base64)" \
    "$image" >/dev/null

port="$(docker port "$name" 8080/tcp | head -n 1 | sed 's/.*://')"
base="http://127.0.0.1:${port}"

for _ in $(seq 1 100); do
    curl --silent --output /dev/null "$base/up" && break
    sleep 0.2
done
curl --silent --output /dev/null "$base/up" || fail "server did not come up"

# 1. Caddy stage
head -c $((1280 * 1024 + 1)) /dev/zero >"$work/over-limit"
code="$(curl --silent --output "$work/caddy.out" --write-out '%{http_code}' \
    -H 'Content-Type: application/octet-stream' --data-binary @"$work/over-limit" "$base/smoke")"
[ "$code" = 413 ] || fail "body above 1.25 MiB on a non-API path: expected 413 from Caddy, got $code"
if grep -q payload_too_large "$work/caddy.out"; then
    fail "the 413 above 1.25 MiB came from the app, not from Caddy"
fi
echo "ok: body above 1.25 MiB -> 413 from Caddy"

# 2. App stage
head -c 70000 /dev/zero | tr '\0' a | sed 's/^/{"pad":"/; s/$/"}/' >"$work/over-64kib.json"
code="$(curl --silent --output "$work/app.out" --write-out '%{http_code}' \
    -H 'Content-Type: application/json' --data-binary @"$work/over-64kib.json" "$base/api/v1/smoke")"
[ "$code" = 413 ] || fail "body above 64 KiB on /api: expected 413 from the app, got $code"
grep -q '"error":"payload_too_large"' "$work/app.out" || fail "the 413 on /api did not come from the app: $(cat "$work/app.out")"
echo "ok: body above 64 KiB on /api -> 413 from the app"

head -c 70000 /dev/urandom >"$work/blob.bin"
code="$(curl --silent --output "$work/multipart.out" --write-out '%{http_code}' \
    -F "blob=@$work/blob.bin" "$base/api/v1/smoke")"
[ "$code" = 415 ] || fail "multipart above 64 KiB on /api: expected 415, got $code"
echo "ok: multipart on /api -> 415"

code="$(curl --silent --output "$work/chunked.out" --write-out '%{http_code}' \
    -H 'Transfer-Encoding: chunked' -F "blob=@$work/blob.bin" "$base/api/v1/smoke")"
[ "$code" = 415 ] || fail "chunked multipart on /api: expected 415, got $code"
echo "ok: chunked multipart on /api -> 415"

code="$(curl --silent --output "$work/login.out" --write-out '%{http_code}' \
    -H 'Content-Type: application/json' --data-binary @"$work/over-64kib.json" "$base/login")"
[ "$code" = 413 ] || fail "body above 64 KiB on POST /login: expected 413, got $code"
grep -q '"error":"payload_too_large"' "$work/login.out" || fail "the 413 on /login did not come from the app"
echo "ok: body above 64 KiB on POST /login -> 413 from the app"

# 3. Slow body: 100 declared bytes, one per second, streamed from a
# generator. curl's own --limit-rate throttles the download of the response
# as well, so it would measure the client, not the server. A declared length
# without "Expect: 100-continue" is the case net/http keeps open longest.
set +e
elapsed="$({ for _ in $(seq 1 100); do printf a; sleep 1; done; } 2>/dev/null \
    | curl --silent --output /dev/null --write-out '%{time_total}' --max-time 30 -X POST \
        -H 'Content-Type: application/x-www-form-urlencoded' -H 'Content-Length: 100' \
        -H 'Transfer-Encoding:' -H 'Expect:' -T - "$base/smoke")"
status=$?
set -e
if [ "$status" -eq 28 ] || awk -v t="$elapsed" 'BEGIN { exit !(t > 12) }'; then
    fail "body at 1 byte/s: connection still open after ${elapsed}s (curl exit $status)"
fi
echo "ok: body at 1 byte/s -> connection closed after ${elapsed}s"

# 4. More bodies that never finish than the server has PHP threads.
for i in $(seq 1 40); do
    { printf a; sleep 15; } \
        | curl --silent --output "$work/held-$i.out" --write-out '%{http_code}' --max-time 30 -X POST \
            -H 'Content-Type: application/x-www-form-urlencoded' -H 'Content-Length: 100' \
            -H 'Transfer-Encoding:' -H 'Expect:' -T - "$base/smoke" >"$work/held-$i.code" 2>/dev/null &
done
sleep 2
code="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 3 "$base/up")" || true
# Without a database /up may report 500; what counts is that a PHP thread answers at all (000 = none did).
[ "$code" != 000 ] || fail "/up while 40 bodies are on their way: no answer within 3 s"
echo "ok: /up answers while 40 bodies are on their way"

# 5. What arrived of them is not acted on.
wait
for i in $(seq 1 40); do
    [ "$(cat "$work/held-$i.code")" = 408 ] \
        || fail "body $i that stopped short: expected 408, got $(cat "$work/held-$i.code") $(cat "$work/held-$i.out")"
done
echo "ok: bodies that stopped short -> 408"


# 6. The matcher that makes Caddy read the body (@body_read) must let every body through: one that equals
# what it is compared with would get an empty 200 from Caddy instead of an answer of the app.
for body in 'tesserarr:never' '{http.request.uuid}'; do
    size="$(curl --silent --output /dev/null --write-out '%{size_download}' --max-time 5 \
        -H 'Content-Type: application/x-www-form-urlencoded' --data-raw "$body" "$base/smoke")"
    [ "$size" != 0 ] || fail "the body $body did not reach the app"
done
echo "ok: every body reaches the app"

# 7. Without a declared length the web server is the only one that can see that a body did not end.
code="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 5 -H 'Transfer-Encoding: chunked' \
    -H 'Content-Type: application/json' --data-binary '{"a":1}' "$base/api/v1/smoke")"
[ "$code" != 000 ] && [ "$code" != 408 ] || fail "a complete chunked body: expected an answer of the app, got $code"
code="$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 -H 'Transfer-Encoding: chunked' \
    -H 'Content-Type: application/octet-stream' --data-binary @"$work/over-limit" "$base/smoke")"
[ "$code" = 413 ] || fail "a chunked body above 1.25 MiB: expected 413, got $code"
set +e
code="$({ printf '{"a":1}'; sleep 15; } 2>/dev/null \
    | curl --silent --output /dev/null --write-out '%{http_code}' --max-time 20 -X POST \
        -H 'Content-Type: application/json' -H 'Expect:' -T - "$base/api/v1/smoke")"
set -e
[ "$code" = 408 ] || fail "a chunked body that never ended: expected 408, got $code"
echo "ok: chunked bodies: complete, too large (413), never ended (408)"

# A body that is complete is not refused however late it ends within read_body; its length counts in bytes.
printf '{"a":"\303\244\303\266\303\274"}' >"$work/non-ascii.json"
set +e
code="$({ sleep 9.3; cat "$work/non-ascii.json"; } 2>/dev/null \
    | curl --silent --output /dev/null --write-out '%{http_code}' --max-time 20 -X POST \
        -H 'Content-Type: application/json' -H "Content-Length: $(wc -c <"$work/non-ascii.json")" \
        -H 'Transfer-Encoding:' -H 'Expect:' -T - "$base/api/v1/smoke")"
set -e
[ "$code" != 000 ] && [ "$code" != 408 ] || fail "a complete non-ASCII body after 9 s: expected an answer of the app, got $code"
echo "ok: a complete non-ASCII body after 9 s reaches the app"
