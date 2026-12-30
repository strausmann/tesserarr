---
title: Versuche
description: Die offenen technischen Fragen V1 bis V4, wie sie geprüft werden und was herauskam.
---

Manche Entwurfsfragen lassen sich nur durch Ausprobieren beantworten. Jede hat eine Nummer.

| Versuch | Frage | Stand |
| --- | --- | --- |
| V1 | Kann ein Syncthing den Ausgangsordner und die vorhandene Mediathek bedienen, ohne Dateien zu kopieren? | **Offen. Vor dem Beginn von 0.2.0 ist eine Entscheidung nötig.** |
| V2 | Was macht Syncthing mit einer übertragenen Datei, die wieder ignoriert wird, und woher weiß der Absender, dass eine Datei angekommen ist? | Erledigt für Syncthing 2.2.0, siehe unten |
| V3 | Verhalten im echten Betrieb, gemessen bei der Abnahme von 0.1.0 | Offen |
| V4 | Wie gut sich die PHP-Werkzeuge in diesem Projekt bewähren | Offen; die Daten stehen in [`docs/measurements/v4-php-tooling.md`](https://github.com/strausmann/tesserarr/blob/main/docs/measurements/v4-php-tooling.md) |

## V2: Ignorierliste und „vollständig abgeholt“

Gemessen mit Syncthing **2.2.0**: zwei Instanzen in Containern in einem Netz ohne Weg nach außen, globale und lokale
Suche, Relays und NAT-Durchquerung aus. Skript und Compose-Datei liegen unter
[`e2e/experiments/v2/`](https://github.com/strausmann/tesserarr/tree/main/e2e/experiments/v2). Starte den Versuch im
Wurzelverzeichnis des Repositorys:

```bash
docker compose -f e2e/experiments/v2/compose.yaml up --abort-on-container-exit --exit-code-from runner
docker compose -f e2e/experiments/v2/compose.yaml down -v
```

Der Runner endet mit:

```text
done
```

Die Ignorierliste liest du mit `GET /rest/db/ignores?folder=…` und schreibst sie mit `POST` und `{"ignore": [...]}` an
dieselbe Adresse.

### Eine übertragene Datei wird wieder ignoriert

Eine Datei wurde übertragen, dann beim **Absender** ignoriert, dann beim Empfänger gelöscht, dann wurde das Muster
entfernt.

| Ordner beim Absender | Ordner beim Empfänger | Solange ignoriert | Nach dem Löschen beim Empfänger und dem Entfernen des Musters |
| --- | --- | --- | --- |
| Nur senden | Nur empfangen | der Empfänger behält seine Kopie | die Datei wird erneut gesendet |
| Nur senden | Senden & Empfangen | der Empfänger behält seine Kopie | **wird nicht erneut gesendet**, obwohl der Absender 100 % meldet |
| Senden & Empfangen | Nur empfangen | der Empfänger behält seine Kopie | die Datei wird erneut gesendet |
| Senden & Empfangen | Senden & Empfangen | der Empfänger behält seine Kopie | **die Datei des Absenders wird gelöscht** |

Ignorieren allein entfernt beim Empfänger nichts. Ein Muster zurückzunehmen ist nur sicher, wenn der Ordner des
Empfängers auf „Nur empfangen“ steht; mit „Senden & Empfangen“ auf beiden Seiten zerstört es das Original.

### Gibt es ein verlässliches Signal für „vollständig abgeholt“?

Ja, je Datei: `GET /rest/db/file?folder=…&file=…` beim Absender nennt unter `availability` die Geräte, die die aktuelle
Version haben. Ein Eintrag mit `"fromTemporary": false` heißt, dass der Empfänger die ganze Datei hat (Ordnertypen „Nur
senden“ und „Nur empfangen“).

- **Prüfe `fromTemporary`, nicht nur die Geräte-ID.** Ein Eintrag mit `true` steht für Blöcke eines noch laufenden
  Downloads ([Quelltext von Syncthing 2.2.0](https://github.com/syncthing/syncthing/blob/v2.2.0/lib/model/model.go#L2666-L2706)).
  Die Läufe dieses Versuchs haben keinen solchen Eintrag erzeugt; die Regel sichert
  `python3 -m unittest discover -s e2e/experiments/v2` ab, was auch die CI ausführt.

- Es beschreibt den Stand **jetzt**. Hat der Empfänger die Datei wegverschoben, fiel er wieder aus der Liste. Wer „hat sie
  einmal abgeholt“ braucht, muss sich das erste Mal merken.
- Ein Empfänger, der die Datei ignoriert oder den Ordner pausiert hat, steht nicht darin.
- `GET /rest/db/completion` ist **nicht** verlässlich: Es meldet 100 %, wenn der Empfänger die einzige neue Datei
  ignoriert.
- Bei einem Empfänger mit „Senden & Empfangen“, der eine Datei gelöscht hat, während der Absender sie ignorierte, melden
  beide Antworten die Datei als zugestellt, obwohl er keine Kopie hat.

Der Versuch nutzte jeweils eine Datei und einen Empfänger. Große Ordner, mehrere Empfänger, Umbenennungen und die
Versionierung wurden nicht gemessen.
