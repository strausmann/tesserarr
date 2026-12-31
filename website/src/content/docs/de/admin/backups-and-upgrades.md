---
title: Sicherungen und Aktualisierungen
description: Eine Installation sichern, aktualisieren, zurückrollen und wiederherstellen, und was ohne die Schlüssel verloren ist.
---

Die Befehle laufen im Ordner mit `compose.yaml` und `.env`, siehe [Erste Schritte](/tesserarr/de/install/getting-started/).

## Was du sicherst

| Was | Enthält |
| --- | --- |
| Ein Datenbank-Dump | Konten, Freigaben, Regeln, Verbindungen, Einstellungen, das Protokoll |
| `.env` (und `tunnel.env`, falls du eine hast) | die Schlüssel, ohne die Teile des Dumps nicht lesbar sind |
| `compose.yaml` und `compose.override.yaml` | deine Änderungen am Stack |
| `./data/backups` | die Dumps, die Tesserarr vor Migrationen schreibt |

Eine Dateikopie von `./data/postgresql`, gezogen während PostgreSQL läuft, ist keine Sicherung. Von deinen Medien
behält Tesserarr keine Kopie.

## Sicherung erstellen

```bash
docker compose exec -T postgres pg_dump --format=custom -U tesserarr tesserarr > tesserarr.dump
docker compose exec -T postgres pg_restore --list < tesserarr.dump
```

Der zweite Befehl liest die Datei wieder ein. Seine Ausgabe beginnt so:

```text
;
; Archive created at 2026-12-29 22:16:10 UTC
;     dbname: tesserarr
```

Ein Dump enthält die ganze Datenbank. Bewahr ihn so sicher auf wie den Server und außerhalb des Servers.

Tesserarr zieht nur vor einer Migration einen Dump, plane also eigene. Diese Zeile für `crontab -e` schreibt jede Nacht
einen (beide Ordner ersetzen; `%` heißt in einer Crontab `\%`):

```text
30 3 * * * cd /opt/tesserarr && docker compose exec -T postgres pg_dump --format=custom -U tesserarr tesserarr > /srv/backups/tesserarr-$(date +\%F).dump
```

Am nächsten Morgen zeigt `ls -l /srv/backups` die Datei des Tages mit einer Größe über null.

## Aktualisieren

Eine Aktualisierung ist ein neuer Image-Tag. PostgreSQL ist in der `compose.yaml` festgelegt: Ändert ein Release die Datei, übernimm auch die neue. Setz `TESSERARR_IMAGE_TAG` in der `.env`, dann:

```bash
docker compose up -d --wait
docker compose logs migrate
```

Stehen Migrationen an, meldet das Log:

```text
Backup written: pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump (102786 bytes)
...
  2026_12_23_100000_allow_audit_retention_prune .................. 8.60ms DONE
```

Steht nichts an, meldet es `Nothing to migrate; no backup written.`

Der einmalige Container `migrate` führt `artisan tesserarr:migrate` aus, bevor die anderen starten:

1. Stehen Migrationen an, schreibt er zuerst eine Sicherung mit `pg_dump` nach `./data/backups` und behält die
   neuesten, so viele wie unter den [allgemeinen Einstellungen](/tesserarr/de/admin/settings/) steht (standardmäßig fünf;
   `TESSERARR_BACKUP_KEEP` überschreibt es).
2. Schlägt die Sicherung fehl oder ist sie leer, hört er auf, ohne zu migrieren. Eine leere Datenbank, beim ersten
   Start, braucht keine.
3. Erst dann migriert er.

Vor all dem wartet er auf den Datenbankserver, jeweils bis zu 60 Sekunden, denn ein Neustart aller Container auf einmal (eine
Stack-Verwaltung, ein Neustart des Hosts) hält ihre Reihenfolge nicht ein. Geht die Verbindung vor der ersten Migration
verloren, fängt er von vorn an, insgesamt drei Anläufe. Eine Sicherung zählt nur, wenn die Sperre bis zum Ende des Dumps
gehalten wurde; sonst wird sie verworfen. Ein neuer Anlauf sichert erneut und ersetzt die Sicherung, die dieser Lauf vorher
geschrieben hat, damit ältere Sicherungen bleiben; sind dazwischen andere Migrationen gelaufen, bleibt auch diese erhalten.
Sobald eine Migration begonnen hat, versucht er nichts ein zweites Mal.

