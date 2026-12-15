---
title: Deine Freigaben
description: Die Liste dessen, was mit dir geteilt ist, mit Ordnern, Größe und dem, was seit deinem letzten Besuch neu ist.
---

Die Startseite eines Freundes zeigt **Deine Freigaben**: eine Zeile für jede Medienfreigabe, in der etwas für dich offen
ist.

| Spalte        | Was sie sagt                                                                                                   |
| ------------- | -------------------------------------------------------------------------------------------------------------- |
| **Name**      | Die Freigabe, mit dem, was sie enthält (Filme, Serien, Musik oder gemischt), und wann sich zuletzt etwas änderte. |
| **Ordner**    | Die Ordner direkt in dem, was mit dir geteilt ist. Gezählt werden **Ordner**, nicht Titel: Titel brauchen die Plex-Zuordnung (0.2.0). |
| **Größe**     | Die Größe von allem, was in dieser Freigabe mit dir geteilt ist.                                                |
| **Qualität**  | In 0.1.0 leer, dort steht **Ab der Plex-Zuordnung**. Vorher gibt es keine verlässliche Quelle.                  |
| **Freigabe**  | **für alle**, wenn der Betreiber einen Teil der Freigabe für alle Freunde geöffnet hat, **nur für dich**, wenn nur du ihn siehst. |
| **Neu**       | Die Ordner, die seit deinem letzten Öffnen dieser Liste dazugekommen sind.                                      |

Über der Liste addiert eine Zeile die Zeilen, die du siehst: Ordner, Größe und Neues.

- **In den Freigaben suchen** sucht in den Namen der Freigaben und der freigegebenen Ordner auf der obersten Ebene.
  Die Zahlen einer Zeile ändern sich mit der Suche nicht.
- **Sortieren nach** Name, Größe, Anzahl, Neu oder Änderung. Ein zweiter Druck auf denselben Knopf kehrt die
  Reihenfolge um. Namen beginnen bei A, die Zahlen beim Größten.
- **Ansicht** wechselt zwischen Liste und Kacheln; die Seite merkt sich deine Wahl in diesem Browser.
- Ein Klick auf den Namen öffnet diese Freigabe im [Katalog](/tesserarr/de/using/catalog/).

**Neu seit deinem letzten Besuch** wird ab dem letzten Mal gezählt, an dem du die Liste geöffnet hast. Öffnest du sie
erneut, beginnt die Zählung bei null. Beim ersten Öffnen zählt nichts als neu. Ein Werkzeug, das die Liste über die API
liest, zählt nicht als Besuch.

Jede Zahl zählt nur, was für dich offen ist. Ein Ordner, den du nur dem Namen nach siehst, weil er zu etwas führt, das
mit dir geteilt ist, hat keine Größe und wird nicht gezählt. Nichts in der Liste verrät dir etwas über Ordner, die du
nicht sehen darfst.

Steht dort **Noch nichts mit dir geteilt**, hat dir niemand einen Ordner geöffnet. Frag die Person, die diesen Server
betreibt.

Für Werkzeuge ist dieselbe Liste `catalog.share_summary` in der [API](/tesserarr/de/reference/api/), mit einem Token,
der `catalog.browse` hat. Sie nimmt die optionale Suche `q`.

## In Plex öffnen

Ist eine Freigabe aus einer Plex-Bibliothek entstanden, hat ihre Zeile **In Plex öffnen**, einen Link zur ganzen Plex-Bibliothek auf `app.plex.tv`, nie zur Adresse des
Servers; er öffnet in einem neuen Tab. Solange die Server-Kennung nicht gelesen ist, steht dort **Plex öffnen** und der Link
führt auf die Startseite von Plex Web. Ob du die Bibliothek dort siehst, entscheidet
Plex, nicht Tesserarr. Werkzeuge bekommen denselben Link als `plex_url` in `catalog.share_summary`; er ist `null` bei
einer Freigabe ohne Plex-Bibliothek.
