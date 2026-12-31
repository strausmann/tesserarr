#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Smoke test of the runtime settings of a built image.
#
#   scripts/smoke/runtime.sh [image]     default image: tesserarr:dev
#
#   1. zend.exception_ignore_args is on (no arguments in stack traces)
#   2. the satellite role boots without a database (artisan about, exit 0)
#   3. the process runs as UID 10001
#   4. code is read-only for that user, bootstrap/cache/ included; only storage/
#      is writable, and no file carries a setuid or setgid bit
#   5. the routes of the browser tests are absent: no marker, no route file,
#      no controller in the class map, and every route of routes/testing.php
#      answers 404 even with APP_ENV=testing and TESSERARR_E2E_LOGIN=true
#   6. the proxy forwards /app/<app key> to Reverb and nothing else: encoded
#      dots and slashes, extra segments and Reverb's own API answer 404
set -euo pipefail

image="${1:-tesserarr:dev}"

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

value="$(docker run --rm --entrypoint php "$image" -r 'echo ini_get("zend.exception_ignore_args");')"
[ "$value" = 1 ] || fail "zend.exception_ignore_args is '$value', expected 1"
echo "ok: zend.exception_ignore_args = 1"

docker run --rm -e TESSERARR_ROLE=satellite "$image" artisan about >/dev/null \
    || fail "artisan about in the satellite role exited with $?"
echo "ok: satellite role boots (artisan about)"

uid="$(docker run --rm --entrypoint id "$image" -u)"
[ "$uid" = 10001 ] || fail "runs as UID $uid, expected 10001"
echo "ok: runs as UID 10001"

docker run --rm --entrypoint sh "$image" -c '
    for path in /app /app/app /app/vendor /app/config /app/public /app/public/build /app/bootstrap /app/bootstrap/cache /app/bootstrap/cache/*.php /app/artisan; do
        if [ -w "$path" ]; then echo "writable: $path"; exit 1; fi
    done
    if [ -n "$(find /app -path /app/storage -prune -o -user tesserarr -print -quit)" ]; then
        echo "owned by tesserarr outside storage/"; exit 1
    fi
    for path in /app/storage/logs /app/storage/framework/views; do
        if [ ! -w "$path" ]; then echo "not writable: $path"; exit 1; fi
    done
    for name in packages services; do
        if [ ! -s "/app/bootstrap/cache/$name.php" ]; then echo "missing: bootstrap/cache/$name.php"; exit 1; fi
    done
' || fail "file ownership: application code must be read-only for the runtime user"
echo "ok: code read-only, only storage/ writable"

privileged="$(docker run --rm --user 0 --entrypoint find "$image" / -xdev -type f -perm /6000)"
[ -z "$privileged" ] || fail "setuid or setgid files in the image: $privileged"
echo "ok: no setuid or setgid file"

docker run --rm --entrypoint sh "$image" -c '
    for path in /app/.e2e-image /app/routes/testing.php /app/app/Testing; do
        if [ -e "$path" ]; then echo "present: $path"; exit 1; fi
    done
    if grep -qE "App.{1,2}Testing" /app/vendor/composer/autoload_classmap.php; then
        echo "the class map lists a class of App\\Testing"; exit 1
    fi
' || fail "the routes of the browser tests are part of the image"
echo "ok: no e2e marker, route file or controller in the image"

# The settings an operator could set by mistake (TESSERARR_E2E_LOGIN switched
# the route on in an earlier design). No database is needed: an unregistered
# route answers 404 before anything touches it.
web="tesserarr-smoke-$$"
docker run -d --name "$web" -e APP_ENV=testing -e TESSERARR_E2E_LOGIN=true \
    -e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" \
    -e TESSERARR_PII_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e TESSERARR_BLIND_INDEX_KEY="base64:$(head -c 32 /dev/urandom | base64)" "$image" >/dev/null
trap 'docker rm -f "$web" >/dev/null 2>&1 || true' EXIT
# Every route of routes/testing.php, read from the repository (the file is not in
# the image), with a valid value in place of each {parameter} (an invalid one would
# answer 404 from a registered route and prove nothing): a new route is checked
# without anybody having to add it here.
routes="$(grep -oE "_testing/[A-Za-z0-9_{}/.-]+" "$(dirname "$0")/../../routes/testing.php" | sed -E -e 's/\{role\}/operator/g' -e 's/\{kind\}/access/g' -e 's/\{[A-Za-z_]+\}/probe/g')"
[ -n "$routes" ] || fail "no _testing route found in routes/testing.php"
for route in $routes; do
    status=000
    for _ in $(seq 1 30); do
        status="$(docker exec "$web" curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080/$route" || true)"
        [ "$status" != 000 ] && break
        sleep 1
    done
    [ "$status" = 404 ] || fail "/$route answered $status with APP_ENV=testing, expected 404"
    echo "ok: /$route answers 404 with APP_ENV=testing and TESSERARR_E2E_LOGIN=true"
done

# No Reverb runs here, so a request the proxy forwards answers 502.
status="$(docker exec "$web" curl -s -o /dev/null -w '%{http_code}' --path-as-is 'http://127.0.0.1:8080/app/smoke-key?protocol=7')"
[ "$status" = 502 ] || fail "/app/<key> answered $status, expected 502 (forwarded to Reverb, which does not run here)"
echo "ok: /app/<key> is forwarded to Reverb"
status="$(docker exec "$web" curl -s -o /dev/null -w '%{http_code}' --path-as-is 'http://127.0.0.1:8080/app/smoke+key=')"
[ "$status" = 502 ] || fail "a key with + and = answered $status, expected 502"
# Below /app as the server reads the path: refused by the proxy itself.
for path in /app /app/ /app/key/extra /app//key /app/key%2e /%61pp/key /app/key%2F..%2Fapps /x/..%2Fapp%2Fkey; do
    status="$(docker exec "$web" curl -s -o /dev/null -w '%{http_code}' --path-as-is "http://127.0.0.1:8080$path")"
    [ "$status" = 404 ] || fail "$path answered $status, expected 404"
    echo "ok: $path answers 404"
done
# Read as a path outside /app, so PHP answers it: whatever it says, not Reverb (502 here).
for path in /app/..%2Fapps%2F1%2Fevents /app/%2e%2e/apps/1/events /app/key/../../apps/1/events /apps/1/events; do
    status="$(docker exec "$web" curl -s -o /dev/null -w '%{http_code}' --path-as-is "http://127.0.0.1:8080$path")"
    [ "$status" != 502 ] || fail "$path was forwarded to Reverb"
    echo "ok: $path is not forwarded ($status)"
done
