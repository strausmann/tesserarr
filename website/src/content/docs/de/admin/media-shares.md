---
title: Medienfreigaben
description: Die Medienfreigaben dieses Servers anlegen, wie ein Ordner geprüft wird und was die Seite noch nicht kann.
---

Eine **Medienfreigabe** benennt einen Wurzelordner. Diese Seite legt die Freigaben an; wer welchen Ordner darin sehen
darf, regeln die Freigaberegeln ([Medienfreigaben und Freigaberegeln](/tesserarr/de/admin/media-shares-and-grants/)).
Die Seite heißt in der Navigation **Medienfreigaben** (`/media-shares`) und braucht das Recht `shares.manage`.

## Medienfreigabe anlegen

1. Wähle **Medienfreigabe anlegen**.
2. Gib der Freigabe einen **Namen**. Er ist ohne Rücksicht auf Groß- und Kleinschreibung eindeutig („Serien“ und
   „serien“ sind ein Name) und höchstens 80 Zeichen lang.
3. Gib den **Ordner auf diesem Server** als vollständigen Pfad an, beginnend mit einem Schrägstrich, zum Beispiel
   `/srv/media/series`.
4. Wähle **Enthält**: Filme, Serien, Musik oder gemischt. Es beschriftet die Zeile der Freigabe in der Liste, die deine
   Freunde sehen ([Deine Freigaben](/tesserarr/de/using/shares/)). Es bleibt **gemischt**, bis du es setzt.

Tesserarr prüft den Ordner beim Speichern. Er muss existieren, und Tesserarr muss ihn lesen können. Geht das nicht,
sagt die Seite es in einem Satz und wiederholt nicht, was das Betriebssystem geantwortet hat: Prüfe den Pfad und die
Berechtigungen des Benutzers, unter dem der Container läuft. Ein Pfad mit `.`- oder `..`-Teilen, ein relativer Pfad
oder einer mit einem NUL-Byte wird als kein vollständiger Pfad abgelehnt.

Der Pfad wird in sauberer Form gespeichert: ein Schrägstrich zwischen den Teilen, keiner am Ende. Führt der Pfad über einen symbolischen Link, wird der Ordner gespeichert, auf den der Link zeigt; ein späteres Umlenken des Links verschiebt die Freigabe also nicht.

Eine Freigabe auf einem **Satelliten** (ein Ordner auf einem anderen Rechner) legst du an, sobald es Satelliten gibt.
Bis dahin bietet die Seite nur Ordner dieses Servers an.

## Was du später ändern kannst

- Eine Freigabe **umbenennen** und ändern, was sie **enthält**, geht jederzeit. Ihr Ordner bleibt.
- Eine Freigabe **entfernen** geht nach einer Rückfrage. Die Dateien im Ordner bleiben unberührt.
- Den **Ordner** einer Freigabe kannst du nicht ändern. Freigaberegeln nennen Pfade unterhalb der Wurzel, und eine
  verschobene Wurzel gäbe ihnen unbemerkt eine andere Bedeutung. Für einen anderen Ordner legst du eine neue Freigabe an.

Eine Freigabe, deren Ordner nicht mehr lesbar ist (die Platte fehlt, die Berechtigungen haben sich geändert), bleibt in
der Liste und ist als **Nicht lesbar** markiert.

## Wie ein Pfad geprüft wird

Jeder Zugriff auf einen Ordner einer Freigabe läuft durch eine Funktion. Sie folgt dem Pfad im echten Dateisystem und
antwortet nur dann mit Ja, wenn das Ergebnis innerhalb der Wurzel liegt:

- ein absoluter Pfad, ein NUL-Byte oder ein `..`, das über die Wurzel hinausführen würde, wird abgelehnt, bevor das
  Dateisystem gefragt wird;
- symbolischen Links wird gefolgt: Ein Link in der Freigabe, der nach außen zeigt, wird abgelehnt, einer, der innen
  bleibt, ist in Ordnung;
- ein Ordner neben der Wurzel, dessen Name genauso beginnt (`/media/tv2` neben `/media/tv`), liegt nicht darin;
- ein Pfad, den es nicht gibt, wird abgelehnt, ebenso eine Wurzel, die kein lesbarer Ordner ist.

Die Ablehnung ist für jeden Grund derselbe Satz. Die Antwort ist immer der aufgelöste Pfad; wer ihn braucht, öffnet
genau diesen Pfad und setzt Wurzel und relativen Pfad nicht noch einmal zusammen.

## Index

Jede Freigabe hat einen **Ordnerindex**: eine Zeile je Ordner, nie je Datei. Er ist die Grundlage für die Suche und den
Ebenen-Browser. Eine Zeile hält den Pfad des Ordners in der Freigabe, wie viele direkte Einträge er hat (Dateien,
Ordner und Links), wie viele davon Ordner sind, die Gesamtgröße aller Dateien darunter und wann er sich zuletzt
geändert hat. **Kein Dateiname und kein Dateiinhalt wird je in den Index gelesen.** Symbolischen Links wird nicht
gefolgt; ein Link zählt als Eintrag seines Ordners und fügt keine Größe hinzu.

Der Planer hält den Index aktuell, bei jedem Lauf in einem eigenen Prozess:

