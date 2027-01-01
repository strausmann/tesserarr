---
title: Configuration
description: Every environment variable of Tesserarr, its default and what it does.
---

Tesserarr reads its configuration from the environment. Settings that belong in the web interface (sign-in methods,
the MFA rule, mail, and the [general settings](/tesserarr/admin/settings/) such as name, language and time zone) are set
there, not here. Each release adds the variables of its features to this page.

## Required

| Variable | Meaning |
| --- | --- |
| `APP_KEY` | Key for sessions and encrypted values. Generate it once with `artisan key:generate --show` and keep it: without it, encrypted values cannot be read again. The recovery codes of the second factor are keyed with it too: to change it, put the old key into `APP_PREVIOUS_KEYS` (comma-separated), or every recovery code stops working. The old key may leave `APP_PREVIOUS_KEYS` only once nothing depends on it: see [when an old key may leave](/tesserarr/admin/mfa-and-recovery/#when-an-old-key-may-leave-app_previous_keys). Secret. |
| `APP_URL` | The address the web interface is opened at, for example `https://media.example.org`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The PostgreSQL 18 database of the central instance. `DB_PASSWORD` is secret. `migrate` and `restore` also connect to the `postgres` maintenance database with it. |
| `TESSERARR_PII_KEY` | Key for personal data (the e-mail addresses and PGP keys): 32 bytes, raw or as `base64:` followed by 32 bytes in Base64, for example from `echo "base64:$(openssl rand -base64 32)"`. Must differ from `APP_KEY`; the central instance does not start without it. Secret. See [Personal data](/tesserarr/admin/privacy/). |
| `TESSERARR_BLIND_INDEX_KEY` | Key of the blind index by which an address is found: at least 32 bytes, generated like `TESSERARR_PII_KEY` but a different value. Changing it needs `tesserarr:pii:rotate`. Secret. |

## Changing the keys for personal data

| Variable | Default | Meaning |
| --- | --- | --- |
| `TESSERARR_PII_PREVIOUS_KEYS` | empty | Old values of `TESSERARR_PII_KEY`, comma-separated, still used to read until `tesserarr:pii:rotate` rewrote everything. Secret. |
| `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` | empty | The old `TESSERARR_BLIND_INDEX_KEY`; while it is set, `tesserarr:pii:rotate` computes the blind index again. Secret. |

## Live updates (Reverb)

| Variable | Default | Meaning |
| --- | --- | --- |
| `BROADCAST_CONNECTION` | `reverb` in the stack, `null` otherwise | `reverb` switches the live updates on; `null` leaves them off and the pages poll every 30 seconds. |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | empty | The app of the WebSocket server. Generate the key and the secret once, for example `openssl rand -hex 16` each. The key is public: the page gets it to open the socket. The secret signs the calls of the application to Reverb and never reaches a browser. The key is part of an address: only letters, digits, `.`, `_`, `~`, `+`, `=` and `-` (not `.` first) are forwarded, so no `openssl rand -base64`; the self-test reports any other. Secret: `REVERB_APP_SECRET`. |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `localhost`, `8081`, `http` in `.env.example` | Where the application and the worker reach Reverb, normally the `reverb` container: `reverb`, `8081`, `http`. |
| `REVERB_SERVER_PORT` | `8081` | The port the `reverb` container listens on. |
| `REVERB_UPSTREAM` | `reverb:8081` | Set on the `web` container: where the web server forwards `/app`. |
| `REVERB_ALLOWED_ORIGINS` | the origin of `APP_URL` | Whose pages may open a socket, comma-separated. An entry with `://` is an origin and has to match scheme, host and port (`https://media.example.org`); a bare host name or pattern (`*.example.org`) allows every scheme and port; `*` allows every page. A socket without an `Origin` is refused. |
| `REVERB_APP_MAX_CONNECTIONS` | `500` | Open sockets the server accepts at once, over all pages and tabs; a page beyond that polls. |
| `REVERB_APP_RATE_LIMITING_ENABLED`, `REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS` | `true`, `120` | How many messages one socket may send in 60 seconds; a page sends its subscriptions and a keep-alive now and then. |
| `REVERB_APP_PING_INTERVAL` | `5` | Seconds of silence after which a socket is pinged at the next round (every 60 s); one that has not answered by the round after is closed, so a dead socket is gone after about two minutes. |

The connection limit counts every socket, not per account or address. Somebody who has signed in once knows the app key
and can hold all of them with sockets that answer the pings. The other pages then poll: updates arrive later, nothing is
lost. Restarting the `reverb` container closes all sockets; after removing an account you distrust, also set new values
for `REVERB_APP_KEY` and `REVERB_APP_SECRET` and restart the containers.

The `reverb` container reads the database: before it accepts a subscription it checks that the account may still have the
channel. Give it the same database settings as the `web` container. It needs nothing else of the secrets: `deploy/compose.yaml`
gives it `DB_PASSWORD`, `APP_URL` and the `REVERB_*` values only, not `APP_KEY` and not the keys of the personal data.
If you added a variable for Reverb to `.env` that the compose file does not list, add it under `reverb` in a
`compose.override.yaml`.

## Passwords

| Variable | Default | Meaning |
| --- | --- | --- |
| `TESSERARR_PASSWORD_BREACH_CHECK` | `true` | A new password is checked against known data breaches. The instance sends the first five characters of the SHA-1 hash of the password to `api.pwnedpasswords.com` and compares the answer itself; the password and the whole hash never leave it. When the service does not answer within five seconds, the password is accepted. `false` sends nothing; the other password rules stay. |

## Mail

| Variable | Default | Meaning |
| --- | --- | --- |
| `MAIL_MAILER` | `tesserarr` | The mailer. `tesserarr` sends over the account set up on the mail settings page ([Mail](/tesserarr/admin/mail/)). In an emergency `smtp` takes the `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS` variables of Laravel, `jmap` the four `TESSERARR_JMAP_*` variables below. The `log` mailer, which writes messages with their addresses into the log, exists only with `APP_ENV=local`. Without a mailer that can send, no account address can be entered. There is no other value: with `failover`, `sendmail` or anything else the web container, `tesserarr:migrate`, the scheduler and the worker do not start (exit code 78 at the start and the migration), and `MAIL_URL`, if you set it, must start with `smtp://`. An empty value means `tesserarr`. |
| `TESSERARR_JMAP_SESSION_URL` | empty | Only with `MAIL_MAILER=jmap`: the JMAP session resource, https, for example `https://mail.example.org/.well-known/jmap`. |
| `TESSERARR_JMAP_TOKEN` | empty | Only with `MAIL_MAILER=jmap`: a bearer token of the sending account. Secret. |
| `TESSERARR_JMAP_USERNAME`, `TESSERARR_JMAP_PASSWORD` | empty | Only with `MAIL_MAILER=jmap` and no token: user name and app password (HTTP Basic). The password is secret. |

## Roles and network

| Variable | Default | Meaning |
| --- | --- | --- |
| `TESSERARR_ROLE` | `central` | `central` or `satellite`. Any other value stops the start. |
| `TESSERARR_CENTRAL_URL`, `TESSERARR_SATELLITE_TOKEN_FILE`, `TESSERARR_SATELLITE_TOKEN`, `TESSERARR_CENTRAL_CA_FILE`, `TESSERARR_SATELLITE_ROOTS`, `TESSERARR_SATELLITE_SYNCTHING_URL`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY` | empty | Only with `TESSERARR_ROLE=satellite`: where the satellite calls, how it signs in, the CA of the central instance and the folders it may read. Described on [Satellite](/tesserarr/install/satellite/#settings-of-the-satellite). |
| `TESSERARR_TRUSTED_PROXIES` | empty | Reverse proxies whose `X-Forwarded-For` header is trusted, comma-separated addresses or ranges, for example `192.0.2.10`. Empty trusts none. |
| `TESSERARR_HSTS_MAX_AGE` | empty (off) | Seconds a browser remembers to use only https for this host name, on every port and service under it (`Strict-Transport-Security`). Empty sends nothing; only a whole number of seconds counts (`300`, not `300s` or `-5`): anything else sends nothing too, and the self-test and the log say so. A number is sent only when the request is recognised as https; `0` sends `max-age=0` and so withdraws what a browser remembers. Start short, see [Security headers](/tesserarr/install/security-headers/#hsts-off-until-you-switch-it-on). |
| `SESSION_DRIVER` | `database` | Sessions are kept in the database. There is no other value: with anything else the web container, `tesserarr:migrate`, the scheduler and the worker do not start (exit code 78 at the start and the migration); `array` exists only with `APP_ENV=local`. Leave it unset. |
| `SESSION_ENCRYPT` | `true` | Sessions are stored encrypted with `APP_KEY`. Switching it on for an existing installation signs everybody out once (the old sessions cannot be read). |
| `SESSION_SECURE_COOKIE` | from `APP_URL` | Whether cookies are sent over https only. Unset or empty: yes when `APP_URL` is https, also behind a proxy that is not trusted. Set it only to override that. See [the session cookie](#the-session-cookie). |
| `TESSERARR_PASSKEY_RP_ID` | the host of `APP_URL` | The host passkeys are bound to (the WebAuthn relying party). Passkeys work only on this host and its subdomains; opened under another address (an IP, a second domain), the page says where they work. Changing it later makes the passkeys made so far unusable. |
| `TESSERARR_PASSKEY_ORIGINS` | empty | More origins a passkey ceremony may come from besides `APP_URL`, comma-separated, for example `https://tesserarr.example.org:8443`. Each must belong to `TESSERARR_PASSKEY_RP_ID`. |
| `PASSKEYS_USER_HANDLE_SECRET` | `APP_KEY` | Key of the user handle a passkey stores (an HMAC of the account's key). Existing passkeys keep working after a change: they are checked against the handle stored with them, and only passkeys made afterwards use the new key. Secret. |
| `TESSERARR_SIGN_IN_TIMEBOX_MS` | `750` | Minimum time of a failed password sign-in, in milliseconds, so the answer time does not tell an unknown name from a wrong password. Keep it above the time of one password hash at your `BCRYPT_ROUNDS` (the nightly timing test checks 1.25 times that). |
| `TESSERARR_OIDC_PRIVATE_HOSTS` | empty | Host names of OpenID Connect providers on your own network, comma-separated, for example `auth.home.example`. Tesserarr fetches discovery, keys and tokens itself and otherwise connects only to public addresses over https; a listed host may resolve to a private one. Host names only, never addresses or ranges ([sign-in methods](/tesserarr/admin/login-methods/#openid-connect)). |
| `TESSERARR_HEADER_AUTH_PRESET` | `pangolin` | Which guard sends the identity headers: `authelia`, `authentik`, `oauth2-proxy`, `pangolin`, `tinyauth` or `traefik-forward-auth` ([header sign-in](/tesserarr/admin/login-methods/#header-sign-in-behind-a-forward-auth-proxy)). |
| `TESSERARR_HEADER_AUTH_PROXIES` | empty | Addresses or networks of the guard, comma-separated. Only a connection from one of them may use the header sign-in; empty trusts nobody. |
| `TESSERARR_HEADER_AUTH_SECRET` | empty | The secret the guard adds to every request it forwards, 32 bytes or more. Tesserarr does not start with a shorter one; without one the header sign-in cannot be switched on. |
| `TESSERARR_HEADER_AUTH_SECRET_HEADER` | `X-Tesserarr-Header-Auth` | The header that carries the secret. |
| `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`, `_NAME`, `_EMAIL` | the preset's | Override one header name of the preset. |
| `TESSERARR_SHARE_ROOTS` | empty | Folders a media share may lie in, comma-separated full paths. Empty allows every folder that is not closed for shares anyway (system folders and the folders of Tesserarr itself). With a list, a share outside it is refused, in the form by hand and in the import from Plex. A list without one valid path allows nothing. |
| `TESSERARR_TRUSTED_HOSTS` | empty | Host names the instance answers to besides the host of `APP_URL`, comma-separated. Requests with any other `Host` header are refused; `localhost` and `127.0.0.1` stay allowed for the health check inside the container. A health check that calls the container by its name, for example the target health check of Pangolin (`healthcheck.hostname`), sends that name as `Host`: put it here (for a container `tesserarr`: `TESSERARR_TRUSTED_HOSTS=tesserarr`), or the check gets 400. Links in mails are always built from `APP_URL`. |

### The session cookie

With an `APP_URL` that starts with `https://`, the session cookie is `Secure` and its name starts with `__Host-`
(only that exact host, over https, can set it). The cookie of "remember me" gets the same prefix. With `SESSION_DOMAIN`
set or another `SESSION_PATH` the prefix is left out. With an `http://` `APP_URL` nothing changes and the installation works as before.

- **After the update that brought this, everybody on an https installation signs in once more**, also who had chosen
  "remember me": both cookies have new names. A cookie of the former name is not accepted any more and is removed.
- Such an installation has to be opened over https. A browser does not send a `Secure` cookie over http, so signing in
  there fails. When a request for the host of `APP_URL` arrives as http, the [self-test](/tesserarr/admin/status/#self-test)
  warns: usually a proxy that is not in `TESSERARR_TRUSTED_PROXIES`, see [reverse proxy](/tesserarr/install/reverse-proxy/).

The API allows no calls from pages of another origin (no CORS headers).

## Backups and logs

| Variable | Default | Meaning |
| --- | --- | --- |
| `TESSERARR_BACKUP_DIR` | `/var/lib/tesserarr/backups` | Where `tesserarr:migrate` writes the `pg_dump` backup before it migrates. Mount a volume here. |
| `TESSERARR_BACKUP_KEEP` | `5` | How many backups to keep, 1 to 50. The setting *Backups to keep* of the interface; the variable overrides it, for emergencies only. |
| `TESSERARR_PG_DUMP` | `pg_dump` | The `pg_dump` program used for the backup. |
| `TESSERARR_ACCESS_LOG` | `php://stdout` | Where the access log goes (combined format). |

## Emergency overrides of the general settings

These variables override the [general settings](/tesserarr/admin/settings/) of the interface. Leave them unset in normal
operation: a variable that is set locks its field in the interface.

| Variable | Overrides |
| --- | --- |
| `TESSERARR_DISPLAY_NAME` | Display name |
| `TESSERARR_DEFAULT_LOCALE` | Default language, `de` or `en` |
| `TZ` | Time zone, an IANA name |
| `TESSERARR_PAGE_SIZE` | List size, `25`, `50` or `100` |
| `TESSERARR_THEME_DEFAULT` | Default theme, `system`, `light` or `dark` |
| `TESSERARR_INVITATION_DAYS` | Validity of new invitations, 1 to 90 |
| `TESSERARR_AUDIT_RETENTION_DAYS` | Audit log retention, 30 to 3650; invalid: the daily prune deletes nothing |

## Updates

| Variable | Default | Meaning |
| --- | --- | --- |
| `TESSERARR_RELEASE_CHECK` | `false` | Opt-in. `true`: the central instance asks the GitHub releases of Tesserarr every six hours whether a newer release exists, with only the user agent `Tesserarr`, and shows it to the operator under "About". `false` sends nothing. See [version and updates](/tesserarr/using/updates/). |
| `TESSERARR_RELEASE_CHECK_TIMEOUT` | `5` | Seconds the check waits for an answer. |
| `TESSERARR_RELEASE_CHECK_URL` | the latest release of `strausmann/tesserarr` on `api.github.com` | Where the check asks, for a mirror that answers like the GitHub releases API. |

## Variables of the compose file

`deploy/compose.yaml` reads three more from `.env`: `TESSERARR_IMAGE_TAG` (the image tag, required),
`TESSERARR_HTTP_BIND` (where the web server listens on the host, default `127.0.0.1:8080`) and `TESSERARR_MEDIA_DIR`
(a folder with media on this host, mounted read-only as `/media`; empty means none).

`TESSERARR_WEB_MEMORY` (memory limit of the `web` container, default `2g`; with less, a flood of slow
clients can restart the container):
see [memory](/tesserarr/install/reverse-proxy/#memory).

## Change the address of the instance

Set the new value in `APP_URL` and in the proxy or [tunnel](/tesserarr/install/tunnels/), then run
`docker compose up -d --wait`. Live updates and links in mails follow `APP_URL`, and the old host name is answered with
`400` from then on. Also change:

- **Passkeys** work only on the old host name, unless `TESSERARR_PASSKEY_RP_ID` is a domain that covers both. People
  sign in another way and add a new passkey.
- **OpenID Connect providers**: enter the new redirect address at each provider.
- **Satellites**: set the new `TESSERARR_CENTRAL_URL` and run `docker compose up -d` on each. A `restart` keeps the old
  value.
- `TESSERARR_TRUSTED_HOSTS`, `REVERB_ALLOWED_ORIGINS` and `TESSERARR_PASSKEY_ORIGINS`, if you set them.

`docker compose exec web php artisan tesserarr:selftest` then names, under *Passkey host*, the host passkeys are bound to.

## Change a password or a Reverb secret

**Database password.** PostgreSQL keeps the password of its first start, so change it in the database too. Type the new
password twice when `psql` asks for it, so that it does not land in your shell history:

```bash
docker compose exec postgres psql -U tesserarr -c '\password tesserarr'
```

Put the same value into `DB_PASSWORD` in `.env`, then run `docker compose up -d --wait`.

**Reverb.** Set new values for `REVERB_APP_KEY` and `REVERB_APP_SECRET` in `.env`, then run
`docker compose up -d --wait`. Open pages reconnect after a reload.

After either change the self-test reports no failure:

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    database       The database answers.
OK    reverb         The WebSocket server answers.
...
Result: ok
```

The keys `APP_KEY`, `TESSERARR_PII_KEY` and `TESSERARR_BLIND_INDEX_KEY` are changed differently: see the tables above and
[without the keys](/tesserarr/admin/backups-and-upgrades/#without-the-keys).

**Other secrets** are renewed where they are used:

| Secret | How to renew it |
| --- | --- |
| API key of Sonarr, Radarr, Prowlarr or Syncthing | Make a new key in that service, then edit the [connection](/tesserarr/admin/connections/) and type it in. |
| Plex token | **Sign in again** on the page of the connection. |
| Client secret of an OpenID Connect provider | Make a new one at the provider, then enter it on the provider's page under [sign-in](/tesserarr/admin/login-methods/#openid-connect). |
| Header sign-in secret | Set the new value in the guard and in `TESSERARR_HEADER_AUTH_SECRET`, then `docker compose up -d --wait`. Until both match, sign in with another method. |
| Mail account password or token | Enter the new one on the [mail settings page](/tesserarr/admin/mail/). |
| Satellite token | Revoke the satellite and register it again ([satellite](/tesserarr/install/satellite/#revoking)). |
| API token of an account | Revoke it and issue a new one ([roles and tokens](/tesserarr/admin/roles-and-tokens/)). |
| Token of a tunnel | Put the new one into `tunnel.env`, then `docker compose up -d tunnel` ([tunnels](/tesserarr/install/tunnels/)). |

## Check it

In production the instance does not start while a secret is empty or still `CHANGE_ME`: `APP_KEY`, the two personal data
keys, `DB_PASSWORD` and, with Reverb, its three values. `docker compose up` then stops at `prepare` or `migrate`, and
`docker compose logs` names the variable. Compose itself only stops for a missing `TESSERARR_IMAGE_TAG` or
`DB_PASSWORD`. With a complete `.env` it lists the services:

```bash
docker compose config --services
```

```text
postgres
prepare
migrate
reverb
scheduler
web
worker
```
