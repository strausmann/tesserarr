---
title: Prowlarr
description: Prowlarr anbinden und ab 0.3.0 Tesserarr deinen Freunden als Indexer anbieten.
---

In 0.1.0 ist eine Prowlarr-Verbindung ein Verbindungstest mit Adresse und API-Schlüssel der Instanz. Ab 0.3.0 können deine
Freunde Tesserarr in ihrem eigenen Prowlarr als Newznab-Indexer eintragen, der ihn an ihr Sonarr und Radarr weitergibt.

Tesserarr liest die Tags eines Prowlarr (`GET /api/v1/tag`, Schlüssel im Header `X-Api-Key`). Prowlarr hat keine
Stammordner und keine Qualitätsprofile, deshalb wird nichts weiter gelesen. Grenzen und Fehlerklassen sind die von
[Sonarr und Radarr](/tesserarr/de/integrations/sonarr-and-radarr/#was-gelesen-wird).

**Stand:** Verfügbar seit 0.1.0; siehe [Verbindungen](/tesserarr/de/admin/connections/).

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:connection:test --kind prowlarr
```

```text
Prowlarr [prowlarr] prowlarr: ok, version 2.0.5, 7 ms
```
