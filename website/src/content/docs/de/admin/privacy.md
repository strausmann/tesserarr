---
title: Personendaten
description: Was Tesserarr verschlüsselt, wie Adressen gefunden und bestätigt werden, der Schlüsselwechsel und wo der Schutz endet.
---

Tesserarr speichert so wenig Personendaten wie möglich, und was es speichert, liegt verschlüsselt in der Datenbank.

## Was verschlüsselt ist

| Daten | Wo | Wie |
| --- | --- | --- |
| Konto-Adresse (bestätigt, und die, die auf ihren Link wartet) | `users.email`, `users.pending_email` | verschlüsselt mit `TESSERARR_PII_KEY` (AES-256-GCM) |
| Adresse, die ein Anmeldeanbieter gemeldet hat | `identities.email` | genauso verschlüsselt |
| PGP-Schlüssel für verschlüsselte Mails | `users.pgp_public_key` | genauso verschlüsselt |
| Mails in der Warteschlange (der Bestätigungslink, später Einladungen) | `jobs`, `failed_jobs` | der Auftrag ist mit `APP_KEY` verschlüsselt; Aufträge leben kurz |
| Sitzungen (ein Formular mit Eingabefehler behält seine Eingaben dort) | `sessions` | verschlüsselt mit `APP_KEY` (`SESSION_ENCRYPT`, standardmäßig an) |

Der Fingerabdruck eines PGP-Schlüssels wird nicht im Klartext gespeichert: Er führt zum Schlüssel auf einem
Schlüsselserver und dort zu Name und Adresse. Was *Mein Konto* über einen Schlüssel zeigt (Fingerabdruck, Ablauf), wird
beim Hinterlegen vermerkt (bei früher hinterlegten Schlüsseln holt der Scheduler das nach), verschlüsselt wie der
Schlüssel (`users.pgp_key_facts`).

Eine Adresse wird über einen Blindindex gefunden: einen HMAC-SHA256 der Adresse mit einem eigenen Schlüssel,
`TESSERARR_BLIND_INDEX_KEY`. Die Adresse wird vorher vereinheitlicht (Leerzeichen außen entfernt, Unicode NFC,
Kleinbuchstaben, die Domain in ihrer ASCII-Form), damit `Alice@Example.org` und `alice@example.org` eine Adresse sind.
Ohne den Schlüssel verrät der Index nichts.

Beide Schlüssel kommen nur aus der Umgebung (siehe [Konfiguration](/tesserarr/de/install/configuration/)). Sie stehen
nie in der Datenbank, in einem Protokoll oder im Browser. Die Zentrale startet ohne sie nicht und lehnt einen
`TESSERARR_PII_KEY` oder früheren Schlüssel ab, der gleich `APP_KEY` ist.

## Adressen: freiwillig, eindeutig, bestätigt

- Ein Konto braucht keine Adresse; es meldet sich mit seinem Benutzernamen an.
- Eine Adresse gilt erst, wenn ihr Inhaber den Link geöffnet hat, der an sie geht. Der Link funktioniert einmal und
  60 Minuten lang. Bis dahin ist die Adresse 24 Stunden reserviert; danach kann ein anderes Konto sie eintragen, und das
  Konto, das sie hielt, wartet weitere 24 Stunden auf sie. Die Tabelle `email_reservation_history` merkt sich das mit dem
  Blindindex der Adresse, nicht mit der Adresse selbst.
- Eine Adresse gehört zu einem Konto. Wer eine Adresse einträgt, die ein anderes Konto hat oder reserviert, bekommt
  „Diese Adresse ist bereits einem anderen Konto zugeordnet“, ohne dass das andere Konto genannt wird. Ein Nutzer kann
  zehn Adressen pro Stunde prüfen; jede Ablehnung steht im Protokoll.
- Das Token des Links steht in seinem Fragment (`/email/confirm#…`), das der Browser nie mitschickt: Es landet in keinem
  Zugriffsprotokoll, Referer und keiner Sitzung. Der Link entsteht aus `APP_URL`, nie aus der Adresse, über die eine Anfrage kam, und die Instanz antwortet
  nur auf den Host von `APP_URL` (und `TESSERARR_TRUSTED_HOSTS`).
