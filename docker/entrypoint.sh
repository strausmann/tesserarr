#!/bin/sh
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Tesserarr container entrypoint.
#
#   entrypoint.sh <web|worker|scheduler|reverb|satellite|artisan …>
#
# Each process role belongs to one instance role (TESSERARR_ROLE, default
# "central"); App\Runtime\ProcessRole holds the same mapping. A process on an
# instance of the other role is refused with exit code 64 instead of starting
# half-configured.
set -eu

role="${TESSERARR_ROLE:-central}"

need() {
    if [ "$role" != "$2" ]; then
        echo "entrypoint: process role '$1' needs TESSERARR_ROLE=$2 (this instance is '$role')" >&2
        exit 64
    fi
}

serve() {
    exec frankenphp run --config /etc/frankenphp/Caddyfile
}

command="${1:-web}"
if [ "$#" -gt 0 ]; then
    shift
fi

case "$command" in
    web)
        need web central
        # Warm the sign-in and, on the first run, write the setup code to the
        # log (tesserarr:start). A failure must not keep the server down: the
        # operator can still run `artisan tesserarr:setup-code`.
        php /app/artisan tesserarr:start || echo "entrypoint: tesserarr:start failed; run 'artisan tesserarr:setup-code' for the first-run code" >&2
        serve
        ;;
    satellite)
        need satellite satellite
        # No web server and no port: the satellite only calls the central
        # instance (php artisan tesserarr:satellite:run, task 18). Its health
        # is a file the loop touches after each answered heartbeat; the image
        # HEALTHCHECK reads it.
        exec php /app/artisan tesserarr:satellite:run
        ;;
    worker)
        need worker central
        # Two queue workers, because a rescan of a folder (task 21) may run over an hour and must not hold back the
        # mail: one for the default queue, one for `rescans` (its own connection with a long retry_after, see
        # config/queue.php). If either ends, the container ends, and the orchestrator starts it again, instead of
        # leaving half of the work undone.
        php /app/artisan queue:work --sleep=3 --tries=3 --max-time=3600 --queue=default &
        mail_pid=$!
        php /app/artisan queue:work rescans --sleep=3 --tries=1 --max-time=3600 --queue=rescans &
        rescan_pid=$!
        trap 'kill "$mail_pid" "$rescan_pid" 2>/dev/null; exit 143' TERM INT
        # POSIX sh has no `wait -n`: look at both every second.
        while kill -0 "$mail_pid" 2>/dev/null && kill -0 "$rescan_pid" 2>/dev/null; do
            sleep 1
        done
        kill "$mail_pid" "$rescan_pid" 2>/dev/null || true
        wait "$mail_pid" "$rescan_pid" 2>/dev/null || true
        echo "entrypoint: a queue worker ended; stopping the container so that it is started again" >&2
        exit 1
        ;;
    scheduler)
        need scheduler central
        exec php /app/artisan schedule:work
        ;;
    reverb)
        need reverb central
        exec php /app/artisan reverb:start --host=0.0.0.0 --port="${REVERB_SERVER_PORT:-8081}"
        ;;
    artisan)
        exec php /app/artisan "$@"
        ;;
    frankenphp)
        # The image's default CMD: serve in whichever role this instance has.
        exec frankenphp "$@"
        ;;
    *)
        echo "entrypoint: unknown command '$command' (web, worker, scheduler, reverb, satellite, artisan)" >&2
        exit 64
        ;;
esac
