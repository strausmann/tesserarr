---
title: Nutzer
description: Konten, Benutzernamen, Kontaktadressen, Rollen, das Sperren und Entfernen eines Kontos.
---

Jede Person, die Tesserarr nutzt, hat ein Konto. Neue Konten entstehen nur über eine
[Einladung](/tesserarr/de/admin/invitations/).

## Benutzername und Adressen

- **Benutzername.** Der Name, mit dem du dich anmeldest: 3 bis 64 Zeichen, Kleinbuchstaben, Buchstaben, Ziffern, Punkt,
  Unterstrich und Bindestrich. Ein Benutzername enthält nie `@`, damit er nicht mit einer E-Mail-Adresse verwechselt
  wird. `Max` und `max` sind derselbe Name. Jeder kann seinen eigenen Benutzernamen unter *Konto* ändern; die Änderung
  wird protokolliert.
  Ein neuer Benutzername trägt keine Kombinationszeichen einer anderen Schrift, und ein Name, der sich von einem
  vorhandenen nur durch Akzente unterscheidet (`josé` neben `jose`), gilt als vergeben. Manche Schriften erlauben zwei
  Eingaben für dasselbe Zeichenbild; Tesserarr speichert die von Unicode bevorzugte, und die Anmeldung gelingt mit
  beiden. Bestehende Konten behalten
  ihren Namen.
- **Anzeigename.** Der Name, den andere sehen. Emoji und die Verbinder, die eine Schrift braucht, sind erlaubt;
  Steuerzeichen und andere unsichtbare Zeichen werden abgelehnt.
- **Konto-Adresse.** Freiwillig. Sie gilt, sobald ihr Inhaber den Link geöffnet hat, der an sie geht, und sie ist
  eindeutig: eine Adresse, ein Konto. Sie liegt verschlüsselt in der Datenbank. Ein Betreiber kann sie auf der Seite des
  Nutzers eintragen (*Speichern und Bestätigungslink senden*), mit einer frischen Bestätigung durch den zweiten Faktor; die Regeln stehen unter
  [Personendaten](/tesserarr/de/admin/privacy/).
- **Adresse beim Anbieter.** Meldet sich jemand über einen Anbieter an (OIDC, Plex), speichert Tesserarr die Adresse,
  die der Anbieter genannt hat, beim jeweiligen Anmeldeweg. Die Seite des Nutzers zeigt sie getrennt von der Konto-Adresse. Sie ist
  nicht eindeutig, und keine Anmeldung ändert die Konto-Adresse.

Schickt ein Anbieter einen Namen in Form einer E-Mail-Adresse (etwa den User Principal Name von Entra ID), schlägt
Tesserarr den Teil vor dem `@` als Benutzernamen vor und nummeriert ihn, wenn er vergeben ist: `bob`, `bob2`.

## Die Liste am Handy

Die Nutzerliste, die Rollenmatrix, das Protokoll, die Medienfreigaben, die Satelliten, die API-Token und die offenen
Einladungen sind eine Art Liste. Auf einem breiten Bildschirm ist sie eine Tabelle. Am Handy ist sie ein Stapel Karten:
oben der Name, darunter die übrigen Spalten als beschriftete Zeilen und am Ende ein Pfeil, der den Eintrag öffnet.
Mehrere Aktionen einer Zeile fassen sich zu einem Knopf **Weitere Aktionen** zusammen, der ein kurzes Menü mit
ausgeschriebenen Aktionen öffnet; eine einzelne Aktion bleibt ein eigener Knopf. Nichts scrollt zur Seite, und kein Wort
wird in der Mitte getrennt.

Die Nutzerliste zeigt nur, was du zum Finden brauchst: den Namen, den Benutzernamen, die Rolle, den Anmeldeweg und ob
das Konto gesperrt ist. Sie zeigt 25 Konten je Seite; *Vorherige Seite* und *Nächste Seite* unter der Liste blättern
weiter. Eine Zeile ist ein Link: Sie öffnet die Seite des Kontos, auf der die Rolle, die Adressen, die zweiten Faktoren
und die Sperre liegen. Ein Anmeldeweg, den das Konto eingerichtet hat, der auf dieser Installation aber abgeschaltet ist,
steht dort als *Abgeschaltet*, nicht als *Aktiv*. Das Protokoll zeigt am Handy jeden Eintrag als kurze Karte: oben fett, was geschah, darunter wer
es getan hat, von wo und wann, die Einzelheiten auf Wunsch.

## Rollen

Ein Konto hat eine Rolle. Du änderst sie auf der Seite des Nutzers (Bereich *Rolle*) oder auf der Befehlszeile:

```bash
php artisan tesserarr:role:assign bob operator
```

Der Befehl nennt das geänderte Konto, zum Beispiel `Bob, bob (id 7)`. Die Änderung gilt ab der nächsten Anfrage dieser
Person; eine neue Anmeldung ist nicht nötig. Was jede Rolle darf, steht unter
[Rollen und Token](/tesserarr/de/admin/roles-and-tokens/).