- Wird eine bestätigte Adresse geändert, bleibt die alte gültig, bis die neue bestätigt ist, und die alte Adresse
  erfährt von der Änderung.
- Adressen lassen sich nur eintragen, solange der Betreiber sie erlaubt (Einstellung `email.allowed`) und Mails
  verschickt werden können. Mit einem Mailer, der nur ins Protokoll schreibt, lässt sich nichts bestätigen.
- Die Adresse, die ein Anbieter meldet, bleibt bei diesem Anmeldeweg. Sie ist nicht eindeutig, und keine Anmeldung
  ändert je die Konto-Adresse. Hat ein Konto keine Adresse, bietet *Mein Konto* die Adresse des Anbieters zur Übernahme an.
- Die eigene bestätigte Adresse zu ändern braucht eine Bestätigung mit dem zweiten Faktor, auf jedem Weg (auch ein
  Betreiber auf seiner eigenen Nutzerseite).
- Ein Betreiber trägt auf der Seite eines Nutzers eine Adresse für ihn ein; sie gilt, sobald ihr Inhaber sie bestätigt.
  Dort lässt sich eine Reservierung auch sofort freigeben.

## Wer eine Adresse sieht

- Jeder sieht seine eigenen Adressen und seine eigene Aktivität unter *Mein Konto*.
- Die Konto-Adressen anderer sehen nur Inhaber von `users.view`.
- Das Protokoll speichert Kennungen, nie Adressen; die Namen werden beim Anzeigen nachgeschlagen. Eine Ausnahme: Der
  Eintrag über das Entfernen eines Kontos behält dessen Benutzernamen, damit das Protokoll es weiter benennen kann.
  Einträge, die eine Vorschauversion zu Freigabe-Regeln und Umbenennungen geschrieben hat, enthalten ebenfalls
  Benutzernamen: Das Protokoll wird nie umgeschrieben, sie gehen mit der
  [Aufbewahrungsfrist](/tesserarr/de/admin/audit-log/).
- Jeder Protokollkanal ersetzt Adressen durch `[email]`, auch in den Meldungen und Aufrufketten von Fehlern. Das
  Zugriffsprotokoll schreibt das Token eines Bestätigungslinks als `[redacted]`.

## Schlüssel wechseln

1. Den alten Schlüssel in `TESSERARR_PII_PREVIOUS_KEYS` eintragen (durch Komma getrennt, mehrere sind möglich) und den
   neuen in `TESSERARR_PII_KEY`. Für den Blindindex den alten Schlüssel in `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` und den
   neuen in `TESSERARR_BLIND_INDEX_KEY`.
2. Neu starten. Alles bleibt lesbar: Werte, die mit einem alten Schlüssel geschrieben wurden, werden weiter entschlüsselt,
   und eine Adresse wird unter dem alten Blindindex-Schlüssel weiter gefunden und bleibt eindeutig, bis die Rotation fertig ist.
3. Erst zählen, dann umschreiben:

   ```bash
   php artisan tesserarr:pii:rotate --dry-run
   php artisan tesserarr:pii:rotate
   ```

   Der Befehl schreibt jeden Wert mit dem aktuellen Schlüssel neu und berechnet den Blindindex neu, wenn ein alter
   Blindindex-Schlüssel gesetzt ist. Er arbeitet in Stapeln und lässt sich erneut starten. Er gibt nur Anzahlen aus.
4. Die alten Schlüssel entfernen und neu starten.

## Wie wir das prüfen

Ein Test läuft in der CI bei jedem Pull Request: `tests/Privacy/PlaintextSweepTest.php`, der Job „PHP — plain-text sweep
for personal data“. Er sucht den Klartext einer Adresse überall dort, wo die Anwendung ihn hinterlassen haben könnte.

Er lässt zehn Abläufe durch die Anwendung laufen, jeden mit einer eigens erfundenen Adresse:

