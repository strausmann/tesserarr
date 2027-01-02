---
title: Troubleshooting
description: First checks when something does not work.
---

| Symptom | Check |
| --- | --- |
| The stack does not start | Logs of the `migrate` container: a failed backup stops it before any migration. |
| `migrate` says "Waiting for the database" or "The database did not become available" | It waits up to 60 seconds per attempt for PostgreSQL, for example after a restart of the whole stack. When that is not enough, check `docker compose ps postgres` and its logs, then `docker compose up -d`. A wrong password or a missing database stops it at once with "The database cannot be used". A cause it does not know is shown with its SQLSTATE only; the reason is in `docker compose logs postgres`. |
| `/up` answers `500` | The database: host, port, user and password in [configuration](/tesserarr/install/configuration/). |
| A container stops at once with "needs TESSERARR_ROLE" | A process that belongs to the other role, for example `worker` on a satellite. |
| Every request appears to come from the proxy | `TESSERARR_TRUSTED_PROXIES` lists the proxy and the proxy sets `X-Forwarded-For`. The self-test check *Reverse proxy* warns about it ([details](/tesserarr/install/reverse-proxy/#when-the-proxy-is-not-trusted)). |
| A page says "Live disconnected" | The live connection is not there: [checks on the status page](/tesserarr/admin/status/#when-the-page-says-live-disconnected). |
| `413` on a request | The body is above 64 KiB, the limit of every address but a few (see [reverse proxy](/tesserarr/install/reverse-proxy/)). |
| `400` on every request through a proxy or a health check | The `Host` header is neither the host of `APP_URL` nor listed in `TESSERARR_TRUSTED_HOSTS` ([configuration](/tesserarr/install/configuration/)). |
| `migrate` says "the backup directory is not writable" | The backup folder belongs to another user than `10001`. The `prepare` service of [the compose template](/tesserarr/install/getting-started/) sets this. |
| `migrate` says "There is no database called tesserarr" | A database was renamed or removed by hand. The output names the databases a restore kept and the command that renames one back. |
| The log says `database "tesserarr" is not currently accepting connections` | A restore is running, or one was interrupted: [what to do](/tesserarr/admin/backups-and-upgrades/#when-a-restore-was-interrupted). |
| `migrate` says "Migration failed" | Do not repeat `up`: [when a migration fails](/tesserarr/admin/backups-and-upgrades/#when-a-migration-fails). |
| `prepare` or `migrate` stops with "empty or still CHANGE_ME" | Give the named variables a value in `.env` ([configuration](/tesserarr/install/configuration/)). If PostgreSQL already started with `CHANGE_ME`, change its password too ([how](/tesserarr/install/configuration/#change-a-password-or-a-reverb-secret)). |
| The self-test fails for *Stored secrets* or *Personal data keys* | A key in `.env` does not belong to the data: [check the keys](/tesserarr/admin/backups-and-upgrades/#check-the-keys). |
| The WebSocket answers with error `4009` or `4001` | `4009`: the page was opened under another address than `APP_URL`. `4001`: the key in the request is not `REVERB_APP_KEY`. |
| A satellite is `unhealthy` | No heartbeat was answered: `docker compose logs tesserarr-satellite` on the satellite's host ([satellite](/tesserarr/install/satellite/#health-check)). |
| The self-test fails for *Queue worker*, *Scheduler* or *Live updates* | `docker compose ps`, then `docker compose logs <service>` for `worker`, `scheduler` or `reverb`; `docker compose restart <service>` starts it again. |
| Sign-in through OpenID Connect or the header guard fails, or the provider is down | Sign in with a password or passkey. An account that has neither gets a way back with `docker compose exec web php artisan tesserarr:invite:recovery <username>` ([invitations](/tesserarr/admin/invitations/)). For the header guard the log names a reason word ([header sign-in](/tesserarr/admin/login-methods/#header-sign-in-behind-a-forward-auth-proxy)). |
| Sign-in through OpenID Connect ends on the sign-in page with "did not work", and the log says `OIDC sign-in refused` with reason `token` | The ID token was refused. Check the clocks of both hosts, the client ID and the signing algorithm. The provider also has to put the `nonce` of the request into the ID token, as OpenID Connect requires: a token without it, or with another value, is refused. |
| A sign-in through OpenID Connect or Plex says "The sign-in service is not answering right now" | The provider does not answer, or only after seconds: check it and the network path to it. To keep the rest of Tesserarr answering, only a part of the web server's threads waits for providers; further sign-ins are turned away after a short wait, until one of them is done. |

This page grows with every release.

## This took too long and was stopped

One statement of a page or API request may take 20 seconds in the database. After that the database stops it and the
answer is `503` with this message; a form goes back with it. Migrations, restore, queue workers and the scheduler have
no such limit. If it happens again and again, the database is overloaded or the machine too slow for the size of the
catalog: look at the log of the `web` container (`SQLSTATE[57014]`) and at what else the database is doing.

Behind PgBouncer the web server cannot connect at first (`unsupported startup parameter in options:
statement_timeout`, in every pool mode): add `ignore_startup_parameters = statement_timeout` to `pgbouncer.ini`; the
20-second limit then does not apply there.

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
