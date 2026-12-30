#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Smoke test of `artisan tesserarr:migrate` in a built image against
# PostgreSQL 18, with the image's own pg_dump (postgresql-client-18). pg_dump
# must not be older than the server, so both majors are checked first.
#
#   scripts/smoke/migrate.sh [image]     default image: tesserarr:dev
#
#   1. an empty database: migrated without a backup, the complete state recorded
#   2. a second run: nothing pending, no backup
#   3. a pending migration: one backup pre-migrate-*.dump, mode 0600, owned by
#      UID 10001, readable by pg_restore --list
#   4. a failing upgrade: the next backup is -mid-upgrade; after tesserarr:restore
#      of the complete one the restored database carries its own state
#   5. the server ends the maintenance session, or restarts, while the real
#      pg_restore loads: the database in use is unchanged and open again
#   6. an unwritable backup directory: exit code not 0 and nothing migrated
#   7. the database starts late, or restarts while the backup is written: the
#      run waits or starts over; a wrong password fails at once
set -euo pipefail

image="${1:-tesserarr:dev}"
postgres_image='postgres:18.7-trixie@sha256:c699303802144847d238196173655dbbecf7a96aeca1565f2b02eb671a1f0b6b'
run_id="tesserarr-smoke-migrate-$$"
network="$run_id"
backups="$(mktemp -d)"

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

