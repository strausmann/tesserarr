---
title: Statusseite
description: Wie die Verbindungen geantwortet haben, wie die Seite aktuell bleibt und was zu tun ist, wenn sie auf Abfragen zurückfällt.
---

Die Statusseite (**Status** in der Navigation, braucht das Recht `status.view`) zeigt, wie es dieser Instanz geht: die
[Satelliten](/tesserarr/de/install/satellite/) und die Dienste ([Verbindungen](/tesserarr/de/admin/connections/)) mit
ihrem Zustand, einen Knopf, der alle Dienste testet, den Selbsttest und die Datenbanksicherungen vor Migrationen. Auf
dem Handy sind die Tabellen Listen aus Zeilen; jede Zeile öffnet ihre Seite.

## Satelliten und Dienste

| Abschnitt | Was jede Zeile sagt |
| --- | --- |
| **Satelliten** | Name, Zustand (**Online**, **Verzögert**, **Offline** oder **Wartet auf erste Meldung**), wann er sich zuletzt meldete, seine Version und, für ein Konto mit `shares.manage`, die Medienfreigaben, die über ihn lesen (die anderen bekommen weder die Namen noch eine Zahl). Ein Satellit ist nach 90 Sekunden ohne Lebenszeichen verzögert und nach 10 Minuten offline. Wer Satelliten verwalten darf, bekommt zusätzlich den Link **Öffnen**; die Seite selbst zeigt kein Token, keine Wurzel und keinen Auftrag. |
| **Dienste** | Name und Art, der Zustand des letzten Tests (eine Form und ein Wort, nie nur Farbe), die gemeldete Version, welcher Satellit geprüft hat (**Zentrale**, wenn die Instanz selbst prüfte), wann zuletzt geprüft wurde, und der Link **Öffnen** für ein Konto, das auch Verbindungen sehen darf. |

### Alle testen

**Alle testen** (auf dem Handy **Alle Dienste testen**) testet jede Verbindung nacheinander im Hintergrund. Der Knopf ist
für ein Konto mit dem Recht `connections.manage`; andere sehen ihn nicht. Ein Lauf endet vor seinem nächsten Schritt,
wenn das Konto, das ihn gestartet hat, gesperrt oder wiederhergestellt wird oder dieses Recht verliert.

- Ein Lauf zur Zeit, vom Klick bis zu seinem Ende: Der Knopf ist sofort für alle zu, und eine zweite Anfrage wird
  abgelehnt (HTTP 409). Die Seite antwortet gleich auf den Klick (**Der Test wird gestartet …**), sagt dann, dass der Lauf
  auf seinen Start wartet oder wie weit er ist (**Prüfe Dienst 2 von 5 …**); die Zeile, die gerade geprüft wird, sagt
  **Wird geprüft …**, die folgenden Zeilen sagen **Ausstehend**. Erlaubt sind 6 Anfragen pro Minute, gezählt nur für diesen Knopf
  (`connections.test_all`); darüber hinaus sagt die Seite neben dem Knopf, wie lange du warten sollst (**Zu viele
  Anfragen in kurzer Zeit. Versuche es in etwa 40 Sekunden erneut.**), als Hinweis und nicht als gescheiterter Start.
- Jeder Dienst ist ein kurzer Auftrag auf der Warteschlange des `worker`-Containers, der auch die Mails verschickt; ein
  Lauf wartet also nicht hinter dem Scan eines Ordners, der eine Stunde dauert. Der Beginn jedes Schritts wird den
  offenen Seiten aus dem Schritt selbst gemeldet (so sagt die Zeile **Wird geprüft …**, solange sie geprüft wird); der
  Beginn des Laufs und sein Ende gehen als ein weiterer kurzer Auftrag. Ein Live-Server, der nicht antwortet, hält einen
  Worker höchstens eine Sekunde; hat er einmal eine Meldung nicht angenommen, sendet der Lauf keine weiteren
  Schritt-Meldungen, ein stummer Server kostet den Lauf also eine Sekunde und nicht eine je Schritt. Ein Lauf, dessen erster Schritt nach 30 Minuten nicht begonnen hat oder dessen letzter Schritt älter als 3 Minuten
  ist, wird aufgegeben, **wenn sein nächster Schritt nicht mehr in der Warteschlange steht**: Ein Schritt, der hinter
  einem großen Mailversand wartet, wird abgewartet, höchstens 50 Minuten. Die Seite sagt dann **Der Test ist nicht
  gestartet. Starte ihn noch einmal.** oder **Der Test wurde abgebrochen: 2 von 5 Diensten sind geprüft.**, und der
  Knopf ist frei. Auch eine neue Anfrage räumt einen aufgegebenen Lauf ab.