Der erste Betreiber: Sobald die erste Einladung eingelöst ist, gibst du diesem Konto mit dem Befehl oben die Rolle
`operator`.

## Ein Konto sperren

Ein gesperrtes Konto wird bei seiner nächsten Anfrage abgemeldet, kann sich nicht anmelden, und seine Token gelten
nicht mehr. Eine Anfrage des Kontos, die noch läuft, wenn die Sperre oder eine Wiederherstellung wirksam wird,
ändert nichts mehr. Seine Daten bleiben erhalten. Die Sperre beendet außerdem jede Sitzung und jedes „Angemeldet bleiben“
endgültig (Entsperren bringt keines zurück) und widerruft die offenen Links, die das Konto ausgestellt hat oder die
für es ausgestellt wurden; die Rückfrage vor dem Sperren sagt, wie viele. Ein Adresswechsel, der noch auf seinen Link
wartet, und ein Anmeldeweg, der gerade verknüpft wird, verfallen ebenfalls. Eine Rolle zu vergeben, zu ändern oder zu
löschen
verlangt einen frischen Passkey oder Code der Authenticator-App und widerruft die offenen Einladungen, die das Konto
nicht mehr ausstellen dürfte. Auf der Seite des Nutzers liegt die Sperre im Gefahrenbereich am Ende; Tesserarr fragt
einmal nach, bevor es sperrt.

```bash
php artisan tesserarr:user:lock bob
php artisan tesserarr:user:unlock bob
```

Der letzte aktive Betreiber lässt sich weder sperren noch herabstufen oder entfernen. Sperren oder herabstufen kannst du
nur ein Konto, dessen Rechte du selbst hast: Ein Konto kann nie ein Konto ändern, das mehr darf als es selbst. Das eigene
Konto lässt sich in der Weboberfläche nicht sperren.

Die Seite eines Nutzers bietet nur an, was du mit diesem Konto tun darfst. Würde der Server ablehnen, steht dort statt
des Knopfes der Grund: Das Konto hat Rechte, die deinem fehlen, es ist der letzte Betreiber, oder für eine
Wiederherstellungs-Einladung fehlt das Recht, Einladungen auszustellen.

## Ein Konto entfernen

Auf der Seite des Nutzers löscht *Nutzer entfernen* im Gefahrenbereich ein Konto endgültig. Dafür braucht es das Recht,
Nutzer zu verwalten, und einen frischen zweiten Faktor. Tesserarr nennt vorher, was wegfällt:

- das Konto mit E-Mail-Adresse, Anmeldewegen, Sitzungen, zweiten Faktoren, Rolle, API-Token und individuellen
  Freigaben; der Zugang endet sofort (zu offenen Live-Verbindungen siehe unten);
- jede offene Einladung, die das Konto ausgestellt hat, wird widerrufen;
- noch wartende E-Mails für das Konto werden verworfen.

Was bleibt: Einträge im [Protokoll](/tesserarr/de/admin/audit-log/) nennen das Konto als `bob (entfernt)`, und eine
angenommene Einladung bleibt ohne Notiz und Adresse. Das Entfernen lässt sich hier nicht rückgängig machen; eine vorher
angelegte Sicherung enthält das Konto noch, und wer sie [zurückspielt](/tesserarr/de/admin/backups-and-upgrades/), holt
das Konto samt Zugang zurück.

**Offene Live-Verbindungen.** Seiten, die sich selbst aktualisieren, halten eine Verbindung offen. Entfernen, Sperren,
ein Rollenwechsel und ein entfernter zweiter Faktor schließen sie sofort. Kommt dieser Aufruf nicht an, schließt der
Live-Server sie bei seiner nächsten Prüfung, also innerhalb von etwa 30 Sekunden. Antwortet die Datenbank nicht (sie
ist gestoppt, hängt, oder eine Tabelle bleibt gesperrt), läuft der Live-Server weiter und behält die Verbindungen; nach
zwei Minuten ohne Antwort (spätestens nach etwa zweieinhalb) schließt er alle offenen Verbindungen. Neue
Live-Verbindungen lehnt er ab, solange die Datenbank nicht antwortet.

Niemand entfernt das eigene Konto, den letzten aktiven Betreiber oder ein Konto, das mehr darf als er selbst. Sperre ein
Konto, wenn du jemanden nur vorübergehend aussperren willst.

Jede Änderung auf dieser Seite landet im [Protokoll](/tesserarr/de/admin/audit-log/).

## Prüfe es

Sperren und Entsperren gehen auch ohne Oberfläche. Den letzten aktiven Betreiber kannst du nicht sperren; der Befehl
antwortet dann `Refused: … is the last active operator. Make another account an operator first.`

```bash
docker compose exec web php artisan tesserarr:user:lock bob
docker compose exec web php artisan tesserarr:user:unlock bob
```

```text
Account Bob, bob (id 2) locked.
Account Bob, bob (id 2) unlocked.
```
