---
title: Mail
description: Einladungen und Wiederherstellungslinks per SMTP oder JMAP verschicken, mit PGP/MIME verschlüsselt, wenn der Empfänger einen Schlüssel hat.
---

Tesserarr verschickt drei Arten von Mails: Einladungen, Wiederherstellungs-Einladungen und die Links, die eine
Konto-Adresse bestätigen. Alle gehen von **einem Absenderkonto** hinaus, das du auf der Seite **Mail-Einstellungen**
einrichtest (`/settings/mail`, **Mail & PGP** unter „Verwaltung“ in der Navigation, außerdem verlinkt im Einladungsdialog; eine Änderung fragt vor dem Speichern nach einem frischen Passkey oder Authenticator-Code). Mail ist freiwillig: Ohne sie gibst du Links selbst weiter, und Konten melden sich ohne Adresse an.

Jede Mail läuft über die Warteschlange, verschlüsselt (der Auftrag enthält Empfänger und Link). Weder Adresse noch Link
landen in einem Log, im Protokoll oder in einer Fehlermeldung; eine gescheiterte Zustellung wird nur mit Art und Code
protokolliert.

Tesserarr bewahrt keine Kopie einer verschickten Mail auf, wohl aber **das Mailkonto**: Über JMAP landet jede Mail im
Ordner „Gesendet“ des Sendekontos, mit der Adresse des Empfängers und, bei einem Empfänger ohne PGP-Schlüssel, dem Link
im Klartext. Regle die Aufbewahrung dieses Ordners im Mailserver. Was bei einer gescheiterten Zustellung geschieht,
steht unter [Zustellung und Wiederholungen](#zustellung-und-wiederholungen).

## JMAP (empfohlen)

1. **Mailserver finden.** Gib die Absenderadresse ein (zum Beispiel `tesserarr@example.org`). Tesserarr sucht die
   JMAP-Session ihrer Domain in dieser Reihenfolge:
   - das Konfigurationsdokument `https://ua-auto-config.example.org/.well-known/user-agent-configuration.json`
     (PACC, ein IETF-Entwurf),
   - den DNS-Eintrag `_jmap._tcp.example.org` (SRV) und `/.well-known/jmap` auf seinem Ziel,
   - `https://example.org/.well-known/jmap`.

   Es folgt höchstens drei Weiterleitungen, nur über https. Einen Server mit einer Adresse in einem privaten Netz (LAN,
   VPN, Carrier-Grade-NAT …) lehnt Tesserarr ab, bis du **Mailserver in privaten Netzen erlauben**
   einschaltest. Nichts gefunden? Setze den Haken bei **Session-Adresse selbst eingeben** und trage sie ein, zum
   Beispiel `https://mail.example.org/jmap/session`.
2. **Mit dem Mailkonto anmelden.** Bietet der Server es an, versucht Tesserarr, sich als Client zu registrieren, und
   zeigt einen **Code**. Ein Server kann diese Registrierung ablehnen (siehe Beispiel Stalwart); die Seite sagt es dann,
   öffnet das Feld **Client-ID** und lässt die anderen Wege darunter offen. Öffne die Anmeldeseite des Mailservers, melde dich als Absenderkonto an und gib den Code ein; Tesserarr
   bemerkt das im Abstand, den der Server vorgibt. Dafür muss der Mailserver Tesserarr nicht erreichen können, es
   funktioniert also hinter jedem Reverse Proxy und Tunnel.

   Andere Wege, wenn der Server keine Anmeldung per Code kennt:
   - **Ein vom Admin des Mailservers registrierter Client** mit der Weiterleitungsadresse, die die Seite zeigt
     (`https://<deine Instanz>/admin/mail/oauth/callback`). Tesserarr nutzt den Authorization-Code-Ablauf mit PKCE (S256).
   - **Ein Token oder ein App-Passwort** des Absenderkontos.

   Die Anmeldung muss das Senden erlauben (OAuth-Scope `urn:ietf:params:oauth:scope:mail`). Ohne ihn antwortet der
   Server, als gäbe es das Senden nicht; Tesserarr sagt das und speichert nichts.
3. **Testmail senden.** Sie geht an die bestätigte Adresse deines eigenen Kontos.

Tokens werden mit dem Schlüssel für Personendaten (`TESSERARR_PII_KEY`) verschlüsselt gespeichert. Tesserarr erneuert
das Zugriffstoken kurz vor Ablauf, immer nur ein Prozess zugleich: Der Mailserver stellt jedes Mal ein neues
Aktualisierungstoken aus und widerruft die ganze Anmeldung, wenn ein altes zurückkommt. Lehnt der Mailserver die
Erneuerung ab, zeigt das Konto **Neue Anmeldung nötig**, und es geht keine Mail hinaus, bis du dich neu anmeldest.
Tesserarr weicht nie auf einen anderen Versandweg aus.

### Beispiel: Stalwart

Stalwart bietet je nach Konfiguration und DNS alle drei Suchwege und die Anmeldung per Code, lässt Tesserarr aber **keinen**
Client für die Anmeldung per Code selbst registrieren: Die Registrierung eines Geräte-Clients, der spontan angelegt
wird, lehnt es ab. Die Seite sagt dann, dass der Server Tesserarr keinen Client registrieren lässt. Wähle eines davon:

- Bitte den Admin des Mailservers, einen Client für die Anmeldung per Code zu registrieren (Grant-Typ
  `urn:ietf:params:oauth:grant-type:device_code`), und gib seine **Client-ID** ein. Wähle dann **Mit Mailkonto anmelden**,
  öffne die angezeigte Seite und bestätige. Der Code gilt einige Minuten.
- Nimm stattdessen ein **Token** oder ein **App-Passwort** des Absenderkontos (unter den Anmeldewegen).

## Zustellung und Wiederholungen

Jede Mail geht über die Warteschlange und wird bis zu dreimal versucht, im Abstand von 30 s und 120 s. Über JMAP braucht
eine Mail je Versuch insgesamt höchstens 45 s (der Worker beendet einen Auftrag nach 60 s und gibt ihn nach `retry_after`,
90 s, an einen anderen Worker).

Jede Mail hat **eine Message-ID für alle ihre Versuche**. Bevor Tesserarr sendet, fragt es das Sendekonto nach dieser
Message-ID und nach einer Übermittlung der Nachricht. Eine Mail, die das Konto schon übermittelt hat, wird **nicht noch
einmal gesendet**; ein Entwurf, den ein früherer Versuch zurückließ, wird übermittelt, statt eine zweite Kopie zu
importieren.

Lehnt der Server eine Übermittlung **ab**, zerstört Tesserarr den Entwurf, den es importiert hatte (`Email/set` destroy,
RFC 8621 §4.6). Der Auftrag scheitert mit dem Fehlertyp der Ablehnung (zum Beispiel `forbiddenToSend`); im Ordner
„Entwürfe“ bleibt nichts von der Mail.

Zwei Ausgänge sind besonders, und der gescheiterte Auftrag nennt sie (`MailDeliveryFailed … submission_unknown` oder
`draft_not_removed`, nie den Empfänger oder den Link):

| Grund | Was geschah | Was Tesserarr tut | Was du tust |
|---|---|---|---|
| `submission_unknown` | Die Anfrage, die die Mail übermittelt, ging hinaus, ihre Antwort kam nie (Zeitüberschreitung, abgebrochene Verbindung, 5xx eines Gateways). Der Server kann die Mail gesendet haben. | Versucht es nach der Wartezeit erneut; der nächste Versuch erkennt es an der Message-ID. Kann der Server so nicht gefragt werden (kein `header`-Filter in `Email/query`, RFC 8621 §4.4.1), versucht es **nicht** erneut. | Sieh im Ordner „Gesendet“ des Sendekontos nach, bevor du erneut einlädst. |
| `draft_not_removed` | Der Server lehnte die Mail ab, und der Entwurf ließ sich nicht zerstören. | Versucht es erneut, wenn das Konto nach der Message-ID gefragt werden kann: Es findet den Entwurf, übermittelt ihn noch einmal und zerstört ihn wieder, wenn das abgelehnt wird; sonst hört es auf. | Lösche den Entwurf im Ordner „Entwürfe“ des Sendekontos: Er kann den Link im Klartext enthalten. |

Die Testmail auf der Einstellungsseite nennt dieselben zwei Gründe.

## SMTP

Für einen Mailserver ohne JMAP oder ein Relay im eigenen Netz: Server, Port, Verschlüsselung (STARTTLS auf 587, TLS von
Anfang an auf 465 oder STARTTLS nur wenn angeboten), Benutzername und Passwort, falls der Server sie verlangt, und der
Absender. Ein gespeichertes Passwort wird nie wieder angezeigt; lass das Feld leer, um es zu behalten. „Wenn angeboten“
sendet eine Mail im Klartext, wenn der Server kein STARTTLS anbietet, aber nur ohne Benutzernamen: Mit Anmeldung ist
STARTTLS Pflicht, damit das Passwort nie unverschlüsselt übertragen wird.

## Verschlüsselung mit PGP

Einladungs-, Wiederherstellungs- und Bestätigungsmails werden als **PGP/MIME** (RFC 3156) verschlüsselt, wenn der
Empfänger einen Schlüssel hat: Der Betreff bleibt lesbar, Text und Link gibt es nur verschlüsselt.

- Wer ein Konto hat, hinterlegt seinen Schlüssel unter **Mein Konto** ([Verschlüsselung](/tesserarr/de/using/encryption/)).
- Für eine Einladung an jemand Neuen fügst du dessen öffentlichen Schlüssel neben der Adresse in den Einladungsdialog
  ein. Adresse und Schlüssel werden nur für diese eine Mail verwendet und nicht mit der Einladung gespeichert.

**Empfänger ohne PGP-Schlüssel:** Du legst fest, ob solche Mails **unverschlüsselt** hinausgehen (Standard) oder
**gar nicht**. Mit **Nicht senden** wird die Einladung trotzdem erstellt, Dialog und Kommandozeile zeigen den Link zum
Weitergeben, und das Protokoll vermerkt `mail.withheld_no_key`.

Schlüssel, die nicht verschlüsseln können, werden abgelehnt: ohne Verschlüsselungs-Unterschlüssel, abgelaufen,
widerrufen, ein privater Schlüssel oder mehr als ein Schlüssel im Block. Läuft ein Schlüssel ab, nachdem eine Einladung
eingereiht wurde, scheitert diese Mail, statt unverschlüsselt hinauszugehen.

Ein hinterlegter Schlüssel, der inzwischen abgelaufen ist oder widerrufen wurde, fällt auf, bevor etwas verschickt
wird: **Mein Konto** markiert ihn, ein Bestätigungslink für das Konto wird mit dem Hinweis abgelehnt, den Schlüssel zu
ersetzen oder zu entfernen (das Protokoll vermerkt `email.request` als abgelehnt), eine Wiederherstellungs-Einladung
zeigt ihren Link, statt ihn zu mailen, und die Testmail nennt den Grund.

## Kommandozeile

```shell
php artisan tesserarr:invite --mail=sam@example.org --pgp-key=/tmp/sam.asc
php artisan tesserarr:invite:recovery alice --mail
```

`--mail` verschickt den Link zusätzlich; `--pgp-key` nennt eine Datei mit dem öffentlichen Schlüssel des Empfängers.
Eine Wiederherstellungs-Einladung mit `--mail` geht an die bestätigte Adresse des Kontos, verschlüsselt mit seinem
Schlüssel, falls es einen hat. Die Adresse wird nie ausgegeben.

## Ohne Oberfläche

`MAIL_MAILER` wählt im Notfall einen anderen Mailer, siehe [Konfiguration](/tesserarr/de/install/configuration/): `smtp`
mit den Laravel-Variablen `MAIL_*` oder `jmap` mit `TESSERARR_JMAP_SESSION_URL` und einem Token oder App-Passwort.
Solange er gesetzt ist, sagt die Seite der Mail-Einstellungen das: Mail geht dann über diesen Mailer hinaus, und die
Testmail auf der Seite prüft das dort eingerichtete Konto, nicht den Mailer, der sendet.
