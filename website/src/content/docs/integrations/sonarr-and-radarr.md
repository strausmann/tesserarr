---
title: Sonarr and Radarr
description: Connect Sonarr and Radarr to read root folders, quality profiles and tags.
---

A connection needs the address of the instance and its API key (Settings > General in Sonarr or Radarr). Tesserarr
stores the key encrypted and only reads: root folders, quality profiles and tags.

## What is read

| What | Sonarr v4 and Radarr v5 |
|---|---|
| Root folders (path, free space) | `GET /api/v3/rootfolder` |
| Quality profiles (id, name) | `GET /api/v3/qualityprofile` |
| Tags (id, label) | `GET /api/v3/tag` |

Every call is one `GET`; the key travels in the `X-Api-Key` header and never in the address. A call waits 5 seconds to
connect and 10 in all, follows no redirect and reads at most 1 MiB. Only the fields above are kept: whatever else the
service sends is dropped, entries that are not what the service sends are left out, long texts are cut. A failure is
one class (`unauthorized`, `timeout`, `connect_failed`, `bad_status`, `redirected`, `bad_response`, `no_key`,
`invalid_address`); the words of the service and the address never appear in it. A refused key (401) also marks the
connection as unauthorized.

From 0.3.0 the direction turns around for your friends: their Sonarr or Radarr adds Tesserarr as a Newznab indexer and
an SABnzbd download client, and imports what arrives over Syncthing.

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

## Check it

```bash
docker compose exec web php artisan tesserarr:connection:test --kind sonarr
docker compose exec web php artisan tesserarr:connection:test --kind radarr
```

```text
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
Radarr [radarr] radarr: ok, version 6.0.4, 6 ms
```
