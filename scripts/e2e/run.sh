#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Browser tests against the built image, as in CI and as in production.
#
#   docker build $(python3 scripts/base_images.py cli) -f docker/Dockerfile --target e2e -t tesserarr:e2e .
#   npm ci
#   scripts/e2e/run.sh [image] [playwright arguments …]
#
# With E2E_NEXT_IMAGE set (a second build of the same commit with another
# TESSERARR_VERSION, see CONTRIBUTING.md), a second instance of that image runs
# next to the first, on the same database and with the same APP_KEY, and the
# suite gets its address as E2E_NEXT_URL. e2e/update-notice.spec.ts sends the
# requests of an open page there: a server restarted with a new version.
#
# Starts PostgreSQL 18 and the image (stage `e2e`) on a private Docker network,
# migrates, waits for /up and runs the Playwright suite in the official
# Playwright container. The repository and its node_modules are mounted, so the
# @playwright/test of package-lock.json must match the container version.
# Reports land in playwright-report/ and test-results/. Everything started here
# is removed on exit.
set -euo pipefail

image="${1:-tesserarr:e2e}"
[ "$#" -gt 0 ] && shift

PLAYWRIGHT_IMAGE=mcr.microsoft.com/playwright:v1.65.1-noble@sha256:1507cbfc550a63a6b7396791ca4f00df17beb56342d2447b3f106c306f525579
NGINX_IMAGE=nginx:1.29-alpine@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de
POSTGRES_IMAGE=postgres:18.7-trixie@sha256:c699303802144847d238196173655dbbecf7a96aeca1565f2b02eb671a1f0b6b

# The browsers come from the container, the test runner from node_modules:
# both must be the same Playwright release, or the suite fails with a missing
# browser executable that does not name the cause.
container_version="${PLAYWRIGHT_IMAGE#*:v}"
container_version="${container_version%%-*}"
if [ ! -f node_modules/@playwright/test/package.json ]; then
    echo "e2e: node_modules/@playwright/test is missing; run npm ci first" >&2
    exit 1
fi
npm_version="$(node -p "require('./node_modules/@playwright/test/package.json').version")"
if [ "$npm_version" != "$container_version" ]; then
    echo "e2e: @playwright/test is $npm_version (package-lock.json), the container is $container_version." >&2
    echo "e2e: update PLAYWRIGHT_IMAGE in scripts/e2e/run.sh (tag and digest) to v$npm_version." >&2
    exit 1
fi

run_id="tesserarr-e2e-$$"
net="$run_id"
db="$run_id-db"
app="$run_id-app"
next_app="$run_id-next"
reverb="$run_id-reverb"
worker="$run_id-worker"
portal="$run_id-portal"
plex="$run_id-plex"
next_image="${E2E_NEXT_IMAGE:-}"

cleanup() {
    docker rm -f "$app" "$next_app" "$reverb" "$worker" "$portal" "$plex" "$db" >/dev/null 2>&1 || true
    docker network rm "$net" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# The test portal of the header sign-in (task 15, e2e/header-auth): it starts
# first, because the instance trusts the portal's address and nothing else.
header_secret="$(head -c 32 /dev/urandom | base64 | tr -d '=+/')"
docker network create "$net" >/dev/null
docker run -d --name "$portal" --network "$net" \
    -e APP_UPSTREAM="$app:8080" -e HEADER_AUTH_SECRET="$header_secret" \
    -v "$PWD/e2e/header-auth/nginx.conf":/etc/nginx/templates/default.conf.template:ro \
    "$NGINX_IMAGE" >/dev/null
# The Plex server of the media share import (task 22b, e2e/plex-stub/nginx.conf).
docker run -d --name "$plex" --network "$net" \
    -v "$PWD/e2e/plex-stub/nginx.conf":/etc/nginx/conf.d/default.conf:ro \
    "$NGINX_IMAGE" >/dev/null
portal_ip="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$net\").IPAddress}}" "$portal")"

