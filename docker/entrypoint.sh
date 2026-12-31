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

# The same start check as for the web process, without the rest of the start: exit code 78 is a configuration the
# instance does not run with, and the container stops.
check_configuration() {
    php /app/artisan tesserarr:start --check || {
        [ "$?" -ne 78 ] || exit 78
    }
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
        # Exit code 78 is a configuration the instance does not run with: the container stops, as `migrate` does.
        php /app/artisan tesserarr:start || {
            status=$?
            [ "$status" -ne 78 ] || exit 78
            echo "entrypoint: tesserarr:start failed; run 'artisan tesserarr:setup-code' for the first-run code" >&2
        }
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
        check_configuration
        # Two queue workers, because a rescan of a folder (task 21) may run over an hour and must not hold back the
        # mail: one for the queue the application is configured with, one for the `rescans` connection (its own long
        # retry_after, see config/queue.php). Each is kept alive on its own: a worker that ends (--max-time, a crash)
        # starts again after a second, without waiting for the other one to finish a job.
        keep_alive() {
            while :; do
                "$@" &
                child=$!
                # On a stop: pass it on, and wait for the worker to finish its job (it ends after the current one).
                trap 'kill "$child" 2>/dev/null; wait "$child" 2>/dev/null; exit 0' TERM INT
                wait "$child" || true
                sleep 1
            done
        }
        keep_alive php /app/artisan queue:work --sleep=3 --tries=3 --max-time=3600 &
        mail_pid=$!
        keep_alive php /app/artisan queue:work rescans --sleep=3 --tries=1 --max-time=3600 --queue=rescans &
        rescan_pid=$!
        # The container ends only after both workers have: a stop does not cut a mail or a rescan in half.
        trap 'kill "$mail_pid" "$rescan_pid" 2>/dev/null; wait "$mail_pid" "$rescan_pid" 2>/dev/null; exit 0' TERM INT
        wait
        exit 0
        ;;
    scheduler)
        need scheduler central
        check_configuration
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
        if [ "$role" = central ] && [ "${1:-}" = run ]; then
            check_configuration
        fi
        exec frankenphp "$@"
        ;;
    *)
        echo "entrypoint: unknown command '$command' (web, worker, scheduler, reverb, satellite, artisan)" >&2
        exit 64
        ;;
esac
