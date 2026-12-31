---
title: Status page
description: How the connections answered, how the page stays current, and what to do when it falls back to polling.
---

The status page (**Status** in the navigation, needs the permission `status.view`) shows how this instance is doing: the
[satellites](/tesserarr/install/satellite/) and the services ([connections](/tesserarr/admin/connections/)) with their
state, a button to test all services, the self-test, and the database backups taken before migrations. On a phone the
tables are lists of rows; every row opens its page.

## Satellites and services

| Section | What each row says |
| --- | --- |
| **Satellites** | Name, state (**Online**, **Delayed**, **Offline**, or **Waiting for first report**), when it last reported, its version and, for an account with `shares.manage`, the media shares that read through it (the others get neither the names nor a count). A satellite is delayed after 90 seconds without a sign of life and offline after 10 minutes. Someone who may manage satellites also gets the link **Open**; the page itself shows no token, no root and no job. |
| **Services** | Name and kind, the state of the last test (a shape and a word, never colour alone), the version the service reported, which satellite checked it (**Central** when the instance itself did), when it was last checked, and the link **Open** for an account that may also see connections. |

### Test all

**Test all** (**Test all services** on a phone) tests every connection one after the other, in the background. It is
for an account with the permission `connections.manage`; others do not see the button. A run ends before its next step
when the account that started it is locked or recovered, or loses that permission.

- One run at a time, from the click until it ends: the button is shut for everybody at once and a second request is
  refused (HTTP 409). The page answers the click immediately (**Starting the test …**), then says that the run waits
  for its start or how far it is (**Testing service 2 of 5 …**); the row being tested says **Testing …**, the rows that
  follow say **Pending**. The limit is 6 requests a minute, counted for this button alone (`connections.test_all`); past
  it the page says how long to wait (**Too many requests in a short time. Try again in about 40 seconds.**) next to the
  button, as a note and not as a failed start.
- Each service is one short job on the queue of the `worker` container that also sends mail, so a run does not wait
  behind a rescan of a folder that takes an hour. The start of each step is announced to open pages from the step itself
  (so the row says **Testing …** while it is being tested); the start of the run and its end go as one more short job. A
  live server that does not answer holds a worker for a second at most, and once it failed to take an announcement the
  run sends no more step announcements, so a silent server costs the run one second, not one second a step. A run whose first step has not begun after 30 minutes, or
  whose last step is older than 3 minutes, is given up **if its next step is no longer in the queue**: a step that waits
  behind a large mail dispatch is waited for, for 50 minutes at most. The page then says **The test did not start.
  Start it again.** or **The test was stopped: 2 of 5 services are tested.**, and the button is free. A new request also
  clears a run that was given up.
- A service that cannot be tested does not stop the others; its row shows the failure like after a single test.
- Every test is stored and audited like a single test (`connection.test`); the request that starts the run is one more
  audit entry (**Test of all services started**) with the number of services.

## Live updates

The start page and the status page follow changes without a reload. When a connection test changes a state, a satellite reports in after being
silent, goes silent, or finishes a job, the central instance announces it, and an open page asks the server for the rows
it shows.

Next to the title (on a phone in the top bar, in short: **Live**, **Connecting …**, **Disconnected**) the page says how it stays current. When the last update fails (no network, a server error), the page keeps what it shows and says so, with the time of that data, until an update succeeds:

| Indicator | Meaning |
| --- | --- |
| **Live** | The page holds a connection to the WebSocket server (Reverb). A change shows within a second or two. A heartbeat that changes no state moves "last seen" and the version; the page asks for those once a minute. |
| **Connecting …** | The first connection is being made. |
| **Live disconnected** | There is no connection, or the instance has no Reverb set up. The page asks the server every 30 seconds. When the connection is back, the page fetches once what it missed. |

What is announced between the server reading a page and the page subscribing to its channel would otherwise be lost
until the next message or the once-a-minute request. The server therefore counts its announcements: the page is read
with the count, and the answer to the subscription (the channel authorisation) carries the count again. Only when the two
differ the page asks once. Usually they are equal, and the page makes no extra request.

Only ids and states travel over the socket, never an address, a folder name, a path or a key. Each page reads its rows
from the server again, so what it shows is what the server lists for the signed-in account.

