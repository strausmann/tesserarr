---
title: Anmeldewege
description: Welche Anmeldewege es gibt, wie sie an Konten binden und wie weit einem vorgelagerten zweiten Faktor vertraut wird.
---

Du schaltest jeden Weg ein oder aus: Passkey, Benutzername und Passwort, OpenID Connect (mehrere Anbieter gleichzeitig),
Plex und die Kopfzeilen-Anmeldung eines Forward-Auth-Proxys (Authelia, oauth2-proxy und ähnliche, Entscheidung 0010).
Jeder Weg meldet ein bestehendes Konto an; keiner legt eines an (Entscheidung 0004).

**Zweiter Faktor eines vorgelagerten Anbieters.** Je Anmeldeweg wählst du (Entscheidung 0015):

| Einstellung | Für |
| --- | --- |
| Eigenen zweiten Faktor von Tesserarr verlangen | jeden Weg |
| Der vorgelagerten Anmeldung vertrauen | jeden Weg |
| Vertrauen, wenn belegt (`amr` im ID-Token dieser Anmeldung) | OpenID Connect |

„Wenn belegt“ liest nur den Claim `amr` des aktuellen ID-Tokens und prüft `auth_time` gegen `max_age`; fehlt der Claim,
gilt es als nicht belegt.

## Passwort und Passkey

Beide sind an, bis du sie abschaltest. Ein abgeschalteter Weg antwortet für jeden Namen gleich mit 403, so erfährt
niemand, welche Konten es gibt; Anmeldeseite und Einladung zeigen nur die eingeschalteten Wege.

- **Passwort:** Der Anmeldename ist der Benutzername oder eine **bestätigte** Konto-Adresse. Jeder Versuch prüft genau
  einen Passwort-Hash (einen Platzhalter gleicher Kosten, wenn kein Konto passt) und dauert mindestens die Timebox der
  Anmeldung (`TESSERARR_SIGN_IN_TIMEBOX_MS`). Grenzen mit der Antwort „zu viele Versuche“: 5 je Minute für einen eingegebenen Namen
  von einer Adresse, 20 je Stunde für einen eingegebenen Namen, 30 je Minute je Adresse. Dazu erlaubt ein Konto 5
  Versuche je Minute von einer Adresse (eine erfolgreiche Anmeldung setzt diese Minute zurück) und 20 Fehlversuche je
  Stunde, über Benutzername und Adresse zusammen, gezählt vor der Passwortprüfung; danach scheitert es wie bei einem
  falschen Passwort, auch mit dem richtigen, bis die Stunde vorbei ist. So verrät die Grenze eines Namens nie, welche
  Adresse zu ihm gehört. Wird eine Stunde zum ersten Mal ausgeschöpft, vermerkt das Audit-Log es, und der Inhaber bekommt
  eine Mail (mit seinem PGP-Schlüssel verschlüsselt, falls vorhanden): Die Passwort-Anmeldung ist bis zu dieser Uhrzeit
  pausiert; ein Konto mit Passkey erfährt, dass dieser weiter funktioniert. Ohne bestätigte Adresse gibt es nur den Audit-Eintrag. Kein Drosselschlüssel enthält einen Namen oder eine Adresse: Es sind
  HMACs mit dem Blind-Index-Schlüssel.
- **Passkey:** Benutzerverifikation ist Pflicht (Fingerabdruck, Gesicht, PIN), der Passkey ist auffindbar, es wird kein
  Name getippt. Passkeys sind an `TESSERARR_PASSKEY_RP_ID` gebunden (Vorgabe: der Host von `APP_URL`).

## Sicherheitsänderungen bestätigen

Sicherheitsänderungen brauchen einen frischen zweiten Faktor des angemeldeten Kontos für genau diese Änderung, gültig
fünf Minuten und einmal: Passkey hinzufügen, umbenennen oder entfernen, Passwort setzen oder ändern, TOTP einrichten,
ersetzen oder entfernen, neue Wiederherstellungscodes, die bestätigte Konto-Adresse ändern, der eigene PGP-Schlüssel,
ein API-Token ausstellen und jede Änderung der Mail-Einstellungen (das Absendekonto, seine Zugangsdaten und die Regel für
Empfänger ohne Schlüssel). Die Seite der Mail-Einstellungen selbst, die Serversuche, die Testmail und die Schritte, die
eine schon begonnene Anmeldung abschließen, brauchen keine.

Ein Passkey oder ein TOTP-Code bestätigt; das Passwort nur bei einem Konto ohne beides, und nur, um das erste davon
einzurichten. Ein sitzungsweites „Passwort bestätigen“ gibt es nicht mehr.

## Ersteinrichtung

Siehe [Ersteinrichtung](/tesserarr/de/install/first-run/): Solange es keinen Betreiber gibt, macht der Einrichtungscode
den ersten.
