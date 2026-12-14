---
title: Verbindungen
description: Sonarr, Radarr, Prowlarr, Syncthing und Plex anbinden, testen und ihren Status sehen.
---

Die Verbindungen findest du im Menü unter **Verbindungen**. Ansehen braucht die Berechtigung `connections.view`, Anlegen,
Ändern, Testen und Entfernen `connections.manage`. Jede Art lässt sich beliebig oft anlegen; eine Standard-Instanz gibt es nicht.

## Verbindung anlegen

Wähle eine Art und **Hinzufügen**. Jede Verbindung hat:

| Feld | Bedeutung |
| --- | --- |
| Anzeigename | Eindeutig innerhalb der Art. |
| Kürzel (Slug) | Buchstaben, Ziffern und einzelne Bindestriche, zum Beispiel `sonarr-4k`; über alle Arten eindeutig. Es ist Teil der Seitenadresse und wird aus dem Namen vorgeschlagen. |
| Adresse | Schema, Host und Port, ohne `/api`. Nur `http` und `https`; kein Benutzername, keine Query, kein Pfad. Weiterleitungen werden nie verfolgt. |
| API-Schlüssel | Verschlüsselt gespeichert, nie wieder angezeigt. Bei Plex meldest du dich an oder fügst ein Token ein. |
| Ausführungsort | Nur Syncthing: die Zentrale oder ein [Satellit](/tesserarr/de/install/satellite/). |

**Der Schlüssel geht nur dorthin, wofür er gespeichert wurde.** Änderst du Schema, Host oder Port einer Verbindung, gibst du
den Schlüssel neu ein; ein gespeicherter Schlüssel wird nie an eine neue Adresse geschickt. Eine Änderung von Adresse,
Schlüssel oder Ort setzt das letzte Testergebnis zurück. Eine Verbindung mit Schlüssel oder Token auf ein anderes Schema, einen anderen Host oder Port zu richten braucht außerdem einen frischen zweiten Faktor.

## Test und Status

**Verbindung testen** fragt den Dienst nach seiner Version (5 s Verbindungsaufbau, 10 s insgesamt) und zeigt einen von vier Zuständen:

| Zustand | Bedeutung |
| --- | --- |
| OK | Der Dienst hat mit einer Version geantwortet. |
| Schlüssel abgelehnt | `401`; bei Syncthing auch `403`. Bei Plex steht **Neu anmelden** da. |
| Nicht erreichbar | Zeitüberschreitung oder Verbindung gescheitert. |
| Unerwartete Antwort | Anderer Status, eine Weiterleitung oder eine Antwort, die diese Art nicht sendet. |

Gezeigt wird nur eine feste Fehlerklasse, nie, was der Dienst gesagt hat. Dieselben Zustände stehen auf der
[Statusseite](/tesserarr/de/admin/backups-and-upgrades/#sicherungen-auf-der-statusseite) und auf der Kommandozeile:
`tesserarr:connection:test <slug>`, `--kind=<art>` oder `--all` (Exit-Code 0 nur, wenn jede getestete Verbindung OK ist).

## Plex

Wähle **Bei Plex anmelden**: plex.tv bittet dich, in einem anderen Fenster einen PIN zu bestätigen, und Tesserarr speichert
das Zugriffstoken dieses Servers verschlüsselt, aber nichts von deinem Konto. Statt dessen kannst du auch ein Token einfügen. Die Anmeldung läuft nur gegen eine
**https**-Adresse, denn das Token ist der Schlüssel zu deinem Plex-Konto; bei einer http-Adresse ist der Knopf gesperrt, das
Einfügen bleibt möglich. Wer die Adresse einer Plex-Verbindung ändert, verwirft das gespeicherte Token: Melde dich neu an oder füge ein neues ein.

Lehnt Plex das Token ab (`401`), zeigt die Verbindung **Neu anmelden**. Das bleibt auch nach Tests so, die nichts über das
Token aussagen (Zeitüberschreitung, keine Verbindung, Serverfehler), bis ein Test gelingt oder du dich neu anmeldest.

## Syncthing über einen Satelliten

Ein Syncthing neben einem Satelliten prüft der Satellit mit seinem eigenen Schlüssel (`TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`);
zentral wird kein Schlüssel gespeichert. Der Satellit schickt diesen Schlüssel nur an **sein eigenes** Syncthing, festgelegt durch
`TESSERARR_SATELLITE_SYNCTHING_URL`; ein Auftrag mit anderem Ursprung wird abgelehnt. Eine solche Verbindung anzulegen, eine
über einen Satelliten zu leiten oder ihre Adresse zu ändern braucht einen frischen zweiten Faktor.

## Wer dein Netz abtasten kann

Adressen setzt, wer `connections.manage` hat, und private Adressen sind absichtlich erlaubt: Dort laufen deine Dienste. Diese Person
kann die Zentrale (oder einen Satelliten) also ein `GET` auf einen festen Pfad an jeden erreichbaren Host schicken lassen und
sehen, ob er geantwortet hat. Was der Dienst sagt, wird nicht gezeigt, Weiterleitungen werden nicht verfolgt, und der Schlüssel
bleibt bei seiner Adresse. Vergib `connections.manage` nur an Menschen, denen du dein Netz anvertraust.

## Entfernen

**Verbindung entfernen** vergisst Adresse und Schlüssel. Am Dienst ändert sich nichts.
