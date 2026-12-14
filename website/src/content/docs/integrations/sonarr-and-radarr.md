---
title: Sonarr and Radarr
description: Connect Sonarr and Radarr to read root folders, quality profiles and tags.
---

A connection needs the address of the instance and its API key (Settings > General in Sonarr or Radarr). Tesserarr
stores the key encrypted and only reads: root folders, quality profiles and tags.

From 0.3.0 the direction turns around for your friends: their Sonarr or Radarr adds Tesserarr as a Newznab indexer and
an SABnzbd download client, and imports what arrives over Syncthing.

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).
