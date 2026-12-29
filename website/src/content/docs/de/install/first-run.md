---
title: Ersteinrichtung
description: Mit dem einmaligen Einrichtungscode der erste Betreiber werden.
---

Eine neue Instanz hat kein Konto. Bis sie einen Betreiber hat, ist ihre Startseite die **Einrichtungsseite**, und nur
wer den einmaligen **Einrichtungscode** hat, kann der erste Betreiber werden.

1. Starte die Instanz (`web`, `worker`, `scheduler`). Der Web-Container schreibt den Code beim Start in sein Log, wenn
   kein gültiger Code existiert (ein Neustart behält einen gültigen Code und vermerkt nur, bis wann er gilt):

   ```text
   First run: no operator yet. Setup code (valid 24 hours, once): <43 Zeichen>
   ```

   Oder lass dir jederzeit einen neuen geben: `docker compose exec web php artisan tesserarr:setup-code`. Ein neuer Code macht
   jeden älteren ungültig.
2. Öffne die Instanz im Browser. Gib den Code ein und wähle **Weiter**.
3. Wähle einen Benutzernamen und einen Passkey (empfohlen) oder ein Passwort. Du bist als Betreiber angemeldet.

Der Code besteht aus 32 Zufallsbytes; gespeichert wird nur sein SHA-256. Er gilt 24 Stunden und einmal. Erlaubt sind
fünf Versuche je Minute und Adresse und 20 je Stunde insgesamt.

Sobald es den ersten Betreiber gibt, angelegt von der Einrichtung oder per `artisan`, ist die Ersteinrichtung dauerhaft
geschlossen: Die Einrichtungsseite
antwortet mit 404, offene Codes werden widerrufen, und weder der Start noch `tesserarr:setup-code` schreiben noch einen
Code, auch wenn später alle Betreiber gesperrt sind. Der Weg zurück führt über `artisan`: `tesserarr:user:unlock`, `tesserarr:invite:recovery` oder eine neue Einladung und
`tesserarr:role:assign`.

## Die Einrichtungs-Checkliste

Nach der ersten Anmeldung zeigt die Startseite einer Betreiberin oder eines Betreibers (ein Konto, das die Einstellungen
ändern darf) die Karte **Einrichtung**, solange etwas Nötiges offen ist: wie viele Schritte erledigt sind, welcher als
Nächstes kommt, und **Weiter einrichten**. Das führt in die geführte Einrichtung unter `/first-run`, die einen Schritt
nach dem anderen zeigt: am Desktop mit der Schrittliste daneben, am Handy mit „Schritt 3 von 7“ und einem Balken. Jeder
Schritt öffnet die Seite, die ihn erledigt, und bringt dich nach dem Speichern zurück in den Assistenten. Mit **Später
fortsetzen** gehst du jederzeit. **Einrichtung ausblenden** auf der Karte hält sie fern; der Assistent bleibt unter
**Einstellungen, Allgemein** erreichbar.

| Schritt | Erledigt, wenn | Pflicht |
|---|---|---|
| Zweiter Faktor | das Konto einen Passkey oder eine Authenticator-App hat und Wiederherstellungscodes übrig sind (die Konsole fragt alle Betreiber) | ja |
| Mail versenden | das Mail-Konto eingerichtet und bereit ist | nein |
| Plex verbinden | eine Plex-Verbindung existiert, deren letzter Test gelang | nein, in dieser Version |
| Satellit verbinden | jeder Satellit, der eine Freigabe trägt, sich kürzlich gemeldet hat und nicht widerrufen ist; nur sichtbar, wenn eine Freigabe an einem Satelliten liegt | ja, wenn sichtbar |
| Medienfreigabe anlegen | mindestens eine Medienfreigabe existiert | ja |
| Syncthing verbinden | eine Syncthing-Verbindung existiert, deren letzter Test gelang | ja |
| Regeln festlegen | mindestens eine Regel (Berechtigung) festlegt, wer welche Ordner sieht | ja |
| Erste Einladung | eine Zugangs-Einladung existiert, die nicht widerrufen wurde | ja |

Nichts wird von Hand abgehakt: Jeder Schritt liest bei jedem Öffnen den echten Zustand der Instanz, ein Schritt, der
erledigt war und rückgängig gemacht wurde, steht also wieder offen. **Überspringen** gibt es nur für die beiden optionalen
Schritte (Mail, Plex); ein übersprungener Schritt gilt als behandelt und steht als „Übersprungen“ da. Ein Schritt braucht
dasselbe Recht wie die Seite, die er öffnet; ein Konto ohne dieses Recht sieht den Schritt, kann ihn aber nicht öffnen.
Überspringen und Ausblenden stehen im Protokoll.

Der Schritt **Medienfreigabe anlegen** zeigt die Bibliotheken jedes Plex-Servers, der antwortet, gleich im Schritt zum Übernehmen als Freigaben ([Medienfreigaben](/tesserarr/de/admin/media-shares/#medienfreigaben-aus-plex-anlegen)); ohne einen solchen Server führt er zum Formular von Hand. Nach dem Import wird der Schritt neu gelesen, der Weg zurück zu dieser Seite bleibt erhalten.

Auf der Kommandozeile gibt `artisan tesserarr:setup:status` dieselbe Liste aus (`--json` für Skripte, `--user=` für die
Sicht eines Kontos).

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:setup:status --user alice
```

```text
second_factor  open            required
mail           open            optional
...
3 of 7 steps handled. Next: second_factor.
```

Bei `second_factor` steht `done`, sobald das Konto seinen Faktor und unbenutzte Wiederherstellungscodes hat.