- Ein Dienst, der sich nicht testen lässt, hält die anderen nicht auf; seine Zeile zeigt den Fehler wie nach einem
  einzelnen Test.
- Jeder Test wird gespeichert und protokolliert wie ein einzelner Test (`connection.test`); die Anfrage, die den Lauf
  startet, ist ein weiterer Protokolleintrag (**Test aller Dienste gestartet**) mit der Zahl der Dienste.

## Live-Aktualisierung

Die Startseite und die Statusseite folgen Änderungen ohne Neuladen. Ändert ein Verbindungstest einen Zustand, meldet sich ein Satellit nach
einer Pause, wird still oder beendet einen Auftrag, kündigt die Zentrale das an, und eine offene Seite fragt den Server
nach den Zeilen, die sie zeigt.

Neben dem Titel (auf dem Handy in der Kopfleiste, kurz: **Live**, **Verbinde …**, **Getrennt**) steht, wie die Seite aktuell bleibt. Schlägt die letzte Aktualisierung fehl (kein Netz, ein Serverfehler), behält die Seite, was sie zeigt, und sagt es mit der Zeit dieser Daten, bis eine Aktualisierung gelingt:

| Anzeige | Bedeutung |
| --- | --- |
| **Live** | Die Seite hält eine Verbindung zum WebSocket-Server (Reverb). Eine Änderung erscheint nach ein bis zwei Sekunden. Ein Herzschlag, der keinen Zustand ändert, bewegt „zuletzt gesehen“ und die Version; die Seite fragt danach einmal pro Minute. |
| **Verbinde …** | Die erste Verbindung wird aufgebaut. |
| **Live getrennt** | Es gibt keine Verbindung, oder die Instanz hat kein Reverb eingerichtet. Die Seite fragt den Server alle 30 Sekunden. Ist die Verbindung zurück, holt sie einmal nach, was sie verpasst hat. |

Was zwischen dem Lesen einer Seite durch den Server und ihrem Abonnieren des Kanals gemeldet wird, ginge sonst bis zur
nächsten Meldung oder zur Anfrage einmal pro Minute verloren. Der Server zählt deshalb seine Meldungen: Die Seite wird
mit dem Zählerstand gelesen, und die Antwort auf das Abonnieren (die Kanal-Autorisierung) trägt den Stand noch einmal.
Nur wenn beide abweichen, fragt die Seite einmal nach. Im Normalfall sind sie gleich, und die Seite stellt keine
zusätzliche Anfrage.

Über den Socket laufen nur Kennungen und Zustände, nie eine Adresse, ein Ordnername, ein Pfad oder ein Schlüssel. Jede
Seite liest ihre Zeilen neu vom Server, sie zeigt also, was der Server für das angemeldete Konto listet.

Die Kanäle sind privat. `private-status` braucht `status.view` (er trägt Änderungen von Verbindungen und Satelliten und die Schritte von „Alle testen“), `private-satellites` braucht `satellites.manage`; die
Instanz prüft bei jedem Abonnieren die angemeldete Sitzung. Ein Satellit spricht nie mit dem WebSocket-Server: Er ruft
die API, und die Zentrale kündigt das Ergebnis an.

## Wenn die Seite „Live getrennt“ zeigt

