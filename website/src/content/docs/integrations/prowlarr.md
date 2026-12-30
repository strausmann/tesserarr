---
title: Prowlarr
description: Connect Prowlarr and, from 0.3.0, offer Tesserarr as an indexer to your friends.
---

In 0.1.0 a Prowlarr connection is a connection test with the address and the API key of the instance. From 0.3.0 your
friends can add Tesserarr to their own Prowlarr as a Newznab indexer, which hands it on to their Sonarr and Radarr.

Tesserarr reads the tags of a Prowlarr (`GET /api/v1/tag`, key in the `X-Api-Key` header). Prowlarr has no root folders
and no quality profiles, so nothing else is read. The limits and failure classes are those of
[Sonarr and Radarr](/tesserarr/integrations/sonarr-and-radarr/#what-is-read).

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

## Check it

```bash
docker compose exec web php artisan tesserarr:connection:test --kind prowlarr
```

```text
Prowlarr [prowlarr] prowlarr: ok, version 2.0.5, 7 ms
```