| Wann | Was |
| --- | --- |
| Alle 6 Stunden | **Inkrementeller** Lauf: Jeder bekannte Ordner wird mit einem `stat` geprüft; gelesen werden nur Ordner, deren Änderungszeit sich geändert hat, und neue. |
| Wöchentlich, sonntags 03:30 | **Vollständiger** Lauf: Jeder Ordner wird gelesen. |
| Auf Anforderung | `tesserarr:index:rebuild` (siehe unten); der Ebenen-Browser bietet später *Diesen Ordner neu einlesen* für einen Teilbaum. |

Was jeder Lauf findet:

- Ein neuer, entfernter oder umbenannter **Ordner** erscheint binnen 6 Stunden, in jeder Tiefe: Der Lauf geht per `stat`
  durch unveränderte Ordner hinab und liest nur die, die sich geändert haben.
- **Größen** folgen demselben Weg: Ändert sich ein Ordner, werden die Größen aller Ordner darüber neu summiert.
- Eine **an Ort und Stelle überschriebene** Datei (gleicher Name, neue Größe) ändert die Änderungszeit ihres Ordners
  nicht; ein inkrementeller Lauf sieht sie deshalb nicht. Erst der wöchentliche vollständige Lauf sieht sie:
  **Größen können bis zu 7 Tage alt sein.**
- Ein Ordner, der in derselben Sekunde geändert wurde, in der er gelesen wurde, wird vom nächsten Lauf noch einmal
  gelesen (die Änderungszeit gilt nur, wenn sie mindestens zwei Sekunden älter ist als das Lesen).

Je Freigabe läuft höchstens ein Lauf. Ein zweiter wird übersprungen; ein Lauf, der gestorben ist, wird nach zwei
Stunden übernommen. Nach einem Lauf über die ganze Freigabe ist ihr Status **bereit**, oder **fehlgeschlagen**, wenn er
nicht vollständig durchlief (der Index des früheren Laufs bleibt); ein Lauf über einen Teilbaum lässt den Status, wie er
war. Ein Lauf entfernt die Ordner, die er nicht gefunden hat, aber erst, nachdem er bis zum Ende gelesen hat: Ein Lauf,
der auf halbem Weg abbricht, entfernt nichts.

Grenzen, die du kennen solltest:

- Ein Ordner, dessen Pfad unterhalb der Freigabewurzel länger als **2.048 Byte** ist, tiefer als 64 Ebenen liegt oder dessen
  Name kein gültiges UTF-8 ist oder länger als 255 Byte, wird nicht in den Index aufgenommen (samt allem darunter); der
  Lauf zählt ihn als übersprungen.
- Ein **Bind-Mount oder ein anderes Dateisystem** innerhalb einer Freigabe wird wie jeder Ordner gelesen: Der Lauf
  vergleicht keine Gerätenummern. Ein Bind-Mount der Freigabewurzel in sich selbst würde den Baum bis zur Tiefengrenze
  von 64 vervielfachen; tu das nicht.
- Ein **neuer Teilbaum**, der allein gelesen wird (`--path`), fügt seine Ordner hinzu, lässt aber die Zähler und Größen
  der Ordner darüber, wie sie waren; der nächste Lauf über die ganze Freigabe korrigiert sie.
- Der Index einer Freigabe liegt in der Datenbank, und ein Lauf hält den bekannten Baum der ganzen Freigabe im
  Arbeitsspeicher. Für Hunderttausende Ordner ist das unproblematisch; prüfe den Speicher des Containers, bevor du ihn
  auf Millionen richtest.

### Auf der Kommandozeile

```
php artisan tesserarr:index:rebuild [share] [--full] [--path=<folder>]
```

Ohne `share` werden alle Freigaben gelesen, so wie es der Planer tut. `share` ist ein Name oder eine ID. `--full` liest
jeden Ordner. `--path` liest nur diesen Ordner und die darunter (ein sauberer relativer Pfad: kein `.`, `..`, leerer Teil oder Schrägstrich an einem Ende); die Größen der Ordner darüber werden um die Änderung
berichtigt. Das Lesen einer namentlich genannten Freigabe steht im Protokoll (die Freigabe und der Modus, nie ein
Pfad); der Routinelauf über alle Freigaben nicht.

### Freigaben auf einem Satelliten

Bei einer Freigabe hinter einem Satelliten liest der Satellit, mit demselben Code wie die Zentrale, und schickt die
Ordner in Stapeln von höchstens 500 (`POST /api/v1/satellite/jobs/{id}/index-batch`, ein Körper bis 1 MiB; jede andere
API-Route behält 64 KiB). Ein Satellit merkt sich den Baum seines letzten Laufs über eine ganze Wurzel im Arbeitsspeicher,
seine inkrementellen Läufe lesen deshalb nur, was sich geändert hat; nach einem Neustart liest der erste Lauf alles. Jeder
Stapel gilt als Lebenszeichen, und eine lange Verzeichnisliste schickt mindestens einmal je Minute einen leeren Stapel;
ein Lauf, der länger dauert als die 5 Minuten, die ein stiller Auftrag währen darf, wird deshalb nicht aufgegeben. Ein
drosselter Stapel (429) wird nach der Zeit, die die Zentrale nennt, noch einmal gesendet.

## Das Protokoll

Anlegen, Umbenennen und Entfernen schreiben je einen Eintrag, der die Freigabe nennt, nie ihren Ordner. Das Einlesen
des Index einer Freigabe auf der Kommandozeile schreibt ebenfalls einen Eintrag.

## Noch nicht

Pfad-Zuordnungen (wie Plex und die Arr-Dienste einen Ordner sehen) gehören zum Datenmodell, aber nichts in dieser
Version zeigt oder setzt sie. Sie kommen mit 0.2.0.
