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

## Externe Adresse und der Link „Öffnen“

Eine Verbindung kann eine zweite, optionale Adresse tragen: die, unter der **du** den Dienst im Browser öffnest
(zum Beispiel `https://sonarr.example.org/`). Tesserarr zeigt sie als Link **Öffnen** in der Verbindungsliste, auf der
Seite der Verbindung und auf der Statusseite. Er öffnet in einem neuen Tab.

- Tesserarr **fragt diese Adresse nie ab**. Tests, Status und Indexierung nutzen nur die Adresse der Verbindung.
- Nur `http` und `https`, kein Nutzername und kein Kennwort, kein Fragment (`#`). Pfad und Query sind erlaubt.
- Nur Konten mit `connections.view` bekommen den Link, und nur auf diesen drei Seiten. Ein Freund sieht ihn nie, in
  keiner Seite, keinen Props und keiner API-Antwort.
- Leer heißt kein Link; die Seite sagt dann „Keine externe Adresse hinterlegt“.

## Plex: eine Bibliothek öffnen

Bei einer Plex-Verbindung liest der erste erfolgreiche Test die **Server-Kennung** (`machineIdentifier`) mit dem
gespeicherten Token. Damit zeigt der Katalog (für Konten, die alle Freigaben sehen) **In Plex öffnen** neben jeder
Bibliothek, und ein Freund, dessen Freigabe aus einer Plex-Bibliothek entstand, bekommt **In Plex öffnen** an der Freigabe (bis die Kennung gelesen ist **Plex öffnen**, die Startseite).
Beide Links gehen über `app.plex.tv`, nie über die Adresse deines Servers; was ein Freund dort sieht, entscheidet Plex.
Ändert sich die Adresse einer Plex-Verbindung, wird die Kennung gelöscht; der nächste Test liest sie neu. Bis dahin
sagt der Katalog „Server-Kennung noch nicht gelesen“ und verweist auf den Test.

## Speichern testet zuerst

**Speichern** testet die eingegebenen Werte, bevor etwas gespeichert wird, mit denselben Grenzen wie der Test unten. Eine
gute Antwort wird mit der Verbindung gespeichert, die Seite zeigt also sofort **OK, Version …**. Ein fehlgeschlagener
Test stoppt das Speichern und nennt den Grund; **Trotzdem speichern** legt die Verbindung mit diesem Fehler als Status
an (für einen Dienst, der nur gerade aus ist). Ein Plex ohne Token wird ungetestet gespeichert: Er bekommt sein Token
durch die Anmeldung, und die braucht die gespeicherte Verbindung. **Verbindung testen** macht dasselbe für die Werte im
Formular, ohne zu speichern, und braucht wie das Speichern `connections.manage`. Ohne eingegebenen Schlüssel nimmt es den
gespeicherten, aber nur für die Adresse, für die er gespeichert wurde.

## Test und Status

**Verbindung testen** fragt den Dienst nach seiner Version (5 s Verbindungsaufbau, 10 s insgesamt) und zeigt einen von vier Zuständen:

| Zustand | Bedeutung |
| --- | --- |
| OK | Der Dienst hat mit einer Version geantwortet. |
| Schlüssel abgelehnt | `401` (der Schlüssel ist falsch, oder eine Anmeldung vor dem Dienst blockiert die Anfrage); bei Syncthing auch `403`. Ein `403` von anderen Diensten steht als **blockiert** da. Bei Plex steht **Neu anmelden** da. |
| Nicht erreichbar | Ein echter Fehler der Verbindung, mit Ursache: Der Name löst sich nicht auf, auf dem Port lauscht nichts, das Netz ist nicht erreichbar, Zertifikat oder Handshake sind gescheitert, die Verbindung wurde getrennt oder es kam keine Antwort rechtzeitig. |
| Unerwartete Antwort | `404` (ist das wirklich der Dienst dieser Art?), `502`/`503`/`504` (der Server vor dem Dienst antwortet, der Dienst nicht), ein anderer Status, eine Weiterleitung oder eine Antwort, die diese Art nicht sendet. |

