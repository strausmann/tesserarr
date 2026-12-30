---
title: Satellite
description: Run the file work next to your media storage, without a database and without an open port.
---

A satellite is the same image with `TESSERARR_ROLE=satellite`. It runs where the media lie, for example on a NAS next to
Syncthing, and does the file work the central instance decides on: hardlinks into the outgoing folder (from 0.2.0) and
read-only checks.

- It **knows no users and no shares**. It gets narrow jobs that are decided already.
- It **dials out**. It fetches its jobs from the central instance; nothing on its host listens for the centre.
- It has **no database and no queue**, only its own revocable token with the permission `satellite.execute`.
- It checks **itself** that every resolved path lies inside a root it was given (`TESSERARR_SATELLITE_ROOTS`), as a
  second, independent barrier next to the check of the central instance.

A compromised satellite costs that one machine, not the user management. The decision behind this design is
[ADR-0013](https://github.com/strausmann/tesserarr/blob/main/docs/decisions/0013-satellite-pull-model.md).

## Register a satellite

1. Open **Satellites** (you need the permission *Manage satellites*) and choose **Register satellite**. Give it the name of
   the machine, for example `Garage`. Tesserarr asks for a fresh second factor, as it does for any API token.
2. Tesserarr shows the **token once**, with a Docker Compose file for the machine. Save the token in a file next to the
   compose file (`tesserarr_satellite_token`); the file is safer than an environment variable, which shows in every
   container listing. Afterwards Tesserarr keeps only the hash.
3. Start the container. The satellite appears as *Waiting for first report* and turns *Online* with its first heartbeat.

On the command line, `php artisan tesserarr:satellite:register <name>` does the same and prints the token once;
`tesserarr:satellite:revoke <name>` revokes it.

```yaml
services:
  tesserarr-satellite:
    image: docker.io/bstrausmann/tesserarr:<version>
    command: ["satellite"]
    restart: unless-stopped
    security_opt:
      - no-new-privileges:true
    cap_drop:
      - ALL
    read_only: true
    tmpfs:
      - /tmp
    environment:
      TESSERARR_ROLE: satellite
      TESSERARR_CENTRAL_URL: https://tesserarr.example.org
      TESSERARR_SATELLITE_TOKEN_FILE: /run/secrets/tesserarr_satellite_token
      TESSERARR_SATELLITE_ROOTS: media=/media
    secrets:
      - tesserarr_satellite_token
    volumes:
      - /srv/media:/media:ro
secrets:
  tesserarr_satellite_token:
    file: ./tesserarr_satellite_token
```

The satellite needs no capability and writes nothing but its health file in `/tmp`, so the container runs read-only.
Add the same lines to a compose file from an earlier release. The token file and the media folder have to be readable
for user 10001.

## Settings of the satellite

| Variable | Meaning |
| --- | --- |
| `TESSERARR_CENTRAL_URL` | The address of the central instance. **https only**; plain http is accepted for a literal loopback address (`127.0.0.1`, `::1`) only, not for the name `localhost` (development). No credentials and no query in it. |
| `TESSERARR_SATELLITE_TOKEN_FILE` | The file that holds the token (a Docker secret). Recommended. |
| `TESSERARR_SATELLITE_TOKEN` | The token itself, instead of the file. Not both. It shows in container listings. |
| `TESSERARR_CENTRAL_CA_FILE` | A CA bundle, when the central instance has its own certificate authority. Checking certificates **cannot be switched off**; this is the only way to trust another CA. |
| `TESSERARR_SATELLITE_ROOTS` | The folders this satellite may read, `name=/path` comma-separated. The names are the root names of the media shares. |
| `TESSERARR_SATELLITE_SYNCTHING_URL`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY` | The Syncthing next to the satellite: the one address its key may be sent to, and the key (file recommended; not both). Without the address every Syncthing check is refused. See [Connections](/tesserarr/admin/connections/#syncthing-through-a-satellite). |

A wrong setting stops the start with a message that names the variable and never repeats its value.

## How it talks to the central instance

Everything is a request from the satellite to the central instance, over https, with the token as `Authorization: Bearer`
(never in a URL).

| Call | Every | Answer |
| --- | --- | --- |
| `POST /api/v1/satellite/heartbeat` | 30 s | `204`; `426` with `{"supported":[1]}` when the satellite speaks a protocol version the central instance does not |
| `POST /api/v1/satellite/jobs/claim` | 5 s | `200` with `{id, type, payload}`, or `204` when there is no job |
| `POST /api/v1/satellite/jobs/{id}/result` | once per job | `204`; the job id is the idempotency key: the same status again is `204`, another status is `409`, a job of another satellite is `404` |

Timeouts are 5 s to connect and 15 s in total. A failed call is repeated with a growing pause, 1 s doubling to 60 s with
±25 % jitter; one answered call starts again at 1 s. A `401` or `403` (token revoked or wrong) and a `426` (protocol
version) pause the satellite for **15 minutes** and are logged. A result the central instance no longer wants (`404`,
`409`) is dropped. A job a satellite claimed and did not answer expires after 5 minutes.

An address with 10 failed token checks in 5 minutes is locked for 5 minutes: while it is locked, a failed check is
answered `429` instead of `401`. A request with a valid satellite token still passes, so a satellite is not stopped by
someone else's bad requests from its address. A failed check during the lock starts the 5 minutes over, and locking the
same address again within an hour doubles the lock (5, 10, 20, 40 minutes, 1 hour at most). The lock is in the
[audit log](/tesserarr/admin/audit-log/).

Why a valid token may pass a locked address: a satellite token is `tsr_` plus 40 random characters of `A-Z a-z 0-9`
(about 238 bits), so guessing one is infeasible. The lock keeps noise and log flooding down; it is not what protects the
token.

!!! warning "Behind a reverse proxy, set `TESSERARR_TRUSTED_PROXIES`"
    The lock counts per client address. Without `TESSERARR_TRUSTED_PROXIES` naming the proxy, every request arrives
    from the proxy's address, all satellites share one counter, and 10 bad requests from anywhere lock that one
    address. See [reverse proxy](/tesserarr/install/reverse-proxy/).

## What it can do in 0.1.0

| Job | Does |
| --- | --- |
| `probe` | Answers with its version, the protocol and the names of its roots. Harmless; the *Send probe job* button of the page sends it. |
| `index_scan` | Reads the folder tree below one folder of one of its roots and sends the folders (path, counts, size, modification time; never a file name) to the central instance in batches of at most 500. Incremental or full, see [Media shares, Index](/tesserarr/admin/media-shares/#index). Never leaves the root: a path with `..`, an absolute path or a link that points out is refused; symbolic links are not followed. |

| `syncthing_check` | Asks the Syncthing next to it whether it answers (the key is the satellite's own and goes to its own address only). |
| `syncthing_folders` | Reads the folders of that Syncthing, read-only, for the folder list of a connection: the folders with their state, never a path. |

Writing and hardlinks come with 0.2.0. The satellite names what it can run in each heartbeat, and the central instance
sends nothing else. A satellite that is too old to name `syncthing_folders` is told so on the connection page ("too old
for this request, please update it").

## Health check

The satellite has no port. It touches the file `/tmp/tesserarr-satellite-ok` after each answered heartbeat and removes it
when one fails or the process stops. The image's `HEALTHCHECK` reads it: healthy when the file is younger than three
minutes. Use `docker inspect` or your monitoring on the container health, not a URL.

## Revoking

*Revoke satellite* on its page (or `tesserarr:satellite:revoke`) blocks the token at once and gives up its open jobs. The
container keeps running but is refused and pauses for 15 minutes between tries. Its media shares stay registered.

## Check it

About a minute after the start, on the machine of the satellite:

```bash
docker compose ps --format "{{.Service}} {{.Health}}"
```

```text
tesserarr-satellite healthy
```

`unhealthy` means that no heartbeat was answered: read `docker compose logs tesserarr-satellite`.

## Update, roll back, remove

A satellite keeps no data. To update or to roll back, set the image tag and run `docker compose up -d`; run it with the
same version as the central instance. Back up nothing but your compose file: a lost token is replaced by revoking the
satellite and registering it again. To remove it, run `docker compose down`, delete the token file and revoke the
satellite.