1. eine neue Person per Mail einladen,
2. die Einladung mit einem Passwort einlösen,
3. eine Konto-Adresse anfordern und bestätigen,
4. mit der Adresse anmelden,
5. eine fehlgeschlagene Anmeldung mit der Adresse,
6. eine erste Anmeldung über einen OIDC-Anbieter, der eine Adresse meldet,
7. eine erste Anmeldung über den Header, der ebenfalls eine Adresse meldet,
8. eine Mail, die sich nicht zustellen lässt: einmal an einen Port, an dem niemand lauscht, und zweimal an einen
   Server, der den Empfänger in seiner Ablehnung nennt,
9. ein Formular, dessen Prüfung fehlschlägt,
10. ein Konto entfernen, während eine Mail dafür wartet.

Die Mail liefert ein echter Queue-Worker aus. Nach jedem Schritt sucht der Test:

- **In jeder Textspalte jeder Tabelle.** Die Spalten kommen aus der Datenbank selbst, eine später hinzugefügte Tabelle
  wird also durchsucht, ohne dass jemand sie in eine Liste einträgt. Dazu gehören die Warteschlange (`jobs`,
  `failed_jobs`), die Sitzungen und der Zwischenspeicher.
- **Nach der Adresse in drei weiteren Gestalten**: URL-kodiert und als Base64 an jeder der drei Stellen, an denen sie in
  einer Dreiergruppe von Bytes beginnen kann. Die Tabelle der Sitzungen legt ihre Nutzlast als Base64 ab.
- **In jeder gespeicherten Sitzung, entschlüsselt**, so wie die Anwendung sie mit ihrem Schlüssel liest. Ein
  fehlgeschlagenes Formular legt seine Eingabe in die Sitzung. Die Frage ist also, was eine geöffnete Sitzung sagt.
- **In jedem Protokoll**: den Protokolldateien, den Kanälen, die ein Container zeigt, und dem, was der Queue-Worker
  ausgegeben hat.

Ein Treffer an irgendeiner Stelle lässt den Test scheitern. Er nennt den Schritt, die Tabelle und Spalte (oder das
Protokoll) und die Gestalt.

Ein Anzeigename wird nur in den Sitzungen, der Warteschlange und dem Zwischenspeicher gesucht, und nur als gespeicherter
Text. Die Benutzerliste hält ihn absichtlich im Klartext, und ein Formular zeigt ihn nach einem Fehler wieder an,
eine entschlüsselte Sitzung darf ihn also enthalten. Eine gespeicherte Sitzung darf es nicht.

Der Lauf nutzt die Einstellungen des Betriebs: die Datenbank als Warteschlange, Sitzungsspeicher und Zwischenspeicher,
verschlüsselte Sitzungen und Protokollstufe `debug`. Die Vorgaben des Test-Kits würden diese Tabellen leer lassen, und
eine Suche in leeren Tabellen beweist nichts.

Jeder Schutz wurde außerdem einmal weggenommen, um zu sehen, dass der Test aus dem richtigen Grund rot wird. Das waren
die Verschlüsselung der Anbieter-Adresse, der verschlüsselte Queue-Auftrag, die Übersetzung eines Zustellfehlers und die
Schwärzung in einem Protokollkanal. Bei den Sitzungen waren es der Filter, der eine Adresse aus der zurückgespielten
Eingabe hält, und die Verschlüsselung der Sitzung selbst.

Was der Test nicht sieht: einen Wert, den ein Angreifer im Speicher der laufenden Anwendung findet, und ein Geheimnis an
einer Stelle, durch die der Test nicht läuft. Ein neuer Ablauf, der eine Adresse verarbeitet, gehört in diesen Test.

## Wo der Schutz endet

Die Verschlüsselung schützt vor einem gestohlenen Datenbankabzug, einer Sicherung und einem weitergegebenen Protokoll.
Sie schützt nicht vor jemandem, der die laufende Anwendung übernommen hat: Sie hält die Schlüssel, solange sie läuft.

## Prüfe es

Zählt nur und ändert nichts. Passt `TESSERARR_PII_KEY` nicht zur Datenbank, scheitert der Befehl mit
`Could not decrypt the data.`:

```bash
docker compose exec web php artisan tesserarr:pii:rotate --dry-run
```

```text
users.email: 0 of 1 would be re-encrypted
users.pending_email: 0 of 0 would be re-encrypted
...
```
