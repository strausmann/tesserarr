---
title: Sicherungen und Aktualisierungen
description: Eine Installation sichern, aktualisieren, zurückrollen und wiederherstellen, und was ohne die Schlüssel verloren ist.
---

Die Befehle laufen im Ordner mit `compose.yaml` und `.env`, siehe [Erste Schritte](/tesserarr/de/install/getting-started/).

## Was du sicherst

| Was | Enthält |
| --- | --- |
| Ein Datenbank-Dump | Konten, Freigaben, Regeln, Verbindungen, Einstellungen, das Protokoll |
| `.env` | die Schlüssel, ohne die Teile des Dumps nicht lesbar sind |
| `compose.yaml` | deine Änderungen am Stack |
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

Ein Dump enthält die ganze Datenbank. Bewahr ihn so sicher auf wie den Server, außerhalb des Servers, und erstell
regelmäßig einen, zum Beispiel mit cron.

## Aktualisieren

Eine Aktualisierung ist ein neuer Image-Tag. Setz `TESSERARR_IMAGE_TAG` in der `.env`, dann:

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
2. Schlägt die Sicherung fehl oder ist sie leer, hört er auf, ohne zu migrieren.
3. Erst dann migriert er.

Die Version im Dateinamen ist die Version, die gerade migrieren wollte. Der Dump enthält also den Stand **davor**.

## Zurückrollen

Migrationen gehen nur vorwärts. Um nach einer Aktualisierung mit Migration zurückzugehen, spielst du den Dump von vor
der Migration ein und startest das **vorherige** Image. Alles seit der Aktualisierung Geschriebene ist weg.

```bash
docker compose stop web worker scheduler reverb
docker compose run --rm -T --no-deps --entrypoint ls migrate -1 /var/lib/tesserarr/backups
docker compose run --rm -T --no-deps --entrypoint cat migrate /var/lib/tesserarr/backups/<datei> > restore.dump
docker compose exec -T postgres dropdb --force -U tesserarr tesserarr
docker compose exec -T postgres createdb -U tesserarr tesserarr
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < restore.dump
```

`<datei>` ist die neueste `pre-migrate-…dump` aus der Liste. Setz dann `TESSERARR_IMAGE_TAG` auf den vorherigen Tag
zurück und:

```bash
docker compose up -d --wait
docker compose logs migrate
```

Das Log meldet `Nothing to migrate; no backup written.` Lief bei der Aktualisierung keine Migration, reichen der
vorherige Tag und `docker compose up -d --wait`.

## Auf einem leeren System wiederherstellen

Du brauchst `compose.yaml`, deine gesicherte `.env` und einen Dump. Leg sie in einen neuen Ordner, setz
`TESSERARR_IMAGE_TAG` auf die zuletzt gelaufene Version (oder eine neuere), dann:

```bash
docker compose up -d --wait postgres
docker compose exec -T postgres pg_restore --exit-on-error --no-owner -U tesserarr -d tesserarr < tesserarr.dump
docker compose up -d --wait
```

Prüf danach, ob die Schlüssel zu den Daten passen. Der Selbsttest findet einen falschen Schlüssel **nicht**:

```bash
docker compose exec web php artisan tesserarr:pii:rotate --dry-run
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
users.email: 0 of 1 would be re-encrypted
...
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
```

`Could not decrypt the data.` beim ersten Befehl heißt: `TESSERARR_PII_KEY` ist nicht der des Dumps.
`unauthorized (no_key)` beim zweiten heißt: `APP_KEY` ist es nicht.

Satelliten und API-Token funktionieren weiter, denn die Datenbank enthält ihre Hashes. Passkeys funktionieren, solange
`APP_URL` denselben Hostnamen hat.

## Ohne die Schlüssel

| Verloren | Weg | Bleibt, oder so holst du es zurück |
| --- | --- | --- |
| `APP_KEY` | API-Schlüssel der Verbindungen, Client-Secrets der OIDC-Anbieter, Geheimnisse der Authenticator-Apps, Wiederherstellungscodes, Sitzungen, noch wartende Mails | Konten, Passwörter, Passkeys, Freigaben, Regeln, Protokoll. Trag Schlüssel und Secrets neu ein; [setz den Faktor zurück](/tesserarr/de/admin/mfa-and-recovery/#wenn-jemand-sein-gerät-verloren-hat) bei allen, die eine Authenticator-App nutzten. |
| `TESSERARR_PII_KEY` | E-Mail-Adressen, PGP-Schlüssel, Notizen der Einladungen, das Mail-Konto | Die Konten und alles andere. |
| `TESSERARR_BLIND_INDEX_KEY` | nichts auf Dauer: Adressen werden erst wieder gefunden, wenn der Index neu berechnet ist | Setz einen neuen `TESSERARR_BLIND_INDEX_KEY`, setz `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` auf einen anderen Zufallsschlüssel, führ `tesserarr:pii:rotate` aus, entferne den vorherigen wieder. |

## Sicherungen auf der Statusseite

Die Seite **Status** listet die Sicherungen vor Migrationen: Datum, App-Version und Größe, die Summe, wie viele erhalten
bleiben und wie viel Platz im Ordner frei ist. Sie warnt, wenn in den Ordner nicht geschrieben werden kann (die nächste
Migration liefe nicht) oder weniger als das Doppelte der neuesten Sicherung frei ist. Die Dateien werden aufgelistet, nie
zum Download angeboten: Ein Dump enthält jede Tabelle.

## Offene Tabs

Ein Tab, der während einer Aktualisierung offen ist, behält die Oberfläche der alten Version. Er bemerkt die neue Version
an der nächsten Antwort des Servers und zeigt **Neue Version verfügbar**, ohne von selbst neu zu laden, damit nichts
verloren geht, was gerade eingegeben wird. Die nächste Seite, die jemand öffnet, lädt die neue Version ohnehin. Siehe
[Version und Aktualisierungen](/tesserarr/de/using/updates/).
