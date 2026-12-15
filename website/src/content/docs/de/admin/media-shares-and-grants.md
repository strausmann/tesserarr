---
title: Medienfreigaben und Freigaberegeln
description: Medienfreigaben, Freigaberegeln auf beliebiger Ordnertiefe, Sammelaktionen und wie ein Pfad geprüft wird.
---

Eine **Medienfreigabe** ist ein Wurzelordner an einem Ausführungsort: einem Satelliten, oder der Zentrale selbst, wenn sie
die Dateien sieht. Du gibst Ordner einer Freigabe auf beliebiger Tiefe frei, für alle (Standardfreigabe) oder für ein
Konto.

- Jeder Katalogzugriff läuft durch **eine** Freigabeprüfung: Durchsehen, die Ordnersuche, die Liste der Freigaben eines
  Kontos und die Plex-Bibliotheken. Nichts sonst in der Anwendung entscheidet, wer welchen Ordner sieht.
- Die Prüfung arbeitet an **sauberen Pfaden** des Ordnerindex: kein `..`, kein `.`, kein leerer Teil. Ein unsauberer Pfad
  passt auf nichts, und die Antwort für einen Ordner, der nicht freigegeben ist, ist dieselbe wie für einen, den es nicht
  gibt.
- Hardlinks gehen nur innerhalb eines Dateisystems, deshalb bekommt jede Medienfreigabe ihren eigenen Ausgangsbereich
  (Entscheidung 0003).

## So wirkt eine Regel

Eine Regel ist **ein Ordner einer Freigabe und für wen sie gilt**. Der Ordner ist ein Pfad unterhalb der Wurzel der
Freigabe; der leere Pfad ist die ganze Freigabe. Eine Regel gilt für den Ordner und alles darunter, verglichen nach
ganzen Pfadteilen: Eine Regel für `Serien` gilt nicht für `Serien2`.

| Regel für | Bedeutung |
|-----------|-----------|
| Ein Konto | Dieses Konto sieht den Ordner und alles darunter |
| Alle (Standardfreigabe) | Jedes Konto, das den Katalog durchsehen darf, sieht ihn |

- Ein Ordner **auf dem Weg** zu einem freigegebenen Ordner wird nur mit seinem Namen gezeigt, damit das Konto dorthin
  gelangt. Größe und Zahl seiner Einträge werden nicht gezeigt: Sie würden etwas über Ordner verraten, die das Konto
  nicht sehen darf.
- Ein Konto mit der Berechtigung `catalog.view_all` und eines mit `grants.manage` (um die Regeln zu pflegen) sieht jeden
  Ordner.
- Ein **gesperrtes** Konto sieht nichts.
- Eine Regel gibt es nur einmal: Dieselbe Freigabe zweimal zu geben ist kein Fehler und ändert nichts.

## Die Seite der Regeln

**Medienfreigaben**, dann **Regeln** bei einer Freigabe öffnet die Seite **Freigaberegeln in „Serien“** (braucht
`grants.manage`).

- **Regeln** listet jede Regel der Freigabe nach Ordner, mit dem, für den sie gilt, und dem, der sie angelegt hat.
  **Entfernen** nimmt sie sofort weg; das wird protokolliert.
- **Ordner durchsuchen** zeigt eine Ebene der Freigabe, 50 Ordner pro Seite, mit dem Stand der Regeln an jedem Ordner:
  für alle offen, für genannte Konten offen, teilweise offen, nicht freigegeben. **Auf dieser Ebene filtern** grenzt nach
  Namen ein, **Sortierung** ordnet nach Name, Größe oder Datum. **In ganz „Serien“ suchen** findet einen Ordner
  irgendwo in der Freigabe (mindestens zwei Buchstaben).
- **Sammelaktion:** Hake Ordner an (**Alle sichtbaren auswählen** hakt die Seite an), wähle **Für Nutzer** (alle oder ein
  Konto) und drücke **Freigeben** oder **Entziehen**. Bis zu **500 Ordner** auf einmal; die Aktion gilt für alle oder für
  keinen. Steht ein Ordner nicht mehr im Index (die Seite ist veraltet), ändert sich nichts, und die Seite sagt es.
- **Jetzt lesen lassen** liest den Ordner, den du ansiehst, samt allem darunter im Hintergrund neu ein. Der Knopf antwortet
  sofort; ein Einlesen der Freigabe, das schon läuft, wird genannt, und eine zweite Anforderung wartet darauf. Derselbe
  Ordner wird nicht zweimal gleichzeitig gelesen.

## Auf der Kommandozeile

```bash
php artisan tesserarr:grant:set Series "Serien/Alpha" --user=bob     # Bob einen Ordner geben
php artisan tesserarr:grant:set Series "Serien/Alpha"                # ihn für alle öffnen
php artisan tesserarr:grant:set Series "Serien/Alpha" --user=bob --remove
php artisan tesserarr:grant:list --user=bob
```

Die Freigabe wird mit Namen oder Id genannt, das Konto mit dem Benutzernamen. Der Ordner muss einer sein, den der Index
kennt (lies die Freigabe vorher mit `tesserarr:index:rebuild` ein). Das Protokoll zeigt diese Einträge als von der
Kommandozeile geschrieben.

## Eine Freigabe entfernen

Eine Medienfreigabe, die noch Freigaberegeln hat, **lässt sich nicht entfernen**: Ihre Regeln würden unbemerkt
verschwinden. Entferne zuerst die Regeln (die Seite der Regeln oder `tesserarr:grant:set … --remove`), dann die Freigabe.

## Das Protokoll

Regeln geben und wegnehmen schreibt **einen Eintrag je Aktion** (`grant.create`, `grant.delete`), der die Freigabe nennt,
die Zahl der gewünschten und der geänderten Ordner und für wen es galt. Der Ordner steht nur dann im Eintrag, wenn die
Aktion genau einen betraf. Das erneute Lesen eines Ordners schreibt den Eintrag der Freigabe.
