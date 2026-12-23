---
title: Status page
description: How the connections answered, how the page stays current, and what to do when it falls back to polling.
---

The status page (**Status** in the navigation, needs the permission `status.view`) lists every
[connection](/tesserarr/admin/connections/) with the answer of its last test, and the database backups taken before
migrations. The [satellites page](/tesserarr/install/satellite/) lists the satellites and their jobs.

## Live updates

Both pages follow changes without a reload. When a connection test changes a state, a satellite reports in after being
silent, goes silent, or finishes a job, the central instance announces it, and an open page asks the server for the rows
it shows.

Next to the title the page says how it stays current:

| Indicator | Meaning |
| --- | --- |
| **Live** | The page holds a connection to the WebSocket server (Reverb). A change shows within a second or two. A heartbeat that changes no state moves "last seen" and the version; the page asks for those once a minute. |
| **Connecting …** | The first connection is being made. |
| **Refreshing every 15 seconds** | There is no connection, or the instance has no Reverb set up. The page asks the server every 15 seconds. When the connection is back, the page fetches once what it missed. |

Only ids and states travel over the socket, never an address, a folder name, a path or a key. Each page reads its rows
from the server again, so what it shows is what the server lists for the signed-in account.

The channels are private. `private-status` needs `status.view`, `private-satellites` needs `satellites.manage`; the
instance checks the signed-in session on every subscription. A satellite never talks to the WebSocket server: it calls
the API, and the central instance announces the result.

## When the page says "Refreshing every 15 seconds"

| Check | Why |
| --- | --- |
| A `reverb` container runs and `REVERB_APP_KEY` and `REVERB_APP_SECRET` are set | Without the key the page gets no live configuration. See [configuration](/tesserarr/install/configuration/#live-updates-reverb). |
| The `web` container reaches `reverb:8081`, or `REVERB_UPSTREAM` names the address | The web server forwards `/app` there. |
| `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in the `web` and `worker` containers name the `reverb` container | The application announces to Reverb over the network of the stack. |
| A `worker` container runs | The announcements are queued; the worker sends them on. |
| `APP_URL` (or `REVERB_ALLOWED_ORIGINS`) names the address the page is opened at | Reverb accepts a socket only from these hosts. |

The page keeps working without the socket; only the delay grows.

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
| Passkey host | the relying-party id is the host of `APP_URL` or a parent domain of it, and so is the host of every allowed origin | it is not: passkeys then do not work (fails); `APP_URL` is not https (warns) |
| Reverse proxy | no sign of a proxy that is not trusted | requests keep arriving with `X-Forwarded-For` from a private address that `TESSERARR_TRUSTED_PROXIES` does not name (warns): see [reverse proxy](/tesserarr/install/reverse-proxy/#when-the-proxy-is-not-trusted) |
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