# The exit code is the result of the checks above; cleaning up never changes it.
# The backups belong to UID 10001 of the image, and the runner may not delete
# them (on GitHub's runners it may not), so a container running as root empties
# the directories first; only the empty directories are removed on the host.
cleanup() {
    local rc=$?
    set +e
    docker rm -f -v "$run_id-restore" "$run_id-db" >/dev/null 2>&1
    docker network rm "$network" >/dev/null 2>&1
    rm -f "${log:-/nonexistent}"
    rm -f "${probes:-/nonexistent}"/*.php
    rmdir "${probes:-/nonexistent}" 2>/dev/null
    for dir in "$backups" "${blocked:-}"; do
        if [ -z "$dir" ] || [ ! -d "$dir" ]; then
            continue
        fi
        docker run --rm --user 0 -v "$dir":/d --entrypoint sh "$image" -c 'rm -rf /d/* /d/.[!.]*' >/dev/null 2>&1
        chmod 0700 "$dir" 2>/dev/null
        rmdir "$dir" 2>/dev/null || echo "warning: could not remove $dir" >&2
    done
    exit "$rc"
}
trap cleanup EXIT

docker network create "$network" >/dev/null
docker run -d --name "$run_id-db" --network "$network" \
    -e POSTGRES_DB=tesserarr -e POSTGRES_USER=tesserarr -e POSTGRES_PASSWORD=tesserarr \
    "$postgres_image" >/dev/null
# Over TCP: the temporary server of the image's initialisation listens on the
# socket only, so a ready TCP port is the final server.
for _ in $(seq 1 60); do
    if docker exec "$run_id-db" pg_isready -h 127.0.0.1 -U tesserarr -d tesserarr >/dev/null 2>&1; then break; fi
    sleep 1
done
docker exec "$run_id-db" pg_isready -h 127.0.0.1 -U tesserarr -d tesserarr >/dev/null || fail "PostgreSQL did not start"

server_major="$(docker exec "$run_id-db" psql -U tesserarr -d tesserarr -tAc 'show server_version_num' | cut -c1-2)"
[ "$server_major" = 18 ] || fail "the database is PostgreSQL $server_major, expected 18"
dump_major="$(docker run --rm --entrypoint pg_dump "$image" --version | sed -E 's/^pg_dump \(PostgreSQL\) ([0-9]+).*/\1/')"
[ "$dump_major" = 18 ] || fail "the image's pg_dump is $dump_major, expected 18"
echo "ok: PostgreSQL 18 server, pg_dump 18 in the image"

app_key="base64:$(head -c 32 /dev/urandom | base64)"
pii_key="base64:$(head -c 32 /dev/urandom | base64)"
blind_index_key="base64:$(head -c 32 /dev/urandom | base64)"
probes="$(mktemp -d)"
chmod 0755 "$probes"
probe() { # name body-of-up
    printf '<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { %s } };\n' "$2" >"$probes/$1.php"
    chmod 0644 "$probes/$1.php"
}
probe 2099_01_01_000000_probe_one 'Illuminate\Support\Facades\DB::statement("create table smoke_one (id int)");'
probe 2099_01_02_000000_probe_broken 'throw new RuntimeException("smoke");'
probe 2099_01_03_000000_probe_three 'Illuminate\Support\Facades\DB::statement("create table smoke_three (id int)");'

# The image with the given probe migrations added to its own.
app() { # backup-dir "probe names" artisan-arguments...
    local dir="$1" name mounts=()
    for name in $2; do
        mounts+=(-v "$probes/$name.php:/app/database/migrations/$name.php:ro")
    done
    shift 2
    docker run --rm --network "$network" "${mounts[@]}" \
        -e APP_KEY="$app_key" -e TESSERARR_PII_KEY="$pii_key" -e TESSERARR_BLIND_INDEX_KEY="$blind_index_key" -e TESSERARR_ROLE=central -e DB_CONNECTION=pgsql \
        -e DB_HOST="$run_id-db" -e DB_PORT=5432 -e DB_DATABASE=tesserarr \
        -e DB_USERNAME=tesserarr -e DB_PASSWORD=tesserarr -e CACHE_STORE=array \
        -v "$dir":/var/lib/tesserarr/backups \
        "$image" artisan "$@"
}
sql() { # database statement
    docker exec "$run_id-db" psql -U tesserarr -d "$1" -v ON_ERROR_STOP=1 -tAc "$2"
}
tables() {
    sql tesserarr "select count(*) from information_schema.tables where table_schema = 'public'"
}
dumps() {
    docker run --rm -v "$backups":/b --entrypoint sh "$image" -c 'cd /b && ls pre-migrate-*.dump 2>/dev/null || true'
}
newest() {
    dumps | tail -n 1
}

# The bind mount is created by the test, so it belongs to the runner: hand it
# to the image's user as an operator would (CONTRIBUTING.md).
docker run --rm -u 0 -v "$backups":/b --entrypoint chown "$image" 10001:10001 /b

output="$(app "$backups" "" tesserarr:migrate)" || fail "tesserarr:migrate on an empty database exited with $?"
grep -q 'no backup needed' <<<"$output" || fail "an empty database was not reported"
[ "$(tables)" -gt 0 ] || fail "no table after the migration"
[ -z "$(dumps)" ] || fail "a backup of the empty database was written"
[ "$(sql tesserarr 'select count(*) from tesserarr_schema_state')" = 1 ] || fail "no complete state recorded"
echo "ok: empty database migrated without a backup"

output="$(app "$backups" "" tesserarr:migrate)" || fail "the second run exited with $?"
grep -q 'Nothing to migrate' <<<"$output" || fail "the second run did not report 'Nothing to migrate'"
[ -z "$(dumps)" ] || fail "the second run wrote a backup although nothing was pending"
echo "ok: nothing pending, no backup"

app "$backups" 2099_01_01_000000_probe_one tesserarr:migrate >/dev/null || fail "the upgrade exited with $?"
complete="$(newest)"
[ -n "$complete" ] || fail "no backup before the upgrade"
leftovers="$(docker run --rm -v "$backups":/b --entrypoint sh "$image" -c 'ls /b | grep -c "\.partial$" || true')"
[ "$leftovers" -eq 0 ] || fail "a .partial file is left in the backup directory"
docker run --rm -v "$backups":/b --entrypoint sh "$image" -c "
    set -e
    f=/b/$complete
    [ \"\$(stat -c '%a %u' \"\$f\")\" = '600 10001' ] || { echo \"mode/owner: \$(stat -c '%a %u' \"\$f\")\"; exit 1; }
    [ -s \"\$f\" ]
    pg_restore --list \"\$f\" >/dev/null
" || fail "the backup $complete is not a 0600 custom-format dump of UID 10001"
echo "ok: upgraded after a 0600 custom-format backup ($complete)"

# What the next backup holds and somebody takes away afterwards: an account, a
# token, a session. The log entry is how restore recognises the current database.
sql tesserarr "insert into audit_entries (action, actor_type, context, outcome, occurred_at) values ('user.lock', 'cli', '{}', 'done', now())" >/dev/null
sql tesserarr "insert into users (id, username, created_at) values (900, 'smokelocked', now())" >/dev/null
sql tesserarr "insert into personal_access_tokens (id, tokenable_type, tokenable_id, name, token, created_at) values (900, 'App\Models\User', 900, 'smoketoken', repeat('a', 64), now())" >/dev/null
sql tesserarr "insert into sessions (id, payload, last_activity) values ('smokesession', 'x', 0)" >/dev/null

# A failing upgrade, twice: the second backup is of a half migrated database.
failing='2099_01_01_000000_probe_one 2099_01_02_000000_probe_broken 2099_01_03_000000_probe_three'
probe 2099_01_02_000000_probe_broken 'Illuminate\Support\Facades\DB::statement("create table smoke_two (id int)");'
probe 2099_01_03_000000_probe_three 'throw new RuntimeException("smoke");'
if app "$backups" "$failing" tesserarr:migrate >/dev/null 2>&1; then fail "the broken upgrade succeeded"; fi
before_failure="$(newest)"
if app "$backups" "$failing" tesserarr:migrate >/dev/null 2>&1; then fail "the broken upgrade succeeded"; fi
grep -q -- '-mid-upgrade' <<<"$(dumps)" || fail "the retry did not mark its backup"
sql tesserarr "delete from personal_access_tokens where id = 900" >/dev/null
sql tesserarr "update users set locked_at = now() where id = 900" >/dev/null
preview="$(app "$backups" 2099_01_01_000000_probe_one tesserarr:restore "$before_failure" --dry-run)" || fail "the preview exited with $?"
grep -q 'smoketoken' <<<"$preview" || fail "the preview does not list the revoked token"
[ "$(sql tesserarr 'select count(*) from sessions')" = 1 ] || fail "the preview changed the database"
[ "$(sql postgres "select count(*) from pg_database where datname like 'tesserarr\_%\_%'")" = 0 ] || fail "the preview left a database behind"
app "$backups" 2099_01_01_000000_probe_one tesserarr:restore "$before_failure" >/dev/null || fail "tesserarr:restore exited with $?"
[ "$(sql tesserarr 'select count(*) from sessions')" = 0 ] || fail "a session survived the restore"
[ "$(sql tesserarr 'select count(*) from personal_access_tokens where id = 900')" = 0 ] || fail "a revoked token is back"
[ "$(sql tesserarr 'select count(*) from users where id = 900 and locked_at is not null')" = 1 ] || fail "a locked account is open again"
echo "ok: restore ends sessions and keeps a revoked token and a lock"
[ -z "$(sql tesserarr "select to_regclass('public.smoke_two')")" ] || fail "the restored database is not the one of the backup"
kept="$(sql tesserarr "select datname from pg_database where datname like 'tesserarr\_before\_%'")"
[ -n "$kept" ] || fail "the database as it was is gone"
[ "$(sql "$kept" "select to_regclass('public.smoke_two')")" = smoke_two ] || fail "the kept database is not the one from before"
probe 2099_01_03_000000_probe_three 'Illuminate\Support\Facades\DB::statement("create table smoke_three (id int)");'
app "$backups" "$failing" tesserarr:migrate >/dev/null || fail "the upgrade after the restore exited with $?"
case "$(dumps | grep -v -- '-mid-upgrade' | tail -n 1)" in
    "$before_failure") fail "no new backup after the restore" ;;
esac
[ "$(dumps | grep -c -- '-mid-upgrade')" = 1 ] || fail "the restored database was taken as half migrated"
echo "ok: a half upgrade is marked, and a restored database carries its own state"

# The real pg_restore is slowed down by an index whose function sleeps, so
# that the server can be interrupted while it loads.
sql tesserarr "create function smoke_slow(int) returns int language plpgsql immutable as 'begin perform pg_sleep(20); return \$1; end'" >/dev/null
sql tesserarr "create table smoke_slow_table (x int); insert into smoke_slow_table values (1); create index on smoke_slow_table (public.smoke_slow(x))" >/dev/null
probe 2099_01_04_000000_probe_four '/* nothing */'
all="$failing 2099_01_04_000000_probe_four"
app "$backups" "$all" tesserarr:migrate >/dev/null || fail "the upgrade with the slow index exited with $?"
slow="$(dumps | grep -v -- '-mid-upgrade' | tail -n 1)"

interrupted() { # label command-that-interrupts...
    local label="$1" code
    shift
    docker run -d --name "$run_id-restore" --network "$network" \
        -e APP_KEY="$app_key" -e DB_CONNECTION=pgsql -e DB_HOST="$run_id-db" -e DB_PORT=5432 -e DB_DATABASE=tesserarr \
        -e DB_USERNAME=tesserarr -e DB_PASSWORD=tesserarr -e CACHE_STORE=array \
        -v "$backups":/var/lib/tesserarr/backups \
        "$image" artisan tesserarr:restore "$slow" >/dev/null
    for _ in $(seq 1 60); do
        if [ "$(sql postgres "select count(*) from pg_stat_activity where datname like 'tesserarr\_restore\_%' and query ilike 'create index%'")" != 0 ]; then break; fi
        sleep 1
    done
    "$@" >/dev/null
    code="$(docker wait "$run_id-restore")"
    output="$(docker logs "$run_id-restore" 2>&1)"
    docker rm -v "$run_id-restore" >/dev/null
    echo "$output"
    [ "$code" != 0 ] || fail "$label: the interrupted restore reported success"
    grep -q 'unchanged and open' <<<"$output" || fail "$label: the state was not reported"
    [ "$(sql postgres "select datallowconn from pg_database where datname = 'tesserarr'")" = t ] || fail "$label: the database stayed closed"
    [ "$(sql postgres "select count(*) from pg_database where datname like 'tesserarr\_restore\_%'")" = 0 ] || fail "$label: the half loaded copy is left"
    [ "$(sql tesserarr "select to_regclass('public.smoke_slow_table')")" = smoke_slow_table ] || fail "$label: the database in use was touched"
    echo "ok: $label"
}
terminate_sessions() {
    sql postgres "select pg_terminate_backend(pid) from pg_stat_activity where datname = 'postgres' and backend_type = 'client backend' and pid <> pg_backend_pid()"
}
interrupted 'maintenance session ended while loading' terminate_sessions
interrupted 'server restarted while loading' docker restart "$run_id-db"

# A database with pending migrations and a backup directory the image cannot
# write to: the run must fail before it migrates anything.
for _ in $(seq 1 60); do
    if docker exec "$run_id-db" pg_isready -h 127.0.0.1 -U tesserarr -d tesserarr >/dev/null 2>&1; then break; fi
    sleep 1
done
probe 2099_01_05_000000_probe_five 'Illuminate\Support\Facades\DB::statement("create table smoke_five (id int)");'
blocked="$(mktemp -d)"
chmod 0555 "$blocked"
if app "$blocked" "$all 2099_01_05_000000_probe_five" tesserarr:migrate >/dev/null 2>&1; then
    fail "tesserarr:migrate succeeded without a writable backup directory"
fi
[ -z "$(sql tesserarr "select to_regclass('public.smoke_five')")" ] || fail "a migration ran although the backup failed"
echo "ok: no backup, no migration"

# All containers of a stack restarted at once, which does not keep the order of
# depends_on: the migrate step runs before the database answers.
five='2099_01_05_000000_probe_five'
six='2099_01_06_000000_probe_six'
seven='2099_01_07_000000_probe_seven'
probe "$six" 'Illuminate\Support\Facades\DB::statement("create table smoke_six (id int)");'
probe "$seven" 'Illuminate\Support\Facades\DB::statement("create table smoke_seven (id int)");'
log="$(mktemp)"
docker stop "$run_id-db" >/dev/null
app "$backups" "$all $five $six" tesserarr:migrate >"$log" 2>&1 &
migrate_pid=$!
sleep 8
docker start "$run_id-db" >/dev/null
wait "$migrate_pid" || { cat "$log"; fail "tesserarr:migrate did not wait for the database"; }
grep -q 'Waiting for the database' "$log" || { cat "$log"; fail "the waiting was not reported"; }
[ "$(sql tesserarr "select to_regclass('public.smoke_six')")" = smoke_six ] || fail "no migration after the wait"
echo "ok: waited for a database that starts late"

# The server restarts while the backup waits for a table: the dump and the
# migration lock are gone, nothing was migrated, the run starts over.
docker exec -d "$run_id-db" psql -U tesserarr -d tesserarr -c 'begin; lock table smoke_six in access exclusive mode; select pg_sleep(300)'
for _ in $(seq 1 60); do
    if [ "$(sql tesserarr "select count(*) from pg_locks where relation = 'public.smoke_six'::regclass and mode = 'AccessExclusiveLock' and granted")" != 0 ]; then break; fi
    sleep 1
done
app "$backups" "$all $five $six $seven" tesserarr:migrate >"$log" 2>&1 &
migrate_pid=$!
for _ in $(seq 1 60); do
    if [ "$(sql postgres "select count(*) from pg_stat_activity where application_name = 'pg_dump' and wait_event_type = 'Lock'")" != 0 ]; then break; fi
    sleep 1
done
docker restart "$run_id-db" >/dev/null
wait "$migrate_pid" || { cat "$log"; fail "tesserarr:migrate did not recover from a restart during the backup"; }
grep -q 'starting over' "$log" || { cat "$log"; fail "the restart during the backup was not noticed"; }
[ "$(sql tesserarr "select to_regclass('public.smoke_seven')")" = smoke_seven ] || fail "no migration after the restart"
echo "ok: started over after a restart during the backup"

# What will not fix itself ends the run at once, without connection data.
started=$SECONDS
if docker run --rm --network "$network" \
    -e APP_KEY="$app_key" -e TESSERARR_PII_KEY="$pii_key" -e TESSERARR_BLIND_INDEX_KEY="$blind_index_key" -e TESSERARR_ROLE=central \
    -e DB_CONNECTION=pgsql -e DB_HOST="$run_id-db" -e DB_DATABASE=tesserarr -e DB_USERNAME=tesserarr -e DB_PASSWORD=wrong \
    -e CACHE_STORE=array -e LOG_CHANNEL=null "$image" artisan tesserarr:migrate >"$log" 2>&1; then
    fail "tesserarr:migrate succeeded with a wrong password"
fi
[ $((SECONDS - started)) -lt 30 ] || fail "a wrong password was waited for"
grep -q 'the password was not accepted' "$log" || { cat "$log"; fail "the wrong password was not named"; }
if grep -q "$run_id-db" "$log"; then fail "the host name reached the output"; fi
echo "ok: a wrong password fails at once"
