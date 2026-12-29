---
title: Syncthing
description: Connect your Syncthing instance, the transport of every file.
---

Tesserarr talks to Syncthing over its REST API with the API key of the instance. In 0.1.0 it tests the connection and
shows the status. From 0.2.0 it manages one folder per media share and friend (send-only on your side, receive-only on
theirs), measures progress per device and folder and notices when a title was collected.

Syncthing reaches your friends directly or through its relays; you open no port of your own Syncthing to them.

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

## Check it

```bash
docker compose exec web php artisan tesserarr:connection:test --kind syncthing
```

```text
Syncthing [syncthing] syncthing: ok, version v2.2.0, 6 ms
```

How Syncthing behaves with ignore patterns, measured: [Experiments](/tesserarr/developers/experiments/).
