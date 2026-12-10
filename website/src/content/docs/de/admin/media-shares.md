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

Tesserarr prüft den Ordner beim Speichern. Er muss existieren, und Tesserarr muss ihn lesen können. Geht das nicht,
sagt die Seite es in einem Satz und wiederholt nicht, was das Betriebssystem geantwortet hat: Prüfe den Pfad und die
Berechtigungen des Benutzers, unter dem der Container läuft. Ein Pfad mit `.`- oder `..`-Teilen, ein relativer Pfad
oder einer mit einem NUL-Byte wird als kein vollständiger Pfad abgelehnt.

Der Pfad wird in sauberer Form gespeichert: ein Schrägstrich zwischen den Teilen, keiner am Ende. Führt der Pfad über einen symbolischen Link, wird der Ordner gespeichert, auf den der Link zeigt; ein späteres Umlenken des Links verschiebt die Freigabe also nicht.

Eine Freigabe auf einem **Satelliten** (ein Ordner auf einem anderen Rechner) legst du an, sobald es Satelliten gibt.
Bis dahin bietet die Seite nur Ordner dieses Servers an.

## Was du später ändern kannst

- Eine Freigabe **umbenennen** geht jederzeit. Ihr Ordner bleibt.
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

## Das Protokoll

Anlegen, Umbenennen und Entfernen schreiben je einen Eintrag, der die Freigabe nennt, nie ihren Ordner.

## Noch nicht

Pfad-Zuordnungen (wie Plex und die Arr-Dienste einen Ordner sehen) gehören zum Datenmodell, aber nichts in dieser
Version zeigt oder setzt sie. Sie kommen mit 0.2.0.
