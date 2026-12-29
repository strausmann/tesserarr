---
title: Sonarr und Radarr
description: Sonarr und Radarr anbinden, um Stammordner, Qualitätsprofile und Tags zu lesen.
---

Eine Verbindung braucht die Adresse der Instanz und ihren API-Schlüssel (Settings > General in Sonarr oder Radarr).
Tesserarr speichert den Schlüssel verschlüsselt und liest nur: Stammordner, Qualitätsprofile und Tags.

## Was gelesen wird

| Was | Sonarr v4 und Radarr v5 |
|---|---|
| Stammordner (Pfad, freier Platz) | `GET /api/v3/rootfolder` |
| Qualitätsprofile (ID, Name) | `GET /api/v3/qualityprofile` |
| Tags (ID, Bezeichnung) | `GET /api/v3/tag` |

Jeder Aufruf ist ein `GET`; der Schlüssel reist im Header `X-Api-Key` und nie in der Adresse. Ein Aufruf wartet 5 Sekunden
auf die Verbindung und insgesamt 10, folgt keiner Weiterleitung und liest höchstens 1 MiB. Nur die genannten Felder
bleiben erhalten: Alles andere, was der Dienst schickt, wird verworfen, Einträge, die nicht dem entsprechen, was der
Dienst sendet, entfallen, lange Texte werden gekürzt. Ein Fehlschlag ist genau eine Klasse (`unauthorized`, `timeout`,
`connect_failed`, `bad_status`, `redirected`, `bad_response`, `no_key`, `invalid_address`); die Worte des Dienstes und die
Adresse kommen darin nie vor. Ein abgelehnter Schlüssel (401) markiert die Verbindung zusätzlich als nicht autorisiert.

Ab 0.3.0 dreht sich die Richtung für deine Freunde um: Ihr Sonarr oder Radarr trägt Tesserarr als Newznab-Indexer und
SABnzbd-Download-Client ein und importiert, was über Syncthing ankommt.

**Stand:** Verfügbar seit 0.1.0; siehe [Verbindungen](/tesserarr/de/admin/connections/).

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:connection:test --kind sonarr
docker compose exec web php artisan tesserarr:connection:test --kind radarr
```

```text
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
Radarr [radarr] radarr: ok, version 6.0.4, 6 ms
```
