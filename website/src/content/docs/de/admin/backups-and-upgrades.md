---
title: Sicherungen und Aktualisierungen
description: Die Sicherung vor jeder Migration und wie eine Aktualisierung abläuft.
---

Eine Aktualisierung ist ein neuer Image-Tag. Beim Start führt der einmalige Container `migrate` den Befehl
`artisan tesserarr:migrate` aus:

1. Stehen Migrationen an, schreibt er zuerst eine Sicherung mit `pg_dump` nach `TESSERARR_BACKUP_DIR` und behält die
   neuesten, so viele wie unter den [allgemeinen Einstellungen](/tesserarr/de/admin/settings/) steht (standardmäßig fünf;
   `TESSERARR_BACKUP_KEEP` überschreibt es).
2. Schlägt die Sicherung fehl oder ist sie leer, hört er auf, ohne zu migrieren.
3. Erst dann migriert er. Steht nichts an, gibt es keine Sicherung.

`web`, `worker` und `scheduler` starten, nachdem `migrate` erfolgreich fertig ist. Migrationen gehen nur vorwärts; zurück
geht es über die Sicherung, eingespielt mit dem Image der Version, die sie geschrieben hat. Die Variablen stehen unter
[Konfiguration](/tesserarr/de/install/configuration/).

Leg das Sicherungsverzeichnis auf ein Volume, das deine eigene Sicherung erfasst: Die Dumps enthalten die ganze Datenbank.

## Sicherungen auf der Statusseite

Die Seite **Status** listet die Sicherungen vor Migrationen: Datum, App-Version und Größe, die Summe, wie viele erhalten bleiben
und wie viel Platz im Ordner frei ist. Sie warnt, wenn in den Ordner nicht geschrieben werden kann (die nächste Migration
liefe nicht) oder weniger als das Doppelte der neuesten Sicherung frei ist. Die Dateien werden aufgelistet, nie zum Download
angeboten: Ein Dump enthält jede Tabelle.

## Offene Tabs

Ein Tab, der während einer Aktualisierung offen ist, behält die Oberfläche der alten Version. Er bemerkt die neue Version
an der nächsten Antwort des Servers und zeigt **Neue Version verfügbar**, ohne von selbst neu zu laden, damit nichts
verloren geht, was gerade eingegeben wird. Die nächste Seite, die jemand öffnet, lädt die neue Version ohnehin. Siehe
[Version und Aktualisierungen](/tesserarr/de/using/updates/).
