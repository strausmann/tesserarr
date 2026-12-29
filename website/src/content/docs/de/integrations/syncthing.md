---
title: Syncthing
description: Deine Syncthing-Instanz anbinden, den Transport jeder Datei.
---

Tesserarr spricht mit Syncthing über seine REST-API mit dem API-Schlüssel der Instanz. In 0.1.0 testet es die Verbindung
und zeigt den Status. Ab 0.2.0 verwaltet es je Medienfreigabe und Freund einen Ordner (bei dir nur senden, beim Freund nur
empfangen), misst den Fortschritt je Gerät und Ordner und erkennt, wann ein Titel abgeholt wurde.

Syncthing erreicht deine Freunde direkt oder über seine Relays; du öffnest ihnen keinen Port deines eigenen Syncthing.

**Stand:** Verfügbar seit 0.1.0; siehe [Verbindungen](/tesserarr/de/admin/connections/).

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:connection:test --kind syncthing
```

```text
Syncthing [syncthing] syncthing: ok, version v2.2.0, 6 ms
```

Wie sich Syncthing mit der Ignorierliste verhält, gemessen: [Versuche](/tesserarr/de/developers/experiments/).