| Prüfe | Warum |
| --- | --- |
| Ein Container `reverb` läuft, `REVERB_APP_KEY` und `REVERB_APP_SECRET` sind gesetzt | Ohne den Schlüssel bekommt die Seite keine Live-Einstellung. Siehe [Konfiguration](/tesserarr/de/install/configuration/#live-aktualisierung-reverb). |
| Der Container `web` erreicht `reverb:8081`, oder `REVERB_UPSTREAM` nennt die Adresse | Der Webserver leitet `/app` dorthin weiter. |
| `REVERB_HOST`, `REVERB_PORT` und `REVERB_SCHEME` in `web` und `worker` nennen den Container `reverb` | Die Anwendung kündigt Reverb im Netz des Stacks an. |
| Ein Container `worker` läuft | Die Ankündigungen liegen in der Warteschlange; der Worker schickt sie weiter. |
| `APP_URL` (oder `REVERB_ALLOWED_ORIGINS`) nennt die Adresse, unter der die Seite geöffnet ist | Reverb nimmt einen Socket nur von diesem Ursprung an: Schema, Host und Port. |

Die Seite arbeitet auch ohne Socket weiter; nur die Verzögerung wächst.

## Die Startseite

Die Startseite zeigt drei Abschnitte, jeden nur einem Konto, das ihn sehen darf; der Server entscheidet, und ein
Abschnitt, den das Konto nicht sehen darf, wird gar nicht gesendet, es verlässt also kein Name und keine Zahl davon den
Server.

| Abschnitt | Braucht | Zeigt |
| --- | --- | --- |
| **Zustand** | `status.view` | Die Satelliten und die Verbindungen mit ihrem Zustand, live wie die Statusseite. Auf dem Handy: Zahlen (online, verzögert, offline; OK, Fehler, noch nicht geprüft), darunter, wie viele Satelliten sich noch nicht gemeldet haben (sie stehen in keiner Zahl), und die fehlgeschlagenen Verbindungen mit Namen, höchstens drei und dann **und n weitere** mit dem Link zur Statusseite. |
| **Offene Einladungen** | `users.view` und (`invitations.create` oder `invitations.revoke`) | Die fünf neuesten offenen Einladungen mit Absender, Restdauer und Herkunft und die Zahl der übrigen, mit dem Link zur Benutzerseite. Dieselbe Regel wie die Liste auf der Benutzerseite: Notizen, Empfänger und Absender sehen genau die, die diese Liste sehen dürfen (`users.view` und eines der beiden Einladungsrechte). Das gilt für diese Listen: Das [Protokoll](/tesserarr/de/admin/audit-log/) nennt allen mit `audit.view` die Konten, die beim Ausstellen und Widerrufen einer Einladung beteiligt sind. Ohne das Recht wird der Abschnitt gar nicht gesendet. |
| **Zuletzt im Protokoll** | `audit.view` | Die fünf neuesten Einträge, formuliert wie im [Protokoll](/tesserarr/de/admin/audit-log/), ohne Einzelheiten des Eintrags. Link zum ganzen Protokoll. |

Ein Abschnitt ohne Inhalt sagt, was fehlt, statt leer zu bleiben. Ein Konto ohne eines dieser Rechte sieht einen Hinweis,
dass es für seine Rolle nichts zu zeigen gibt.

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
| Gespeicherte Geheimnisse | `APP_KEY` (oder einer aus `APP_PREVIOUS_KEYS`) jedes damit gespeicherte Geheimnis öffnet: Schlüssel der Verbindungen, Client-Secrets der Anmeldeanbieter, zweite Faktoren; ist nichts gespeichert, sagt die Prüfung, dass es nichts zu prüfen gibt | eines sich nicht entschlüsseln lässt (schlägt fehl und nennt die Spalte), siehe [Ohne die Schlüssel](/tesserarr/de/admin/backups-and-upgrades/#ohne-die-schlüssel) |
| Schlüssel für personenbezogene Daten | `TESSERARR_PII_KEY` jede gespeicherte Adresse, jeden PGP-Schlüssel, jede Notiz und jeden Wert des Mail-Kontos öffnet und der Blind-Index-Schlüssel die gespeicherten Adressen findet; ist nichts gespeichert, sagt die Prüfung das | ein Wert sich nicht entschlüsseln lässt oder eine Adresse nicht gefunden wird (schlägt fehl und nennt die Spalte) oder die Schlüssel abgelehnt werden |
| Passkey-Host | die Relying-Party-ID der Host von `APP_URL` oder eine übergeordnete Domain ist, ebenso der Host jedes erlaubten Ursprungs | nicht: Passkeys funktionieren dann nicht (schlägt fehl); `APP_URL` ist nicht https (warnt) |
| Reverse Proxy | kein Hinweis auf einen Proxy, dem nicht vertraut wird | Anfragen mit `X-Forwarded-For` kommen weiter von einer privaten Adresse, die `TESSERARR_TRUSTED_PROXIES` nicht nennt (warnt): siehe [Reverse Proxy](/tesserarr/de/install/reverse-proxy/#wenn-dem-proxy-nicht-vertraut-wird) |
| HTTPS | in den letzten 15 Minuten keine Anfrage für den Host einer https-`APP_URL` als http ankam | eine kam an (warnt): Der Proxy sagt nicht, dass der Besucher https nutzt, oder ihm wird darin nicht vertraut, oder jemand öffnet die Seite über http, siehe [das Sitzungs-Cookie](/tesserarr/de/install/configuration/#das-sitzungs-cookie) |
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

## Die Instanz überwachen

Tesserarr schlägt von sich aus keinen Alarm. Diese Prüfungen von außen decken das ab:

| Was | Wie | Alarm, wenn |
| --- | --- | --- |
| Die Weboberfläche | dein Monitoring (zum Beispiel Uptime Kuma) ruft jede Minute `https://media.example.org/up` auf | die Antwort nicht `200` mit `ok` ist |
| Datenbank, Worker, Scheduler, Reverb, Schlüssel | `docker compose exec -T web php artisan tesserarr:selftest --json` per cron | der Rückgabewert nicht 0 ist |
| Verbindungen (Sonarr, Radarr, Prowlarr, Plex, Syncthing) | `docker compose exec -T web php artisan tesserarr:connection:test --all` per cron | der Rückgabewert nicht 0 ist |
| Satelliten | dein Monitoring beobachtet die Gesundheit des Satelliten-Containers ([Satellit](/tesserarr/de/install/satellite/#gesundheitsprüfung)) | er `unhealthy` ist |
| Mailversand | `docker compose exec -T web php artisan tesserarr:selftest --json`, Prüfung `worker` | ihr Zustand `warn` ist: Eine Mail wurde endgültig angehalten. Eine Warnung lässt den Rückgabewert bei 0 |
| Anmeldeanbieter (OpenID Connect, Header-Wächter) | dein Monitoring fragt den Anbieter selbst ab; Tesserarr prüft ihn nicht | der Anbieter nicht antwortet |
| Deine eigenen [Sicherungen](/tesserarr/de/admin/backups-and-upgrades/#sicherung-erstellen) | `find /srv/backups -name '*.dump' -mtime -1 -size +0` | nichts ausgegeben wird |

Zum Beispiel eine Crontab-Zeile, die ins Systemprotokoll schreibt, wenn etwas scheitert:

```text
*/10 * * * * cd /opt/tesserarr && docker compose exec -T web php artisan tesserarr:selftest --json > /dev/null || logger -p user.err "tesserarr selftest failed"
```

Die Container des Stacks haben außerdem Gesundheitsprüfungen: `docker compose ps` zeigt jeden Dienst als `healthy`.

```bash
docker compose ps --format "table {{.Service}}\t{{.Status}}"
```

```text
SERVICE     STATUS
postgres    Up 2 days (healthy)
reverb      Up 2 days (healthy)
scheduler   Up 2 days (healthy)
web         Up 2 days (healthy)
worker      Up 2 days (healthy)
```

Ein Container, der `unhealthy` ist, wird nicht von selbst neu gestartet; lies `docker compose logs <dienst>`.

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    database       The database answers.
OK    migrations     Every migration of this release has run.
...
Result: ok
```
