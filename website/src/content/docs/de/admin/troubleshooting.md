---
title: Fehlersuche
description: Erste Prüfungen, wenn etwas nicht funktioniert.
---

| Anzeichen | Prüfe |
| --- | --- |
| Der Stack startet nicht | Die Logs des Containers `migrate`: Eine fehlgeschlagene Sicherung hält ihn vor jeder Migration an. |
| `migrate` meldet „Waiting for the database“ oder „The database did not become available“ | Es wartet je Anlauf bis zu 60 Sekunden auf PostgreSQL, zum Beispiel nach einem Neustart des ganzen Stacks. Reicht das nicht, prüfe `docker compose ps postgres` und dessen Logs, dann `docker compose up -d`. Ein falsches Passwort oder eine fehlende Datenbank beendet es sofort mit „The database cannot be used“. Eine unbekannte Ursache wird nur mit ihrem SQLSTATE genannt; der Grund steht in `docker compose logs postgres`. |
| `/up` antwortet mit `500` | Die Datenbank: Host, Port, Benutzer und Passwort unter [Konfiguration](/tesserarr/de/install/configuration/). |
| Ein Container endet sofort mit „needs TESSERARR_ROLE“ | Ein Prozess, der zur anderen Rolle gehört, zum Beispiel `worker` auf einem Satelliten. |
| Jede Anfrage scheint vom Proxy zu kommen | `TESSERARR_TRUSTED_PROXIES` nennt den Proxy, und der Proxy setzt `X-Forwarded-For`. Die Prüfung *Reverse Proxy* des Selbsttests warnt davor ([Details](/tesserarr/de/install/reverse-proxy/#wenn-dem-proxy-nicht-vertraut-wird)). |
| Eine Seite zeigt „Live getrennt“ | Die Live-Verbindung fehlt: [Prüfungen auf der Statusseite](/tesserarr/de/admin/status/#wenn-die-seite-live-getrennt-zeigt). |
| `413` bei einer Anfrage | Der Körper ist größer als 64 KiB, die Grenze jeder Adresse bis auf wenige (siehe [Reverse-Proxy](/tesserarr/de/install/reverse-proxy/)). |
| `400` bei jeder Anfrage über einen Proxy oder eine Gesundheitsprüfung | Die Kopfzeile `Host` ist weder der Host aus `APP_URL` noch in `TESSERARR_TRUSTED_HOSTS` eingetragen ([Konfiguration](/tesserarr/de/install/configuration/)). |
| `migrate` meldet „the backup directory is not writable“ | Der Sicherungsordner gehört einem anderen Benutzer als `10001`. Der Dienst `prepare` der [Compose-Vorlage](/tesserarr/de/install/getting-started/) stellt das ein. |
| `migrate` meldet „There is no database called tesserarr“ | Eine Datenbank wurde von Hand umbenannt oder entfernt. Die Ausgabe nennt die von einer Wiederherstellung aufgehobenen Datenbanken und den Befehl, der eine zurückbenennt. |
| Das Log meldet `database "tesserarr" is not currently accepting connections` | Eine Wiederherstellung läuft, oder eine wurde abgebrochen: [was zu tun ist](/tesserarr/de/admin/backups-and-upgrades/#wenn-eine-wiederherstellung-abgebrochen-wurde). |
| `migrate` meldet „Migration failed“ | `up` nicht wiederholen: [wenn eine Migration scheitert](/tesserarr/de/admin/backups-and-upgrades/#wenn-eine-migration-scheitert). |
| `prepare` oder `migrate` bricht mit „empty or still CHANGE_ME“ ab | Gib den genannten Variablen in der `.env` einen Wert ([Konfiguration](/tesserarr/de/install/configuration/)). Ist PostgreSQL schon mit `CHANGE_ME` gestartet, ändere auch dort das Passwort ([so](/tesserarr/de/install/configuration/#ein-passwort-oder-ein-reverb-geheimnis-ändern)). |
| Der Selbsttest schlägt bei *Gespeicherte Geheimnisse* oder *Schlüssel für personenbezogene Daten* fehl | Ein Schlüssel in der `.env` gehört nicht zu den Daten: [die Schlüssel prüfen](/tesserarr/de/admin/backups-and-upgrades/#die-schlüssel-prüfen). |
| Der WebSocket antwortet mit Fehler `4009` oder `4001` | `4009`: Die Seite wurde unter einer anderen Adresse als `APP_URL` geöffnet. `4001`: Der Schlüssel in der Anfrage ist nicht `REVERB_APP_KEY`. |
| Ein Satellit ist `unhealthy` | Kein Lebenszeichen wurde beantwortet: `docker compose logs tesserarr-satellite` auf dem Host des Satelliten ([Satellit](/tesserarr/de/install/satellite/#gesundheitsprüfung)). |
| Der Selbsttest schlägt bei *Queue-Worker*, *Scheduler* oder *Live-Updates* fehl | `docker compose ps`, dann `docker compose logs <dienst>` für `worker`, `scheduler` oder `reverb`; `docker compose restart <dienst>` startet ihn neu. |
| Die Anmeldung über OpenID Connect oder den Header-Wächter scheitert, oder der Anbieter ist ausgefallen | Melde dich mit Passwort oder Passkey an. Ein Konto ohne beides bekommt mit `docker compose exec web php artisan tesserarr:invite:recovery <benutzername>` wieder einen Zugang ([Einladungen](/tesserarr/de/admin/invitations/)). Beim Header-Wächter nennt das Log ein Grundwort ([Header-Anmeldung](/tesserarr/de/admin/login-methods/)). |
| Die Anmeldung über OpenID Connect endet auf der Anmeldeseite mit „hat nicht geklappt“, und das Log sagt `OIDC sign-in refused` mit dem Grund `token` | Das ID-Token wurde abgelehnt. Prüfe die Uhren beider Rechner, die Client-ID und das Signaturverfahren. Der Anbieter muss außerdem den `nonce` der Anfrage in das ID-Token schreiben, wie OpenID Connect es verlangt: Ein Token ohne ihn oder mit einem anderen Wert wird abgelehnt. |
| Eine Anmeldung über OpenID Connect oder Plex meldet „Der Anmeldedienst antwortet gerade nicht“ | Der Anbieter antwortet nicht oder erst nach Sekunden: prüfe ihn und den Netzweg dorthin. Damit der Rest von Tesserarr weiter antwortet, wartet nur ein Teil der Threads des Webservers auf Anbieter; weitere Anmeldungen werden nach kurzer Wartezeit abgewiesen, bis eine davon fertig ist. |

Diese Seite wächst mit jeder Version.

## Das hat zu lange gedauert und wurde abgebrochen

Eine Datenbankanweisung einer Seite oder API-Anfrage darf 20 Sekunden dauern. Dann bricht die Datenbank sie ab und die
Antwort ist `503` mit dieser Meldung; ein Formular kehrt damit zurück. Migrationen, Wiederherstellung, Warteschlange
und Zeitplaner haben diese Grenze nicht. Passiert es immer wieder, ist die Datenbank überlastet oder die Maschine für
die Größe des Katalogs zu langsam: Sieh in das Protokoll des Containers `web` (`SQLSTATE[57014]`) und danach, was die
Datenbank sonst gerade tut.

Hinter PgBouncer kann sich der Webserver zunächst nicht verbinden (`unsupported startup parameter in options:
statement_timeout`, in jedem Pool-Modus): Trage `ignore_startup_parameters = statement_timeout` in die `pgbouncer.ini`
ein; die 20-Sekunden-Grenze gilt dort dann nicht.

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
