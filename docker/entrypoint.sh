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
        # Two queue workers (three with another queue, below), because a rescan of a folder (task 21) may run over an hour and must not hold back the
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
        # A mail that is written in the transaction of its cause goes to the `notices` connection when the configured
        # queue is not a table of the application's database (App\Mail\OutgoingMail::queueWithin): its own worker then.
        notices_pid=
        if [ "${QUEUE_CONNECTION:-database}" != database ] || [ -n "${DB_QUEUE_CONNECTION:-}" ]; then
            keep_alive php /app/artisan queue:work notices --sleep=3 --tries=3 --max-time=3600 --queue=notices &
            notices_pid=$!
        fi
        keep_alive php /app/artisan queue:work rescans --sleep=3 --tries=1 --max-time=3600 --queue=rescans &
        rescan_pid=$!
        # The container ends only after every worker has: a stop does not cut a mail or a rescan in half.
        trap 'kill "$mail_pid" "$rescan_pid" $notices_pid 2>/dev/null; wait "$mail_pid" "$rescan_pid" $notices_pid 2>/dev/null; exit 0' TERM INT
        wait
        exit 0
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
