---
title: Protokoll
description: Jede Verwaltungsaktion, aus der Weboberfläche, über die API und von der Befehlszeile.
---

Tesserarr protokolliert jede Verwaltungsaktion: Einladungen, Anmeldewege, Rollen, Token, Freigaben und
Wiederherstellungen, egal wer sie auslöst und wie (Weboberfläche, API oder `artisan`). Das Protokoll wird nur ergänzt,
nie geändert (bis auf das Aufräumen nach Aufbewahrungsfrist, unten), und nennt Menschen über ihre Nutzer-ID, nicht über ihre E-Mail-Adresse. Eine Ausnahme: Der Eintrag über das Entfernen
eines Kontos behält dessen Benutzernamen, damit das Protokoll es weiter benennen kann. Satelliten schreiben kein eigenes
Protokoll: Sie melden Ergebnisse, und die Zentrale protokolliert sie (Entscheidung 0009).
Ein Eintrag zu einer Freigabe-Regel speichert die Kennung des Kontos und zeigt dessen aktuellen Namen; ein Eintrag zu
einer Umbenennung sagt, dass sich der Benutzername geändert hat, nicht von welchem. Einträge, die eine Vorschauversion
dafür geschrieben hat, enthalten weiter Benutzernamen, weil das Protokoll nie umgeschrieben wird.

## Was ein Eintrag enthält

| Feld | Inhalt |
| --- | --- |
| Zeit | Wann es geschah |
| Wer und Herkunft | Das Konto (mit seinem aktuellen Namen; ein entferntes als `bob (entfernt)`) oder die Konsole mit dem Betriebssystem-Nutzer, der `artisan` ausgeführt hat; Herkunft ist *Oberfläche*, *CLI* oder *API* |
| Aktion | Was getan wurde, mit seinem Schlüssel, zum Beispiel `role.update` |
| Ergebnis | *Erledigt*, oder *Abgelehnt*, wenn eine Schutzregel es verhindert hat (ein fehlendes Recht, der letzte Betreiber) |

Ein Eintrag enthält nie ein Geheimnis: Das Protokoll lehnt jede Angabe ab, deren Name nach einem klingt (Token,
Passwort, Schlüssel), und schreibt den Eintrag dann gar nicht. Einstellungen werden mit ihrem Namen protokolliert, nie
mit ihrem Wert.

## Was die Konsole schreibt

Jeder `artisan`-Befehl, der etwas ändert, schreibt einen Eintrag mit der Herkunft *CLI* und dem Betriebssystem-Benutzer:
die Einladungsbefehle, `user:lock` und `user:unlock`, `role:assign`, `grant:set`, `token:issue` und `token:revoke`,
`satellite:register` und `satellite:revoke`, `connection:test`, `settings:set`, `index:rebuild` für eine genannte
Freigabe, `setup-code`, `email:release-expired` (ein Eintrag je freigegebener Reservierung), `audit:prune` (ohne `--dry-run`,
und nur wenn etwas gelöscht wurde; siehe unten), `pii:rotate` (ohne `--dry-run`; nur Zahlen) und `migrate` (`database.migrate`, geschrieben, sobald die Migrationen gelaufen sind, mit der
Anzahl und dem Namen der Sicherungsdatei) und `restore` (`database.restore`, in die wiederhergestellte Datenbank
geschrieben, mit dem Namen der Sicherung). Befehle, die nur lesen (`grant:list`, `settings:get`, `selftest`, `health`),
schreiben nichts. Ein Test im Repository (`CliAuditTest`) schlägt fehl, wenn ein neuer Befehl in keiner dieser Gruppen
steht.

## Nur ergänzen

Die Datenbank selbst verweigert, einen Eintrag zu ändern oder zu löschen: Ein Trigger auf der Tabelle lehnt jedes
`UPDATE`, jedes `TRUNCATE` und jedes `DELETE` ab, mit einer Ausnahme: dem Aufräumen nach Aufbewahrungsfrist (unten).

## Aufbewahrung

