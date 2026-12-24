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

## Selbsttest

Die Seite **Selbsttest** (von der Statusseite verlinkt, dasselbe Recht `status.view`) führt die Prüfungen von
`artisan tesserarr:selftest` aus und zeigt jede mit einem Zustand, einem Wort (**In Ordnung**, **Warnung**,
**Fehlgeschlagen**) und dem Befund. **Erneut prüfen** fragt den Server noch einmal. Das Ansehen ändert nichts.

| Prüfung | In Ordnung, wenn | Schlägt fehl oder warnt, wenn |
| --- | --- | --- |
| Datenbank | eine einfache Abfrage beantwortet wird | nicht: prüfen, ob die Datenbank läuft und `DB_*` sie benennt |
| Migrationen | alle Migrationen dieser Version gelaufen sind | welche ausstehen: `artisan tesserarr:migrate` ausführen |
| Queue-Worker | ein Worker in den letzten zwei Minuten geschleift hat | keiner (schlägt fehl); die Queue ist `sync`, es gibt keinen Worker zu fragen (warnt); eine Mailzustellung endgültig gestoppt in den letzten 7 Tagen, mit Zahl und Gründen (warnt, siehe [Mail](/tesserarr/de/admin/mail/#wo-du-eine-gestoppte-mail-siehst)) |
| Scheduler | er in den letzten zwei Minuten lief | er nicht lief oder sich nie meldete (schlägt fehl) |
| Live-Updates (Reverb) | der WebSocket-Server unter `REVERB_HOST` und `REVERB_PORT` antwortet | er nicht antwortet (schlägt fehl); kein `REVERB_APP_KEY` oder `REVERB_HOST` gesetzt, die Seiten fragen nach (warnt) |
| Speicherverzeichnisse | `storage/app`, `storage/framework`, `storage/logs` und `bootstrap/cache` beschreibbar sind | eines nicht ist (schlägt fehl) |
| App-Schlüssel | `APP_KEY` gesetzt ist und zur Verschlüsselung passt | er fehlt oder die falsche Länge hat (schlägt fehl) |
| Passkey-Host | die Relying-Party-ID der Host von `APP_URL` oder eine übergeordnete Domain ist, ebenso der Host jedes erlaubten Ursprungs | nicht: Passkeys funktionieren dann nicht (schlägt fehl); `APP_URL` ist nicht https (warnt) |
| Reverse Proxy | kein Hinweis auf einen Proxy, dem nicht vertraut wird | Anfragen mit `X-Forwarded-For` kommen weiter von einer privaten Adresse, die `TESSERARR_TRUSTED_PROXIES` nicht nennt (warnt): siehe [Reverse Proxy](/tesserarr/de/install/reverse-proxy/#wenn-dem-proxy-nicht-vertraut-wird) |
| HSTS | `TESSERARR_HSTS_MAX_AGE` nicht gesetzt, leer oder eine ganze Zahl in Sekunden ist | es etwas anderes ist (`300s`, `-5`, ein Wort): dann wird kein `Strict-Transport-Security` gesendet, obwohl ein Wert gesetzt ist (warnt), siehe [Sicherheits-Header](/tesserarr/de/install/security-headers/) |
| Zeitfenster der Anmeldung | `TESSERARR_SIGN_IN_TIMEBOX_MS` länger ist als ein Passwort-Hash auf dieser Maschine plus 50 ms | nicht: eine fehlgeschlagene Anmeldung lässt sich dann an der Zeit von einem falschen Passwort unterscheiden (warnt) |

Das Ergebnis eines Laufs ist **Fehlgeschlagen**, wenn eine Prüfung fehlschlug, **Warnung**, wenn nur Warnungen bleiben,
sonst **In Ordnung**. Worker und Scheduler hinterlassen eine Marke im Cache (der Scheduler jede Minute, ein Worker bei
jedem Durchlauf, höchstens alle 30 Sekunden); eine Marke, die älter als 120 Sekunden ist, gilt als verschwunden. Seite
und Antworten enthalten keine Adresse, keinen Pfad und keinen Schlüssel.

### Auf der Konsole

```bash
docker compose run --rm --no-deps web artisan tesserarr:selftest          # eine Tabelle; Exit 0, solange keine Prüfung fehlschlug
docker compose run --rm --no-deps web artisan tesserarr:selftest --json    # ein JSON-Objekt für Skripte
```

Eine Warnung ändert den Exit-Code nicht, ein Fehlschlag macht ihn zu 1. `tesserarr:health --role=<web|worker|scheduler|reverb>`
gibt `ok` oder `fail: <Prüfungen>` für die Prüfungen aus, an denen diese Rolle hängt, und ist als Health-Check eines
Containers gedacht:

```yaml
healthcheck:
    test: ['CMD', 'php', '/app/artisan', 'tesserarr:health', '--role=worker']
    interval: 30s
```

Das Protokoll der Konsole steht auf der [Protokollseite](/tesserarr/de/admin/audit-log/): Jeder Befehl, der etwas
ändert, schreibt einen Eintrag mit der Herkunft *CLI*.