Gezeigt wird nur eine feste Fehlerklasse, nie, was der Dienst gesagt hat. Dieselben Zustände stehen auf der
[Statusseite](/tesserarr/de/admin/backups-and-upgrades/#sicherungen-auf-der-statusseite) und auf der Kommandozeile:
`tesserarr:connection:test <slug>`, `--kind=<art>` oder `--all` (Exit-Code 0 nur, wenn jede getestete Verbindung OK ist).

## Plex

Der Schlüssel einer Plex-Verbindung ist ein **Plex-Token**, und die Anmeldung erzeugt es: Die Seite zeigt *Angemeldet seit …* und nie das Token. **Neu anmelden** ersetzt es, **Token von Hand ersetzen** ist der zweite Weg. Wähle **Bei Plex anmelden**: plex.tv bittet dich, in einem anderen Fenster einen PIN zu bestätigen, und Tesserarr speichert
das Zugriffstoken dieses Servers verschlüsselt, aber nichts von deinem Konto. Statt dessen kannst du auch ein Token einfügen. Die Anmeldung läuft nur gegen eine
**https**-Adresse, denn das Token ist der Schlüssel zu deinem Plex-Konto; bei einer http-Adresse ist der Knopf gesperrt, das
Einfügen bleibt möglich. Wer die Adresse einer Plex-Verbindung ändert, verwirft das gespeicherte Token: Melde dich neu an oder füge ein neues ein.

Lehnt Plex das Token ab (`401`), zeigt die Verbindung **Neu anmelden**. Das bleibt auch nach Tests so, die nichts über das
Token aussagen (Zeitüberschreitung, keine Verbindung, Serverfehler), bis ein Test gelingt oder du dich neu anmeldest.

## Syncthing über einen Satelliten

Ein Syncthing neben einem Satelliten prüft der Satellit mit seinem eigenen Schlüssel (`TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`);
zentral wird kein Schlüssel gespeichert. Der Satellit schickt diesen Schlüssel nur an **sein eigenes** Syncthing, festgelegt durch
`TESSERARR_SATELLITE_SYNCTHING_URL`; ein Auftrag mit anderer Adresse wird abgelehnt. Die Adresse zählt mit ihrem Pfad: Liefert ein Reverse Proxy
Syncthing unter `/syncthing` aus, nenne diesen Pfad in der Variable und in der Verbindung. Eine solche Verbindung anzulegen, eine
über einen Satelliten zu leiten oder ihre Adresse zu ändern braucht einen frischen zweiten Faktor.

## Syncthing: die Ordner der Instanz

Die Seite einer Syncthing-Verbindung führt unter **Ordner auf dieser Instanz** deren Ordner nur lesend auf: Name,
Ordnertyp und Zustand je Ordner (aktuell, wird durchsucht, gleicht ab, wartet, pausiert, Fehler, unbekannt). Der Schalter
**Nur mit Problemen** behält die Ordner im Fehlerzustand oder mit Einträgen, die sich nicht abgleichen ließen.

- Die Instanz wird in einer eigenen Anfrage gefragt, sobald du die Seite öffnest. Eine langsame oder nicht erreichbare
  Instanz hält die Seite also nie auf. Jede Anfrage wartet 5 s auf die Verbindung und 10 s auf die Antwort; alle
  Zustandsabfragen zusammen bekommen 15 s, ein bis dahin nicht beantworteter Ordner zeigt **Unbekannt** mit dem Hinweis,
  dass die Liste unvollständig ist. Hinter einem Satelliten fragt der Satellit bei seinem nächsten Abruf (alle 5 s): Der erste Blick stellt einen Auftrag ein (eine Zeile in
  den Aufträgen des Satelliten und der Protokolleintrag `satellite_job.finish` mit Typ und Status, wie bei jedem Auftrag),
  die Seite fragt alle 4 s erneut, und nichts wartet darauf. Die Antwort bleibt 30 s im Zwischenspeicher und
  wird aus dem Auftrag entfernt, sobald die Seite sie liest (liest sie keine Seite, ebenfalls). Ein geplanter Lauf löscht abgelaufene Einträge jede Minute, sodass Ordnernamen nach spätestens etwa 90 s aus der Datenbank verschwunden sind; ein erneuter Blick binnen 30 s macht keinen neuen Auftrag. Ein Satellit, der
  den Auftrag nicht kennt, wird so benannt („zu alt, bitte aktualisiere ihn“); `syncthing_folders` braucht den Satelliten
  ab dieser Version. Wer Verbindungen sehen darf, kann die Abfrage auslösen.
- Eine Instanz, die nicht antwortet, wird mit den festen Worten der Fehlerliste benannt (nicht erreichbar, Schlüssel
  abgelehnt, ...), nie mit den Worten der Instanz. Auf der Instanz wird nichts verändert.
- Eine doppelt gelieferte Ordner-ID erscheint einmal. Ein Ordner mit einer ID über 200 Zeichen wird ausgelassen, und
  die Seite nennt die Anzahl.
- Es werden höchstens 200 Ordner aufgeführt. Der Pfad eines Ordners auf der Instanz und der Schlüssel stehen nie in der
  Antwort.
- Nur Konten mit `connections.view` dürfen fragen (`GET /api/v1/app/connections/{slug}/folders`, 20 Anfragen je Minute).

Den Link **Öffnen** sehen nur Konten, die Verbindungen ansehen dürfen: Der Abschnitt **Wer sieht den Link?** auf der Seite sagt das.

## Wer dein Netz abtasten kann

Adressen setzt, wer `connections.manage` hat, und private Adressen sind absichtlich erlaubt: Dort laufen deine Dienste. Diese Person
kann die Zentrale (oder einen Satelliten) also ein `GET` auf einen festen Pfad an jeden erreichbaren Host schicken lassen und
sehen, ob er geantwortet hat. Was der Dienst sagt, wird nicht gezeigt, Weiterleitungen werden nicht verfolgt, und der Schlüssel
bleibt bei seiner Adresse. Vergib `connections.manage` nur an Menschen, denen du dein Netz anvertraust.

## Entfernen

**Verbindung entfernen** vergisst Adresse und Schlüssel. Am Dienst ändert sich nichts.

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
Plex [plex] plex: ok, version 1.42.2, 42 ms
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
Syncthing [syncthing] syncthing: ok, version v2.2.0, 6 ms
```

Der Befehl endet nur dann mit Code 0, wenn jede Verbindung `ok` ist.
