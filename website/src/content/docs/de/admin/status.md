---
title: Statusseite
description: Wie die Verbindungen geantwortet haben, wie die Seite aktuell bleibt und was zu tun ist, wenn sie auf Abfragen zurückfällt.
---

Die Statusseite (**Status** in der Navigation, braucht das Recht `status.view`) listet jede
[Verbindung](/tesserarr/de/admin/connections/) mit der Antwort ihres letzten Tests und die Datenbanksicherungen vor
Migrationen. Die [Satellitenseite](/tesserarr/de/install/satellite/) listet die Satelliten und ihre Aufträge.

## Live-Aktualisierung

Beide Seiten folgen Änderungen ohne Neuladen. Ändert ein Verbindungstest einen Zustand, meldet sich ein Satellit nach
einer Pause, wird still oder beendet einen Auftrag, kündigt die Zentrale das an, und eine offene Seite fragt den Server
nach den Zeilen, die sie zeigt.

Neben dem Titel steht, wie die Seite aktuell bleibt:

| Anzeige | Bedeutung |
| --- | --- |
| **Live** | Die Seite hält eine Verbindung zum WebSocket-Server (Reverb). Eine Änderung erscheint nach ein bis zwei Sekunden. Ein Herzschlag, der keinen Zustand ändert, bewegt „zuletzt gesehen“ und die Version; die Seite fragt danach einmal pro Minute. |
| **Verbinde …** | Die erste Verbindung wird aufgebaut. |
| **Aktualisiert alle 15 Sekunden** | Es gibt keine Verbindung, oder die Instanz hat kein Reverb eingerichtet. Die Seite fragt den Server alle 15 Sekunden. Ist die Verbindung zurück, holt sie einmal nach, was sie verpasst hat. |

Über den Socket laufen nur Kennungen und Zustände, nie eine Adresse, ein Ordnername, ein Pfad oder ein Schlüssel. Jede
Seite liest ihre Zeilen neu vom Server, sie zeigt also, was der Server für das angemeldete Konto listet.

Die Kanäle sind privat. `private-status` braucht `status.view`, `private-satellites` braucht `satellites.manage`; die
Instanz prüft bei jedem Abonnieren die angemeldete Sitzung. Ein Satellit spricht nie mit dem WebSocket-Server: Er ruft
die API, und die Zentrale kündigt das Ergebnis an.

## Wenn die Seite „Aktualisiert alle 15 Sekunden“ zeigt

| Prüfe | Warum |
| --- | --- |
| Ein Container `reverb` läuft, `REVERB_APP_KEY` und `REVERB_APP_SECRET` sind gesetzt | Ohne den Schlüssel bekommt die Seite keine Live-Einstellung. Siehe [Konfiguration](/tesserarr/de/install/configuration/#live-aktualisierung-reverb). |
| Der Container `web` erreicht `reverb:8081`, oder `REVERB_UPSTREAM` nennt die Adresse | Der Webserver leitet `/app` dorthin weiter. |
| `REVERB_HOST`, `REVERB_PORT` und `REVERB_SCHEME` in `web` und `worker` nennen den Container `reverb` | Die Anwendung kündigt Reverb im Netz des Stacks an. |
| Ein Container `worker` läuft | Die Ankündigungen liegen in der Warteschlange; der Worker schickt sie weiter. |
| `APP_URL` (oder `REVERB_ALLOWED_ORIGINS`) nennt die Adresse, unter der die Seite geöffnet ist | Reverb nimmt einen Socket nur von diesen Hosts an. |

Die Seite arbeitet auch ohne Socket weiter; nur die Verzögerung wächst.
