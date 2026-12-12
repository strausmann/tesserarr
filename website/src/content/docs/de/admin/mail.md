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
im Klartext. Regle die Aufbewahrung dieses Ordners im Mailserver. Eine Zustellung, die nach der Übergabe scheitert, kann
die Mail zusätzlich im Ordner „Entwürfe“ zurücklassen, und eine Zustellung, die die Warteschlange nach einer
Zeitüberschreitung wiederholt, kann doppelt ankommen.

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
2. **Mit dem Mailkonto anmelden.** Bietet der Server es an, registriert sich Tesserarr als Client und zeigt einen
   **Code**. Öffne die Anmeldeseite des Mailservers, melde dich als Absenderkonto an und gib den Code ein; Tesserarr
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

Stalwart bietet je nach Konfiguration und DNS alle drei Suchwege, registriert Clients selbst und kennt die Anmeldung
per Code. Gib die Absenderadresse ein, wähle **Mit Mailkonto anmelden**, öffne die angezeigte Seite und bestätige. Der
Code gilt einige Minuten.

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
