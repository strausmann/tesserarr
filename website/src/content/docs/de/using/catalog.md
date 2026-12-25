---
title: Der Katalog
description: Die Ordner durchsehen, die mit dir geteilt sind, Seite für Seite, und zu einem Buchstaben springen.
---

Der Katalog zeigt die Ordner der Medienfreigaben des Betreibers, die für dich offen sind, Ebene für Ebene. Ordner, die
für alle offen sind, und Ordner, die nur für dich offen sind, sehen gleich aus.

- **Wähle eine Freigabe** (wenn es mehrere gibt) und öffne einen Ordner, um hineinzugehen. Der Pfad über der Liste führt
  zurück nach oben.
- **Titel suchen** grenzt die Ebene, auf der du bist, nach dem Namen ein.
- **Am Handy** öffnet die Lupe in der Kopfleiste, neben der Live-Anzeige, eine Suche über alle Freigaben, die du
  sehen kannst. Gib mindestens drei Buchstaben ein; die Treffer zeigen Titel, Freigabe und Pfad, ein Tipp öffnet den
  Ordner. Das erste Escape schließt die Trefferliste, das zweite die Suche. Du findest nur, was der Katalog dir zeigt.
  Die Suche zeigt höchstens 50 Treffer; passen mehr Ordner, sagt sie das, und du grenzt durch mehr Eingabe ein.
- **Ansicht** wechselt zwischen Liste und Kacheln; die Seite merkt sich deine Wahl in diesem Browser.
- Die **Anfangsbuchstaben** über der Liste springen zum ersten Titel mit diesem Buchstaben, egal wie lang die Ebene ist.
  Die Seite lädt die Buchstaben neben dem aktuellen im Hintergrund vor, wenn der Browser untätig ist, außer du sparst
  Daten oder der Tab ist verborgen.
- Die Liste lädt **50 Titel** auf einmal: **Weitere 50 laden** fügt die nächste Seite an.
- Ein Ordner mit **Nur der Name** führt zu etwas, das für dich offen ist, ist aber selbst nicht offen.

Steht dort **Noch nichts im Katalog**, ist nichts mit dir geteilt. Frag die Person, die diesen Server betreibt.
Wer den Server betreibt, sieht dort mehr: die **Plex-Bibliotheken**, nach Server gruppiert, und einen Leerzustand, der sagt, was stimmt. *Plex ist verbunden (Name). Lege eine Medienfreigabe an, damit Ordner erscheinen.* heißt: Plex hat geantwortet, es fehlt eine Freigabe; *Plex wird nicht gelesen* nennt die Ursache und verlinkt die Verbindung.

Für Werkzeuge gibt es dieselbe Sicht über die API: [`catalog.shares` und `catalog.level`](/tesserarr/de/reference/api/) mit
einem Token, der `catalog.browse` hat. Ein Token sieht nie mehr als sein Besitzer.

**Stand:** Anfragen aus dem Katalog folgen mit 0.3.0.

**In Plex öffnen:** Neben jeder Plex-Bibliothek steht ein Link dorthin auf `app.plex.tv`, sobald die Server-Kennung
gelesen ist (der erste erfolgreiche Test der Verbindung liest sie). Vorher sagt die Seite das und verweist mit
`connections.view` auf den Test. Die Token-API liefert denselben Link als `web_url` an jeder Bibliothek.