Was ein startender Server antwortet, wird am SQLSTATE oder an den englischen Meldungen von PostgreSQL, libpq und
PgBouncer erkannt. Bei übersetzten Servermeldungen oder hinter einem Pooler mit eigenen Meldungen kann der Lauf sofort
enden statt zu warten; `migrate` erwartet eine direkte Verbindung zu PostgreSQL.

Die Version im Dateinamen ist die Version, die gerade migrieren wollte. Der Dump enthält also den Stand **davor**.

## Wenn eine Migration scheitert

`docker compose up` bricht mit einem Fehler bei `migrate` ab, und die anderen Container starten nicht mit der neuen
Version. `docker compose logs migrate` endet so:

```text
Migration failed (Illuminate\Database\QueryException); the backup pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.83.dump is kept.
Backups, complete ones first:
  pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.83.dump  taken 2026-12-29 22:15:07 UTC  complete
To go back: tesserarr:restore <name>. Everything entered after the time that backup was taken is missing then.
```

Wiederhol `up` nicht immer wieder: Die Datenbank kann halb migriert sein. Du kannst

- [zurückrollen](#zurückrollen) auf eine vollständige Sicherung und die vorherige Version, oder
- auf eine reparierte Version warten und auf sie aktualisieren.

Steht in der Liste keine vollständige Sicherung, heißt die letzte Zeile stattdessen `There is no complete backup`: Eine
dieser Sicherungen einzuspielen bringt die halb fertige Aktualisierung zurück. Aktualisiere auf eine reparierte Version
oder geh mit einem [eigenen Dump](#sicherung-erstellen) von vor der Aktualisierung zurück.

**Vollständig oder halb fertig.** Am Ende jedes Laufs, nach dem nichts mehr zu migrieren ist, hält `migrate` in der
Datenbank fest, welche Migrationen gelaufen sind. Eine Sicherung ist *vollständig* (`complete`), wenn die Datenbank zu
diesem Eintrag passt. Nach einer auf halbem Weg abgebrochenen Aktualisierung passt sie nicht: Spätere Sicherungen enden
auf `-mid-upgrade.dump`, und nur die neueste davon bleibt erhalten. Sie verdrängt nie eine vollständige. Ein Lauf, nach
dem nichts mehr zu migrieren ist, hält den Stand neu fest, auch ein Lauf der vorherigen Version auf einer halb
migrierten Datenbank: Ab dann gilt dieser Stand wieder als vollständig.

Eine Datenbank ohne diesen Eintrag, etwa aus einer früheren Vorabversion, gilt als vollständig, und das Log sagt das.

## Zurückrollen

Migrationen gehen nur vorwärts. Um nach einer Aktualisierung mit Migration zurückzugehen, spielst du eine Sicherung von
vor der Migration ein und startest das **vorherige** Image. Alles, was nach dem Zeitpunkt der Sicherung eingegeben
wurde, ist weg. Was seitdem entzogen wurde, kommt nicht einfach zurück, siehe
[was eine Wiederherstellung beendet und übernimmt](#was-eine-wiederherstellung-beendet-und-übernimmt).

Halt die Anwendung an und liste die Sicherungen, solange `TESSERARR_IMAGE_TAG` noch die neue Version nennt:

```bash
docker compose stop web worker scheduler reverb
docker compose run --rm --no-deps migrate artisan tesserarr:restore
```

```text
+---------------------------------------------------------------+-------------------------+----------+
| Backup                                                        | Taken                   | State    |
+---------------------------------------------------------------+-------------------------+----------+
| pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump | 2026-12-29 22:15:07 UTC | complete |
+---------------------------------------------------------------+-------------------------+----------+
```

Die vollständigen stehen zuerst, die neueste oben. Nimm die neueste von vor der Aktualisierung, die du rückgängig machen
willst:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump
```

```text
Restoring pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump into a new database …
Restored pre-migrate-20261229T221507.454927Z-b808d6cf-0.1.0-rc.82.dump. The database as it was is kept as tesserarr_before_20261230120000.
Once everything is fine you can remove it: docker compose exec postgres dropdb -U tesserarr tesserarr_before_20261230120000
Ended in the restored database: 3 session(s), 1 open invitation(s), 0 confirmation link(s), 0 pending request(s), 0 waiting mail(s).
Everybody has to sign in again.
Taken over from the current database:
  API token revoked again: #12 "old laptop" (account #3)
  Satellite revoked again: #2 "cellar"
```

Der Befehl liest die Datei zuerst und schreibt in eine neue Datenbank. Erst wenn das geklappt hat, benennt er die
benutzte Datenbank um und setzt die neue an ihre Stelle, beides in einem Schritt. Von Anfang bis Ende nimmt die
Datenbank keine Verbindung an, und weder `migrate` noch eine zweite Wiederherstellung kann laufen. Ein falscher Name,
eine beschädigte Datei oder eine gescheiterte Wiederherstellung lassen die benutzte Datenbank unverändert. Scheitert
`pg_restore`, zeigt der Befehl die letzten Fehlerzeilen, ohne die darin zitierten Werte, und sagt, was als Nächstes zu
tun ist.

Setz dann `TESSERARR_IMAGE_TAG` auf den vorherigen Tag zurück. Hast du mit der Aktualisierung die `compose.yaml`
ersetzt, leg auch die vorherige Datei zurück: Ein älteres Image startet mit einer neueren Datei womöglich nicht. Der
Dienst `reverb` eines Images von vor der aktuellen Datei braucht zum Beispiel den Anwendungsschlüssel, den die aktuelle
Datei ihm nicht mehr gibt. Dann:

```bash
docker compose up -d --wait
docker compose logs migrate
```

Das Log meldet `Nothing to migrate; no backup written.` Lief bei der Aktualisierung keine Migration, reichen der
vorherige Tag mit seiner `compose.yaml` und `docker compose up -d --wait`.

Läuft alles, entferne die aufgehobene Datenbank mit dem Namen aus der Ausgabe:

```bash
docker compose exec postgres dropdb -U tesserarr tesserarr_before_20261230120000
```

Benennst du die aufgehobene Datenbank von Hand zurück, statt mit dem Befehl eine Sicherung einzuspielen, kommen alte
Anmeldungen, Links, Token und Sperren so zurück, wie sie damals waren, und nichts gleicht sie ab. Führ dann vor dem
Start der Anwendung `docker compose run --rm --no-deps migrate artisan tesserarr:restore --after-manual-restore` aus, um
Sitzungen und offene Links zu beenden, und widerrufe und sperre danach von Hand, was du seitdem widerrufen oder gesperrt
hattest. Auch die PGP-Schlüssel sind dann die der Sicherung: Prüf sie von Hand.

### Was eine Wiederherstellung beendet und übernimmt

Eine Sicherung hält den Stand eines Zeitpunkts fest. Ohne Weiteres käme beim Einspielen jeder seitdem widerrufene Token
und jedes seitdem gesperrte Konto zurück. Deshalb gleicht der Befehl die neue Datenbank ab, bevor er sie in Betrieb
nimmt.

In der wiederhergestellten Datenbank beendet er immer:

- jede Sitzung und jedes "Angemeldet bleiben", egal wo Sitzungen gespeichert sind: Alle melden sich neu an,
- offene Einladungen, Wiederherstellungs- und Einrichtungslinks,
- Links zum Bestätigen einer Adresse, die darauf wartenden Adresswechsel, Anfragen zum Verknüpfen einer Identität
  und noch wartende Mails.

Danach vergleicht er mit der bisher benutzten Datenbank, die er nur liest und vollständig liest, bevor die Sicherung
geladen wird, und übernimmt:

- seit der Sicherung widerrufene API-Token und Satelliten,
- seit der Sicherung gesperrte Konten,
- seit der Sicherung entfernte Konten: Sie kommen gesperrt zurück,
- seit der Sicherung abgeschaltete oder entfernte Anmeldemethoden und Anmeldeanbieter sowie Anbieter, deren Aussteller
  (Issuer) seitdem geändert wurde: Sie werden abgeschaltet.

Im Zweifel entscheidet der Vergleich für weniger Zugriff: Ein Token, Satellit oder Konto, das in der Sicherung steht und
in der aktuellen Datenbank fehlt, gilt als widerrufen oder entfernt, auch wenn das daher kommt, dass du zuvor eine ältere
Sicherung eingespielt hast. Er lässt die Instanz nie ohne Betreiber. Würden alle aktiven Betreiber gesperrt, bleibt genau
einer offen, und der Befehl nennt ihn: Prüf sofort sein Passwort, seine zweiten Faktoren und Identitäten. Er nimmt
einen, der sich mit dem anmelden kann, was heute eingeschaltet ist; nur wenn es keinen gibt, einen, für den ein Weg
anbleiben muss. Beides wird beurteilt, nachdem die Wege, die eine Wiederherstellung abgeschaltet hat, wieder aus sind:
Ein Weg, mit dem sich niemand mehr anmelden kann, zählt nicht. Darunter bevorzugt er ein Konto, das es noch gibt, dann
das zuletzt gesehene.

Eine Methode oder ein Anbieter bleibt nur dann an, mit Warnung, wenn es der letzte Weg ist, auf dem sich ein Betreiber
anmelden kann. Kann sich nach der Wiederherstellung kein Betreiber anmelden, sagt der Befehl das und nennt den Weg
zurück:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:invite:recovery --id=3
```

Häng `--enable-password` oder `--enable-passkey` an, wenn der Befehl es vorschlägt: Ein Wiederherstellungslink setzt
ein Passwort oder einen Passkey, eines von beiden muss also eingeschaltet sein, und ein Konto mit zweitem Faktor braucht
Passkeys (siehe unten). Die Anmeldemethode wird nur eingeschaltet, wenn der Link auch ausgestellt wird.

**PGP-Schlüssel.** Der Schlüssel aus der Sicherung bleibt nur, wenn das Konto heute denselben hat. Hat es heute einen
anderen, wird dieser übernommen und erneut geprüft. Lässt sich der heutige Schlüssel nicht übernehmen (nicht lesbar,
abgelaufen, widerrufen), hat das wiederhergestellte Konto keinen Schlüssel und **bekommt keine Post, bis es wieder einen
hinterlegt hat**, egal was die Einstellung für Konten ohne Schlüssel sagt. Die Kontoseite weist darauf hin. Dort
hinterlegt der Inhaber einen Schlüssel; wo Mail ohne Schlüssel verschickt wird, kann er auch nach einer frischen
Bestätigung ohne Schlüssel weitermachen. Wo sie nicht verschickt wird, hilft nur ein Schlüssel. Auch die Seite des Kontos
unter Benutzer zeigt den Hinweis. Ein seit der
Sicherung entfernter Schlüssel bleibt entfernt. Auch der Schlüssel eines seitdem entfernten Kontos kommt nicht zurück,
und Post an dieses Konto wird genauso zurückgehalten. Der Befehl nennt jedes betroffene Konto. Wird Post ohne Schlüssel heute zurückgehalten, bleibt es dabei, egal was die Sicherung sagt.

**Konto-Adressen.** Die bestätigte Adresse der Sicherung bleibt nur, wenn das Konto heute dieselbe hat. Hat es heute eine
andere, wird diese übernommen. Hat es heute keine (entfernt, freigegeben oder das Konto seitdem entfernt), hat auch das
wiederhergestellte Konto keine. Eine Adresse, die nicht verglichen werden kann, gilt nicht mehr als bestätigt. So nutzt
weder ein Wiederherstellungslink noch eine automatische Zuordnung eine frühere Adresse. Der Befehl nennt jedes betroffene
Konto, nie eine Adresse; diese Person bestätigt auf der Kontoseite erneut eine Adresse.

**Nach einer Wiederherstellung stillgelegte Anmeldungen.** Was ein Wiederherstellungs-Link stillgelegt hat, wird nie wieder
eingeschaltet: stillgelegt ist, was heute oder in der Sicherung stillgelegt ist, auch wenn die Person es seitdem wieder
erlaubt hat (der Befehl nennt diese Konten). Wurde erst nach der Sicherung stillgelegt, ist auch ein Passwort, Passkey oder eine verknüpfte Anmeldung der Sicherung stillgelegt, die das Konto
heute nicht mehr hat. Ein Weg, der noch auf den zweiten Faktor wartet, wartet weiter, wenn die Sicherung ihn enthält.
Bleibt einem Konto kein Weg, sagt der Befehl das und nennt den Befehl für einen Wiederherstellungs-Link; er schaltet
nichts ein.

**Ein Betreiber ohne seinen zweiten Faktor.** Hat sich Passkey oder Authenticator-App eines Betreibers seit der
Sicherung geändert oder kommt niemand hinein, löse einen Wiederherstellungslink mit einem **neuen Passkey ein, nicht
mit einem Passwort**: Ein Passwort ersetzt keinen zweiten Faktor. Ist die Passkey-Anmeldung aus, nennt der Befehl
`--enable-passkey`; damit wird sie zusammen mit dem Link eingeschaltet. Danach entfernst du den alten Faktor und
richtest auf der Kontoseite einen neuen ein.

Manches kommt zurück und wird **nicht** geändert, denn vielleicht stellst du wieder her, um genau das rückgängig zu
machen. Der Befehl listet es je Konto auf, mit dem Befehl oder der Seite zum Entfernen:

- seit der Sicherung entfernte oder ersetzte Passkeys, Authenticator-Apps und Anmeldeidentitäten,
- seitdem geänderte Passwörter und benutzte Wiederherstellungscodes,
- ein seit der Sicherung eingerichteter zweiter Faktor, der jetzt fehlt: Das Konto meldet sich wieder ohne an,
- seitdem entfernte Zugriffsregeln und solche, die seitdem unwirksam wurden, weil ihr Ordner fehlte,
- seitdem entzogene Rollen und Rechte,
- strengere Regeln zum zweiten Faktor: zweiter Faktor für alle, wie weit einer Anmeldemethode oder einem Anbieter
  vertraut wird, Verknüpfen von Konten über die E-Mail-Adresse.

Vorgeschlagene Befehle nennen Konten und Regeln nur mit ihrer Nummer, du kannst sie also unverändert kopieren:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:user:lock --id=3
docker compose run --rm --no-deps migrate artisan tesserarr:grant:set --rule=7 --remove
```

So siehst du dieselbe Liste vorher, ohne etwas zu ändern und während die Anwendung läuft:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore <Datei> --dry-run
```

Das Ergebnis steht außerdem als Eintrag im [Protokoll](/tesserarr/de/admin/audit-log/) der wiederhergestellten
Datenbank.

**Danach von Hand prüfen.** Bis auf die Einstellung zu Mails ohne Schlüssel (siehe oben) gilt: Einstellungen der Freigaben, Verbindungen und ihre Schlüssel, Mail-Einstellungen und
allgemeine Einstellungen werden nicht verglichen: Was du seit der Sicherung geändert hast, ist wieder wie damals. Was
nach der Sicherung angelegt wurde, etwa Konten, Token oder Satelliten, ist weg und muss neu angelegt werden.

### Wenn die aktuelle Datenbank nicht verglichen werden kann

Der Befehl lehnt ab und ändert nichts, wenn die benutzte Datenbank keine Konten enthält, nicht lesbar ist oder zu einer
anderen Installation gehört (jede Installation hat eine eigene Nummer, die mit ihren Sicherungen mitwandert). Er bricht
auch ab, wenn die Verbindung beim Lesen der Datenbank abreißt; starte ihn dann erneut. Eine Sicherung aus der Zeit, als
Installationen noch keine Nummer hatten, lehnt er ebenfalls ab, wenn sie kein Konto, keinen Token und keinen Satelliten
mit der benutzten Datenbank gemeinsam hat, wie nach einem Umzug.

Ist das erwartet, etwa weil die Datenbank beschädigt ist oder du eine Sicherung in eine neu eingerichtete Installation
bringst, dann sag es:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore <Datei> --without-comparison
```

Keine Konto-Adresse bleibt dabei bestätigt, weil keine verglichen werden kann: Alle bestätigen ihre Adresse neu. Dasselbe
gilt nach `--after-manual-restore`.

Dann wird nichts übernommen: Seit der Sicherung widerrufene, gesperrte oder entfernte Token, Satelliten und Konten sind
zurück, und es gelten die PGP-Schlüssel der Sicherung, auch ein seitdem ersetzter oder entfernter. Der Befehl markiert
jeden Schlüssel als ungeprüft und nennt, wie viele Konten einen haben und was `mail.without_key` sagt.
Geh all das von Hand durch.

### Wenn die Verbindung zum Datenbankserver abreißt

Startet der Server während einer Wiederherstellung neu oder beendet er die Sitzung, verbindet sich der Befehl neu (bis
zu einer halben Minute lang), öffnet die Datenbank und sagt, wie es steht:

```text
Restore failed: pg_restore exited with code 1.
The database in use is unchanged and open.
```

Er meldet `The databases were swapped all the same`, wenn die Verbindung nach dem Tausch abgerissen ist. Hat inzwischen
eine andere Wiederherstellung oder `migrate` begonnen, sagt er das und überlässt ihr die Datenbank. Kommt der
Server nicht zurück, nennt er die gesperrte Datenbank und den Befehl, der sie öffnet:

```text
The database server does not answer. The database tesserarr may be closed for new connections, and the half loaded copy tesserarr_restore_20261230120000 may be left.
```

```bash
docker compose exec postgres psql -U tesserarr -d postgres -c 'alter database "tesserarr" allow_connections true'
```

### Wenn eine Wiederherstellung abgebrochen wurde

Eine mitten im Lauf gestoppte Wiederherstellung (Strg+C, Neustart des Hosts) hat beide Datenbanken getauscht oder keine.
Sie kann die Datenbank für Verbindungen geschlossen und eine halb geladene Kopie `tesserarr_restore_<Zeit>`
zurücklassen. Das nächste `docker compose up -d --wait`, die nächste Wiederherstellung oder die Liste der Sicherungen
öffnet die Datenbank wieder und nennt die Kopie:

```text
An interrupted restore left the database closed for connections; it is open again, with the data from before that restore.
Left over from an interrupted restore: tesserarr_restore_20261230120000. Remove with: artisan tesserarr:restore --remove-leftovers
```

Die Kopie belegt so viel Platz, wie geladen war. So entfernst du sie:

```bash
docker compose run --rm --no-deps migrate artisan tesserarr:restore --remove-leftovers
```

```text
Removed tesserarr_restore_20261230120000.
```

Der Befehl entfernt nur solche Kopien dieser Datenbank, nie eine `_before_`-Datenbank.

## Auf einem leeren System wiederherstellen

Du brauchst `compose.yaml`, deine gesicherte `.env` und einen Dump. Leg sie in einen neuen Ordner, setz
`TESSERARR_IMAGE_TAG` auf die zuletzt gelaufene Version (oder eine neuere), dann:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose run --rm --no-deps migrate artisan tesserarr:restore --after-manual-restore
docker compose up -d --wait
```

`pg_restore` legt alles so zurück, wie es war, auch Sitzungen und offene Links. Der dritte Befehl beendet diese, bevor
die Anwendung startet. Vergleichen kann er nicht: Widerrufe von Hand, was du nach dem Dump widerrufen, gesperrt oder
entfernt hattest, siehe die Liste [oben](#was-eine-wiederherstellung-beendet-und-übernimmt).

[Prüf danach, ob die Schlüssel zu den Daten passen](#die-schlüssel-prüfen).

Satelliten und API-Token, die es beim Dump gab, funktionieren wieder, auch später widerrufene: Die Datenbank enthält ihre
Hashes. Passkeys funktionieren, solange `APP_URL` denselben Hostnamen hat.

## Die Schlüssel prüfen

Der Selbsttest entschlüsselt gespeicherte Werte. Ein Schlüssel, der nicht zu den Daten gehört, fällt also auf:

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    stored_secrets APP_KEY opens every stored secret (2).
OK    personal_data  The keys for personal data open every stored value (1).
```

Eine Zeile mit `FAIL` nennt die Variable, die du zurücklegen musst. Auf einer Instanz ohne verschlüsselte Werte sagen
die beiden Zeilen, dass es nichts zu prüfen gibt. Teste danach die Verbindungen:

```bash
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
```

## PostgreSQL auf eine neue Hauptversion heben

Eine neue Hauptversion von PostgreSQL kann den Datenordner der alten nicht lesen. Zieh die Daten mit einem Dump um und
behalte den alten Ordner, bis der neue läuft. Mach das nur, wenn die `compose.yaml` eines Releases das neue
PostgreSQL-Image nennt: Die Sicherungen vor Migrationen entstehen mit dem `pg_dump` im Tesserarr-Image, und das kann
keinen Server lesen, der neuer ist als es selbst.

1. Halt die Anwendung an, damit nach dem Dump nichts mehr geschrieben wird: `docker compose stop web worker scheduler reverb`.
   Erstell dann eine [Sicherung](#sicherung-erstellen) und behalte die `compose.yaml` als
   `compose.yaml.old`.
2. Halt alles an: `docker compose down`.
3. Nimm die neue `compose.yaml`. Zeig beim Dienst `postgres` mit dem Volume auf einen neuen Ordner, zum Beispiel
   `./data/postgresql-new:/var/lib/postgresql`.
4. Starte nur die Datenbank, spiel den Dump ein und starte dann den Rest:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose up -d --wait
docker compose exec postgres psql -U tesserarr -tAc "show server_version"
docker compose exec web php artisan tesserarr:selftest
```

Die `psql`-Zeile gibt die neue Version aus, und der Selbsttest meldet keinen Fehler.

**Rückweg:** `docker compose down`, `compose.yaml.old` zurücklegen und `docker compose up -d --wait`. Der alte Ordner
blieb unberührt; was nach dem Wechsel geschrieben wurde, ist weg. Bist du sicher, entferne den alten Ordner.

## Ohne die Schlüssel

| Verloren | Weg | Bleibt, oder so holst du es zurück |
| --- | --- | --- |
| `APP_KEY` | API-Schlüssel der Verbindungen, Client-Secrets der OIDC-Anbieter, Geheimnisse der Authenticator-Apps, Wiederherstellungscodes, Sitzungen, noch wartende Mails | Konten, Passwörter, Passkeys, Freigaben, Regeln, Protokoll. Trag Schlüssel und Secrets neu ein; [setz den Faktor zurück](/tesserarr/de/admin/mfa-and-recovery/#wenn-jemand-sein-gerät-verloren-hat) bei allen, die eine Authenticator-App nutzten. |
| `TESSERARR_PII_KEY` | E-Mail-Adressen, PGP-Schlüssel, Notizen der Einladungen, das Mail-Konto | Die Konten und alles andere. |
| `TESSERARR_BLIND_INDEX_KEY` | nichts auf Dauer: Adressen werden erst wieder gefunden, wenn der Index neu berechnet ist | Siehe unten. |

Um einen verlorenen `TESSERARR_BLIND_INDEX_KEY` zu ersetzen, erzeug zwei neue Zufallswerte
(`echo "base64:$(openssl rand -base64 32)"`), setz den einen in `TESSERARR_BLIND_INDEX_KEY` und den anderen in eine neue
Zeile `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` der `.env`, dann:

```bash
docker compose up -d --wait
docker compose exec web php artisan tesserarr:pii:rotate
```

Entferne die Zeile `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` und führe noch einmal `docker compose up -d --wait` aus. Eine
Änderung an der `.env` erreicht die Container erst mit `up -d`. Danach meldet der Selbsttest für `personal_data` keinen
Fehler mehr.

## Sicherungen auf der Statusseite

Die Seite **Status** listet die Sicherungen vor Migrationen: Datum, App-Version und Größe, die Summe, wie viele erhalten
bleiben und wie viel Platz im Ordner frei ist. Eine Version, die auf `-mid-upgrade` endet, markiert eine Sicherung eines
halb migrierten Stands. Die Seite warnt, wenn in den Ordner nicht geschrieben werden kann (die nächste Migration liefe
nicht) oder weniger als das Doppelte der neuesten Sicherung frei ist. Die Dateien werden aufgelistet, nie zum Download
angeboten: Ein Dump enthält jede Tabelle.

## Offene Tabs

Ein Tab, der während einer Aktualisierung offen ist, behält die Oberfläche der alten Version. Er bemerkt die neue Version
an der nächsten Antwort des Servers und zeigt **Neue Version verfügbar**, ohne von selbst neu zu laden, damit nichts
verloren geht, was gerade eingegeben wird. Die nächste Seite, die jemand öffnet, lädt die neue Version ohnehin. Siehe
[Version und Aktualisierungen](/tesserarr/de/using/updates/).
