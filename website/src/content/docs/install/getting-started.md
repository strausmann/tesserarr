---
title: Getting started
description: Install the central instance with Docker Compose, check it and create the first account.
---

**Status:** 0.1.0 is in development. Use a preview image (`0.1.0-rc.N`) for testing only.

## What you need

- Docker Engine with the compose plugin.
- An address your friends can reach, usually through a [reverse proxy](/tesserarr/install/reverse-proxy/) or a
  [tunnel](/tesserarr/install/tunnels/).

## The two files

```bash
mkdir tesserarr
cd tesserarr
curl -fsSLO https://raw.githubusercontent.com/strausmann/tesserarr/main/deploy/compose.yaml
curl -fsSL -o .env https://raw.githubusercontent.com/strausmann/tesserarr/main/deploy/env.example
chmod 600 .env
```

`compose.yaml` runs PostgreSQL 18, the one-off `migrate` step and `web`, `worker`, `scheduler` and `reverb` from one
image. All data is below `./data`.

The containers run without Linux capabilities (the database and the one-off `prepare` step get back the few they need
to take over their data folders), cannot gain privileges and have a read-only file system: what they write while they
run goes to a tmpfs or below `./data`. A service you change in `compose.override.yaml` keeps these limits.

## Fill in .env

Set `TESSERARR_IMAGE_TAG` and `APP_URL`, then give every `CHANGE_ME` its own value:

| Variable | Make a value with |
| --- | --- |
| `APP_KEY`, `TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY` | `echo "base64:$(openssl rand -base64 32)"`, once for each |
| `DB_PASSWORD` | `openssl rand -hex 24` |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | `openssl rand -hex 16`, once for each |

**Keep a copy of `.env` away from the server.** A database backup is only fully readable with its keys, see
[what you lose without them](/tesserarr/admin/backups-and-upgrades/#without-the-keys).

`APP_URL` is the address people type. Passkeys are bound to its host name, so settle it before the first account. All
other variables: [Configuration](/tesserarr/install/configuration/).

## Start and check

```bash
docker compose up -d --wait
docker compose exec web php artisan tesserarr:selftest
```

The self-test ends like this:

```text
OK    database       The database answers.
OK    migrations     Every migration of this release has run.
OK    worker         A worker looped 18 s ago.
OK    scheduler      The scheduler ran 13 s ago.
OK    reverb         The WebSocket server answers.
...
Result: ok
```

Right after the start `worker` and `scheduler` may need a minute to report. `docker compose ps -a` shows `prepare` and
`migrate` as exited with code 0: both run once per start. If `migrate` failed, read `docker compose logs migrate`.

The web server listens on `127.0.0.1:8080` only. Put a proxy or a tunnel in front of it; on the host itself
`curl http://127.0.0.1:8080/up` answers `ok`.

## The first account

There is no sign-up page. Read the one-time setup code and open your `APP_URL`, see [First run](/tesserarr/install/first-run/).

## Media on this host

To share folders that lie on the same machine, without a [satellite](/tesserarr/install/satellite/), set
`TESSERARR_MEDIA_DIR` in `.env` to the folder, for example `TESSERARR_MEDIA_DIR=/srv/media`, and run
`docker compose up -d`. `web` and `worker` see it read-only as `/media`. The containers run as user `10001`, which needs
to be able to read the folders. Without the setting they see an empty folder, `./data/media`.

```bash
docker compose exec worker ls /media
```

It lists your folders. `Permission denied` means user `10001` cannot read them.

## Remove the installation

```bash
docker compose down
```

This removes the containers and the network and keeps `./data` and `.env`. To delete everything for good, delete the
`tesserarr` folder afterwards; that needs `sudo`, because the files belong to the users of the containers. Remove the
proxy or tunnel entry and revoke what you gave to other services (the API keys of your connections).