Einträge, die älter sind als die Einstellung *Aufbewahrung des Protokolls* (`audit.retention_days`, 30 bis 3650 Tage,
Standard 365; siehe [Allgemeine Einstellungen](/tesserarr/de/admin/settings/)), löscht der Planer der zentralen
Instanz einmal am Tag um 03:17 Serverzeit. Du kannst den Lauf auch selbst starten:

```bash
php artisan tesserarr:audit:prune --dry-run   # wie viele Einträge gingen; löscht nichts
php artisan tesserarr:audit:prune
```

- **Was „alt“ heißt.** Ein Eintrag wird gelöscht, wenn er älter ist als die Frist, von jetzt zurückgerechnet. Ein Eintrag
  genau an der Grenze bleibt.
- **Die Frist.** Die Umgebungsvariable `TESSERARR_AUDIT_RETENTION_DAYS` gewinnt gegen den gespeicherten Wert; eine leere gilt als
  nicht gesetzt. Es gibt keinen Wert für „für immer aufheben“ und keinen für „alles löschen“: Die längste Frist sind 3650
  Tage, und `0` ist kein gültiger Wert. Ist die Variable oder der gespeicherte Wert gesetzt, aber ungültig, löscht der
  Lauf **nichts**, nennt den Grund und endet mit einem Fehler. Korrigiere den Wert; der nächste Lauf arbeitet wieder.
- **Die Ausnahme liegt in der Datenbank.** Der Trigger lässt ein `DELETE` nur durch, solange das Aufräumen eine Grenze
  nennt, nur für Einträge, die älter sind als diese Grenze, und nur wenn die Grenze mindestens 29 Tage zurückliegt (die kleinste Frist, 30 Tage, minus ein Tag Toleranz für Uhren).
  `UPDATE` und `TRUNCATE` bleiben verboten, ebenso ein gewöhnliches `DELETE` (Entscheidung 0021).
- **Der Lauf wird protokolliert.** Jeder Block, der etwas gelöscht hat, schreibt einen Eintrag, *Alte
  Protokolleinträge gelöscht* (`audit.prune`), mit der Anzahl dieses Blocks, der Grenze und der Frist, nie mit dem
  Inhalt eines Eintrags. Der Eintrag entsteht in derselben Datenbank-Transaktion wie die Löschung: Nichts wird ohne
  seinen Eintrag gelöscht. Eine normale Nacht ergibt einen Eintrag, ein großer Rückstand bis zu 500. Ein Block ohne
  Löschung schreibt nichts.
- **Uhren.** Die Frist wird mit der Uhr des Servers gerechnet, auf dem Tesserarr läuft; die Datenbank prüft sie mit
  einem Tag Toleranz gegen ihre eigene. Liegen die Uhren weiter auseinander, endet der Lauf mit einer Meldung über die
  Uhren und löscht nichts mehr.
- **Große Mengen** werden in Blöcken von 1000 Einträgen gelöscht, höchstens 500 Blöcke je Lauf; der Rest wartet auf die
  nächste Nacht.
- **Grenze.** Wer die Datenbankverbindung von Tesserarr besitzt, kann dieselbe Funktion aufrufen und Einträge löschen, die
  älter sind als die Grenze, die er nennt (nie jünger als 29 Tage, nie ein `UPDATE`). Der Eigentümer der Tabelle kann den
  Trigger ganz entfernen. Halte den Datenbank-Zugang so geheim wie die übrigen Schlüssel.

## Das Protokoll lesen

*Protokoll* in der Navigation (Recht `audit.view`) zeigt zehn Einträge je Seite, die neuesten zuerst, mit *Neuere* und
*Ältere*. Filtern lässt sich nach Zeitraum (24 Stunden, 7 Tage, 30 Tage), nach Person oder Konsole (auch nach entfernten Konten),
nach Aktion und nach Herkunft. *Im Protokoll filtern* auf der Seite eines Kontos zeigt alles, was dieses Konto getan
hat und was mit ihm getan wurde.

## Prüfe es

Sieh, was die Aufbewahrungsfrist löschen würde, ohne zu löschen:

```bash
docker compose exec web php artisan tesserarr:audit:prune --dry-run
```

```text
0 audit entries older than 365 days would be deleted
```