The channels are private. `private-status` needs `status.view` (it carries changes of connections, of satellites and the steps of "Test all"), `private-satellites` needs `satellites.manage`; the
instance checks the signed-in session on every subscription. A satellite never talks to the WebSocket server: it calls
the API, and the central instance announces the result.

## When the page says "Live disconnected"

| Check | Why |
| --- | --- |
| A `reverb` container runs and `REVERB_APP_KEY` and `REVERB_APP_SECRET` are set | Without the key the page gets no live configuration. See [configuration](/tesserarr/install/configuration/#live-updates-reverb). |
| The `web` container reaches `reverb:8081`, or `REVERB_UPSTREAM` names the address | The web server forwards `/app` there. |
| `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in the `web` and `worker` containers name the `reverb` container | The application announces to Reverb over the network of the stack. |
| A `worker` container runs | The announcements are queued; the worker sends them on. |
| `APP_URL` (or `REVERB_ALLOWED_ORIGINS`) names the address the page is opened at | Reverb accepts a socket only from this origin: scheme, host and port. |

The page keeps working without the socket; only the delay grows.

## The start page

The start page (**Home**) shows three sections, each only to an account that may see it; the server decides, and a
section the account may not see is not sent at all, so no name and no count of it leaves the server.

| Section | Needs | Shows |
| --- | --- | --- |
| **Health** | `status.view` | The satellites and the connections with their state, live like the status page. On a phone: counts (online, delayed, offline; OK, failed, not yet tested), below them how many satellites have not reported yet (they are in none of the counts), and the failed connections by name, three at most and then **and n more** with the link to the status page. |
| **Open invitations** | `users.view` and (`invitations.create` or `invitations.revoke`) | The five newest open invitations with who made them, how long they last and how they were made, and the number of the rest, with the link to the users page. The same rule as the list on the users page: notes, recipients and creators are seen by exactly those who may see that list (`users.view` and one of the two invitation permissions). That is about these lists: the [audit log](/tesserarr/admin/audit-log/) names the accounts involved in issuing and revoking an invitation to whoever holds `audit.view`. Without the permission the section is not sent at all. |
| **Recently in the log** | `audit.view` | The five newest entries, worded like the [audit log](/tesserarr/admin/audit-log/), without any detail of the entry. Link to the whole log. |

A section with nothing to show says what is missing instead of staying empty. An account with none of these permissions
sees a note that there is nothing to show for its role.

## Self-test

The page **Self-test** (linked from the status page, same permission `status.view`) runs the checks of
`artisan tesserarr:selftest` and shows each with a state, a word (**In order**, **Warning**, **Failed**) and what was
found. **Check again** asks the server once more. Looking changes nothing.

| Check | In order when | Fails or warns when |
| --- | --- | --- |
| Database | a trivial query is answered | it is not: check that the database runs and `DB_*` names it |
| Migrations | every migration of this release has run | some are pending: run `artisan tesserarr:migrate` |
| Queue worker | a worker looped in the last two minutes | none did (fails); the queue is `sync`, so there is no worker to ask (warns); a mail delivery stopped for good in the last 7 days, with its number and reasons (warns, see [Mail](/tesserarr/admin/mail/#where-you-see-a-mail-that-was-stopped)) |
| Scheduler | it ran in the last two minutes | it did not, or never reported (fails) |
| Live updates (Reverb) | the WebSocket server answers on `REVERB_HOST` and `REVERB_PORT` | it does not (fails); no `REVERB_APP_KEY` or `REVERB_HOST` is set, so the pages poll (warns) |
| Storage directories | `storage/app`, `storage/framework`, `storage/logs` and `bootstrap/cache` can be written | one cannot (fails) |
| App key | `APP_KEY` is set and fits the cipher | it is missing or has the wrong length (fails) |
| Stored secrets | `APP_KEY` (or one of `APP_PREVIOUS_KEYS`) opens every secret stored with it: keys of connections, client secrets of sign-in providers, second factors; with nothing stored it says that there is nothing to check | one cannot be decrypted (fails, and names the column), see [without the keys](/tesserarr/admin/backups-and-upgrades/#without-the-keys) |
| Personal data keys | `TESSERARR_PII_KEY` opens every stored address, PGP key, note and mail account value, and the blind index key finds the stored addresses; with nothing stored it says so | a value cannot be decrypted or an address is not found (fails, and names the column), or the keys are refused |
| Passkey host | the relying-party id is the host of `APP_URL` or a parent domain of it, and so is the host of every allowed origin | it is not: passkeys then do not work (fails); `APP_URL` is not https (warns) |
| Reverse proxy | no sign of a proxy that is not trusted | requests keep arriving with `X-Forwarded-For` from a private address that `TESSERARR_TRUSTED_PROXIES` does not name (warns): see [reverse proxy](/tesserarr/install/reverse-proxy/#when-the-proxy-is-not-trusted) |
| HTTPS | no request for the host of an https `APP_URL` arrived as http in the last 15 minutes | one did (warns): the proxy does not say that the visitor uses https and is not trusted to, or somebody opens the page over http, see [the session cookie](/tesserarr/install/configuration/#the-session-cookie) |
| HSTS | `TESSERARR_HSTS_MAX_AGE` is not set, empty, or a whole number of seconds | it is something else (`300s`, `-5`, a word): then no `Strict-Transport-Security` is sent, although a value is set (warns), see [Security headers](/tesserarr/install/security-headers/) |
| Sign-in timebox | `TESSERARR_SIGN_IN_TIMEBOX_MS` is longer than one password hash on this machine plus 50 ms | it is not: a failed sign-in can then be told from a wrong password by its time (warns) |

The result of a run is **Failed** when any check failed, **Warning** when only warnings remain, **In order** otherwise.
The worker and the scheduler leave a mark in the cache (the scheduler every minute, a worker whenever it loops, at most
every 30 seconds); a mark older than 120 seconds counts as gone. The page and the answers carry no address, path or key.

### On the console

```bash
docker compose run --rm --no-deps web artisan tesserarr:selftest          # a table; exit 0 unless a check failed
docker compose run --rm --no-deps web artisan tesserarr:selftest --json    # one JSON object for scripts
```

A warning does not change the exit code; a failure makes it 1. `tesserarr:health --role=<web|worker|scheduler|reverb>`
prints `ok` or `fail: <checks>` for the checks that role stands or falls with, and is meant as the health check of a
container:

```yaml
healthcheck:
    test: ['CMD', 'php', '/app/artisan', 'tesserarr:health', '--role=worker']
    interval: 30s
```

The audit log of the console is on the [audit page](/tesserarr/admin/audit-log/): every command that changes something
writes an entry with the origin *CLI*.

## Watch the instance

Tesserarr sends no alarm about itself. Two checks from outside cover it:

| What | How | Alarm when |
| --- | --- | --- |
| The web interface | your monitoring (Uptime Kuma, for example) requests `https://media.example.org/up` every minute | the answer is not `200` with `ok` |
| Database, worker, scheduler, Reverb, keys | `docker compose exec -T web php artisan tesserarr:selftest --json` from cron | the exit code is not 0 |
| Connections (Sonarr, Radarr, Prowlarr, Plex, Syncthing) | `docker compose exec -T web php artisan tesserarr:connection:test --all` from cron | the exit code is not 0 |
| Satellites | your monitoring watches the health of the satellite's container ([satellite](/tesserarr/install/satellite/#health-check)) | it is `unhealthy` |
| Mail delivery | `docker compose exec -T web php artisan tesserarr:selftest --json`, check `worker` | its state is `warn`: a mail was stopped for good. A warning leaves the exit code at 0 |
| Sign-in provider (OpenID Connect, header guard) | your monitoring requests the provider itself; Tesserarr does not check it | the provider does not answer |
| Your own [backups](/tesserarr/admin/backups-and-upgrades/#make-a-backup) | `find /srv/backups -name '*.dump' -mtime -1 -size +0` | it prints nothing |

For example, a crontab line that writes a line to the system log when something fails:

```text
*/10 * * * * cd /opt/tesserarr && docker compose exec -T web php artisan tesserarr:selftest --json > /dev/null || logger -p user.err "tesserarr selftest failed"
```

The stack's containers also have health checks: `docker compose ps` shows each service as `healthy`.

```bash
docker compose ps --format "table {{.Service}}\t{{.Status}}"
```

```text
SERVICE     STATUS
postgres    Up 2 days (healthy)
reverb      Up 2 days (healthy)
scheduler   Up 2 days (healthy)
web         Up 2 days (healthy)
worker      Up 2 days (healthy)
```

A container that is `unhealthy` is not restarted by itself; read `docker compose logs <service>`.

## Check it

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    database       The database answers.
OK    migrations     Every migration of this release has run.
...
Result: ok
```