app_env=(
    -e TESSERARR_HEADER_AUTH_SECRET="$header_secret" -e TESSERARR_HEADER_AUTH_PROXIES="$portal_ip" -e TESSERARR_HEADER_AUTH_PRESET=pangolin
    -e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
    # The keys for personal data (task 8a); the central instance does not start without them.
    -e TESSERARR_PII_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e TESSERARR_BLIND_INDEX_KEY="base64:$(head -c 32 /dev/urandom | base64)"
    -e APP_URL="http://$app:8080"
    # Passkeys need a secure context: e2e/login.spec.ts reaches the app through
    # a forward on localhost, which Chromium treats as secure (task 11).
    -e TESSERARR_PASSKEY_RP_ID=localhost -e TESSERARR_PASSKEY_ORIGINS=http://localhost:8080
    # The second instance answers to its own host name as well (TrustHosts).
    -e TESSERARR_TRUSTED_HOSTS="$next_app"
    # The live interface (task 22): Reverb as its own container; the web server forwards /app to it, the application
    # and the worker announce to it over the network. The key is public, the secret is made for this run.
    -e BROADCAST_CONNECTION=reverb -e REVERB_APP_ID=tesserarr-e2e -e REVERB_APP_KEY=tesserarr-e2e-key
    -e REVERB_APP_SECRET="$(head -c 24 /dev/urandom | base64 | tr -d '=+/')"
    -e REVERB_HOST="$reverb" -e REVERB_PORT=8081 -e REVERB_SCHEME=http -e REVERB_UPSTREAM="$reverb:8081"
    -e DB_CONNECTION=pgsql -e DB_HOST="$db" -e DB_PORT=5432
    -e DB_DATABASE=tesserarr -e DB_USERNAME=tesserarr -e DB_PASSWORD=tesserarr
)

docker run -d --name "$db" --network "$net" \
    -e POSTGRES_DB=tesserarr -e POSTGRES_USER=tesserarr -e POSTGRES_PASSWORD=tesserarr \
    "$POSTGRES_IMAGE" >/dev/null
# Over TCP: while the image initialises the database, a temporary server
# answers on the socket only and then restarts.
db_ready() { docker exec "$db" pg_isready -h 127.0.0.1 -U tesserarr -d tesserarr >/dev/null 2>&1; }
for _ in $(seq 1 60); do
    db_ready && break
    sleep 1
done
db_ready || { docker logs "$db" >&2; echo "e2e: PostgreSQL did not start" >&2; exit 1; }

docker run --rm --network "$net" "${app_env[@]}" "$image" artisan migrate --force --no-interaction
docker run -d --name "$reverb" --network "$net" "${app_env[@]}" "$image" reverb >/dev/null
# The queue worker sends what the application announced on to Reverb (the events are queued).
docker run -d --name "$worker" --network "$net" "${app_env[@]}" "$image" worker >/dev/null
docker run -d --name "$app" --network "$net" "${app_env[@]}" "$image" >/dev/null
for _ in $(seq 1 60); do
    docker exec "$reverb" curl -sf -o /dev/null http://127.0.0.1:8081/up && break
    sleep 1
done
if ! docker exec "$reverb" curl -sf -o /dev/null http://127.0.0.1:8081/up; then
    docker logs "$reverb" >&2
    echo "e2e: Reverb did not answer /up" >&2
    exit 1
fi
for _ in $(seq 1 60); do
    docker exec "$app" curl -sf -o /dev/null http://127.0.0.1:8080/up && break
    sleep 1
done
if ! docker exec "$app" curl -sf -o /dev/null http://127.0.0.1:8080/up; then
    docker logs "$app" >&2
    echo "e2e: the image did not answer /up" >&2
    exit 1
fi

next_url=""
if [ -n "$next_image" ]; then
    # Same APP_URL: the pages it renders name the address the browser uses.
    docker run -d --name "$next_app" --network "$net" "${app_env[@]}" "$next_image" >/dev/null
    for _ in $(seq 1 60); do
        docker exec "$next_app" curl -sf -o /dev/null http://127.0.0.1:8080/up && break
        sleep 1
    done
    if ! docker exec "$next_app" curl -sf -o /dev/null http://127.0.0.1:8080/up; then
        docker logs "$next_app" >&2
        echo "e2e: the second image ($next_image) did not answer /up" >&2
        exit 1
    fi
    next_url="http://$next_app:8080"
fi

status=0
docker run --rm --network "$net" --ipc=host \
    --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -e CI="${CI:-}" -e E2E_BASE_URL="http://$app:8080" -e E2E_NEXT_URL="$next_url" -e E2E_HEADER_URL="http://$portal:8081" -e E2E_HEADER_RAW_URL="http://$portal:8082" -e E2E_HEADER_PICK_URL="http://$portal:8083" -e E2E_PLEX_URL="http://$plex:32400" \
    -v "$PWD":/work -w /work \
    "$PLAYWRIGHT_IMAGE" npx playwright test "$@" || status=$?

if [ "$status" -ne 0 ]; then
    echo "e2e: application log" >&2
    docker logs --tail 200 "$app" >&2
    echo "e2e: log of Reverb and of the worker" >&2
    docker logs --tail 50 "$reverb" >&2
    docker logs --tail 50 "$worker" >&2
    if [ -n "$next_image" ]; then
        echo "e2e: log of the second image" >&2
        docker logs --tail 100 "$next_app" >&2
    fi
fi
exit "$status"
