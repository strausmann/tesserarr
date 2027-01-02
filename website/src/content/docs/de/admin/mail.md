---
title: Mail
description: Einladungen und Wiederherstellungslinks per SMTP oder JMAP verschicken, mit PGP/MIME verschlüsselt, wenn der Empfänger einen Schlüssel hat.
---

Tesserarr verschickt Einladungen, Wiederherstellungs-Einladungen, die Links, die eine Konto-Adresse bestätigen, und kurze
Hinweise an ein Konto (ein Wiederherstellungslink wurde ausgestellt, die Adresse ändert sich). Alle gehen von
**einem Absenderkonto** hinaus, das du auf der Seite **Mail-Einstellungen**
einrichtest (`/settings/mail`, **Mail & PGP** unter „Verwaltung“ in der Navigation, außerdem verlinkt im Einladungsdialog; eine Änderung fragt vor dem Speichern nach einem frischen Passkey oder Authenticator-Code). Mail ist freiwillig: Ohne sie gibst du Links selbst weiter, und Konten melden sich ohne Adresse an.

Jede Mail läuft über die Warteschlange, verschlüsselt (der Auftrag enthält Empfänger und Link). Weder Adresse noch Link
landen in einem Log, im Protokoll oder in einer Fehlermeldung; eine gescheiterte Zustellung wird nur mit Art und Code
protokolliert.
Die Warteschlange ist die Datenbank der Anwendung und nichts anderes. Mit einer anderen `QUEUE_CONNECTION` als
`database` oder einer `DB_QUEUE_CONNECTION`, die eine andere Datenbank nennt, brechen Web-Container,
`tesserarr:migrate`, Scheduler und Worker mit einer Meldung ab, die die zu ändernde Variable nennt.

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

   NAT64 gilt als privat: Auf einem Host, der IPv4-Server nur über NAT64 und DNS64 erreicht, löst der Name eines
   öffentlichen Mailservers auf eine Adresse des NAT64-Präfixes auf (`64:ff9b::/96` und `64:ff9b:1::/48`) und wird
   abgelehnt, weil eine solche Adresse zu jeder IPv4-Adresse führen kann, auch in dein eigenes Netz.
   **Mailserver in privaten Netzen erlauben** lässt ihn durch, und damit auch jede andere private Adresse. Soll die
   Prüfung bleiben, gib dem Host eine IPv4-Adresse oder nimm einen Mailserver mit einer eigenen IPv6-Adresse.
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

Anmeldung, Token und App-Passwort gehen an den Server, den die Seite anzeigt. Wurde er inzwischen neu gesucht (anderer
Tab, andere Sitzung), wird der Schritt abgelehnt, und du prüfst die angezeigte Adresse.

Jede Anfrage an den Mailserver läuft ohne Proxy aus der Umgebung (`HTTPS_PROXY` und Verwandte), und eine komprimierte
oder mehr als 4 MiB große Antwort wird nicht gelesen.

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

Jede Mail geht über die Warteschlange und wird bis zu dreimal versucht, im Abstand von 30 s und 120 s (der Worker des
Images läuft mit `--tries=3`). Was ein fehlgeschlagener Versuch zurücklässt und worauf du dich verlassen kannst, hängt
davon ab, wie das Konto sendet.

### Wo du eine gestoppte Mail siehst

Eine Mail, die endgültig scheiterte, ist ein **fehlgeschlagener Auftrag**. Die Zeile **Queue-Worker** im
[Selbsttest](/tesserarr/de/admin/status/#selbsttest) warnt, wenn es welche aus den **letzten 7 Tagen** gibt: Sie nennt ihre
Zahl und die Gründe (`submission_unknown`, `draft_not_removed`, `smtp_timeout` für eine aus Zeitgründen
abgebrochene SMTP-Zustellung, `smtp_answer_too_large` für eine, deren Server viel zu viel antwortete, `max_attempts` für einen Auftrag, den die Warteschlange
beendete, weil er zu oft versucht wurde, `delivery`), nie eine Adresse oder einen Link. Der Eintrag nennt den Grund und
nichts vom Empfänger.

Der Grund `key_expired` oder `key_revoked` heißt: Der Schlüssel verschlüsselt nicht mehr, seit die Mail eingereiht
wurde. Bei einer Einladung steht außerdem im Audit-Protokoll, dass sie nicht zugestellt wurde
(`invitation.mail_failed`), mit dem Grund.

Der Grund `key_check` heißt: Die Prüfung des Empfängerschlüssels kam in keinem Versuch zu Ende, etwa auf einem
überlasteten Host. Über den Schlüssel selbst sagt das nichts.

Auf der Konsole:

- `artisan queue:failed` listet sie.
- `artisan queue:forget <id>` entfernt einen, nachdem du ihn angesehen hast (die Warnung geht mit ihm), `artisan queue:flush`
  entfernt alle.
- `artisan queue:retry <id>` reiht einen mit frischer Versuchszählung wieder ein. Das ist nach einem unbekannten Ausgang
  sicher: Tesserarr merkt sich 30 Tage lang, dass für diese Mail ein Senden begonnen hat (siehe unten), und sieht zuerst
  nach der Mail. Fehlgeschlagene Aufträge, die älter als 29 Tage sind, werden jede Nacht entfernt, einen Tag bevor die Erinnerung an den
  ersten Versuch verfällt; ein Wiederholen eines noch vorhandenen Auftrags sieht deshalb immer zuerst nach. **Sieh vor einem
  `queue:retry` einer Mail mit unbekanntem Ausgang selbst in den Ordnern Gesendet und Entwürfe des Sendekontos nach**: Die
  Erinnerung kann fehlen (siehe den nächsten Abschnitt).

### JMAP: keine Doppelzustellung, kein Entwurf bleibt zurück

- **Eine Message-ID für alle Versuche.** Jede Mail bekommt ihre Message-ID beim Einreihen, und jeder Versuch trägt sie. Sie
  enthält die Zeit des Einreihens und Zufallsbits, nie den Empfänger oder etwas vom Inhalt.
- **Die Erinnerung braucht einen Cache, der seine Daten behält.** Der Vermerk liegt im Cache der Anwendung (`CACHE_STORE`).
  `database` (die Voreinstellung) und `redis` ohne Verdrängung halten ihn die 30 Tage. Bei `array`, bei `file` in einem eigenen
  Container, nach `artisan cache:clear` oder wenn Redis Schlüssel verdrängt, ist er weg. Dann sagt die Zählung der Queue nach
  einem beendeten Worker weiterhin „zweiter Versuch“, aber **ein `queue:retry` wird nicht erkannt**: Sieh zuerst in Gesendet und
  Entwürfen nach. Lässt sich der Cache nicht schreiben oder lesen, wird nichts gesendet, und der fehlgeschlagene Auftrag sagt
  `ledger_unavailable` (nichts wurde gesendet).
- **Der erste Versuch sendet sofort.** Es kann noch nichts doppelt sein, und ein belegtes oder fehlerhaftes Konto soll keine
  normale Mail aufhalten. Vor dem Senden vermerkt Tesserarr, dass für diese Message-ID ein Senden beginnt (ein Zähler im Cache
  der Anwendung, `CACHE_STORE`, mit einem Hash der Message-ID, ohne Adresse, ohne Link; er verfällt nach 30 Tagen).
- **Nachsehen vor dem Senden, ab dem zweiten Versuch.** Ein Versuch sieht zuerst nach, wenn der Vermerk sagt, dass ein früherer
  begann (das deckt einen Worker, der nach dem Hinausgehen der Anfrage beendet wurde, und `queue:retry`), oder wenn die
  Warteschlange sagt, dass es der zweite Versuch ist. Er fragt das Sendekonto, ob die Mail schon da ist: nach ihrer
  Message-ID (der `header`-Filter von `Email/query`, RFC 8621 §4.4.1), und wenn das nichts findet, in den Ordnern
  **Gesendet und Entwürfe ohne den Suchindex** (`Email/query` mit `inMailbox` und `after`, neueste zuerst, ab fünf Minuten
  vor dem Einreihen der Mail, höchstens 150 Nachrichten). Die leere Antwort der Suche ist kein Beweis: Der Index kann
  hinterherhinken oder auf dem Server abgeschaltet sein. Nur wenn beides leer ist, ist die Mail neu.
  - Gefunden, und kein Entwurf mehr: Sie ging hinaus. Sie wird **nicht noch einmal gesendet**.
  - Gefunden als Entwurf: Er wird übermittelt, eine zweite Kopie wird nicht importiert.
- **Lässt sich das Nachsehen nicht zu Ende führen** (der Server antwortet mit einem Fehler, eine Antwort ist unvollständig, die
  Verbindung scheitert, oder im Zeitfenster liegen mehr Nachrichten, als gelesen werden; eine vom Server verkürzte Seite wird
  dort weitergelesen, wo sie endete, und eine Änderung des Kontos während des Lesens oder zwei Ordner, die verschiedene Zustände des Kontos melden, oder ein Zustand, der vom vor den Ordnern erfragten abweicht, beginnen das Lesen noch einmal), wurde
  in diesem Versuch nichts gesendet, also sieht der nächste Versuch erneut nach. **Erst der letzte Versuch** sagt
  `submission_unknown` und hört auf: Die früheren können die Mail gesendet haben.
- **Eine abgelehnte Übermittlung** zerstört den Entwurf, den Tesserarr importiert hatte (`Email/set` destroy,
  RFC 8621 §4.6). Der Auftrag scheitert mit dem Typ der Ablehnung (zum Beispiel `forbiddenToSend`). Im Ordner „Entwürfe“
  bleibt nichts von der Mail.
- **Eine Verbindung, die nie stand** (der Host löst nicht auf, die Verbindung wird abgelehnt, der TLS-Aufbau scheitert),
  hat nichts gesendet und wird wie jeder andere Fehler wiederholt. Eine Zeitüberschreitung oder eine abgebrochene
  Verbindung, nachdem die Anfrage hinausging, gehört nicht dazu: siehe `submission_unknown`.
- **Zeit.** Alle Anfragen für eine Mail, **einschließlich einer Token-Erneuerung und des Wartens auf deren Sperre** (höchstens
  10 s), brauchen zusammen höchstens 45 s. Der Worker beendet einen Auftrag nach 60 s, und die Warteschlange gibt ihn nach
  `retry_after` (standardmäßig 90 s, `DB_QUEUE_RETRY_AFTER`) an einen zweiten Worker. Halte `retry_after` über 60 s.
- **Der Notfall-Mailer** (`MAIL_MAILER=jmap`) nutzt denselben Vermerk und dieselben Regeln: Das erste Senden geht sofort hinaus,
  ein Senden für eine Message-ID, die schon vermerkt war, sieht zuerst nach, mit der Zeit des Einreihens aus der Message-ID.
  Er unterscheidet sich dort, wo es keine Warteschlange gibt: Er hat keine Versuchszählung, die er hinzunehmen könnte (nur den
  Vermerk), er erneuert kein Token (festes Token oder App-Passwort), und seine 45 s beginnen mit seiner ersten Anfrage.

| Grund im fehlgeschlagenen Auftrag | Was geschah | Was Tesserarr tut | Was du tust |
|---|---|---|---|
| `submission_unknown` | Die Anfrage, die die Mail übermittelt, ging hinaus, und ihre Antwort kam nie (Zeitüberschreitung, abgebrochene Verbindung, 5xx eines Gateways), oder das Nachsehen in den Ordnern ließ sich nicht zu Ende führen. Der Server kann die Mail gesendet haben und einen Entwurf davon halten. | Versucht es nach der Wartezeit erneut, und der nächste Versuch sieht zuerst nach der Mail. Lässt sich das Nachsehen im letzten Versuch nicht zu Ende führen, **hört es auf** (und nach einem `queue:retry` sieht schon der erste Versuch nach). | Sieh in den Ordnern **Gesendet und Entwürfe** des Sendekontos nach. Lösche dort einen Entwurf davon (er kann den Link im Klartext enthalten). Ging die Mail hinaus, oder du kannst es nicht erkennen, **widerrufe die Einladung und stelle eine neue aus**: Der alte Link kann in einem Postfach liegen. |
| `draft_not_removed:<Ablehnung>` | Der Server lehnte die Mail ab (`<Ablehnung>`, zum Beispiel `forbiddenToSend`), und der Entwurf ließ sich nicht zerstören. | Versucht es erneut; der nächste Versuch findet den Entwurf, übermittelt ihn noch einmal und zerstört ihn wieder, wenn das abgelehnt wird. | Lösche den Entwurf im Ordner „Entwürfe“ des Sendekontos, wenn die Versuche aufgebraucht sind. |
| `max_attempts` | Der Worker wurde im letzten Versuch beendet, nach einer Ablehnung und vor dem Zerstören des Entwurfs. Es bleibt kein Versuch, der aufräumt. | Nichts. | Sieh in den Ordner „Entwürfe“ des Sendekontos und lösche einen Entwurf der Mail. |

Die Testmail auf der Einstellungsseite nennt `submission_unknown`, `draft_not_removed`, `key_check`, `smtp_timeout` und `smtp_answer_too_large` ebenfalls.

### SMTP: die Mail kann doppelt ankommen

Bei einem SMTP-Konto bekommt die Mail dieselbe Message-ID und dieselben Versuche, aber **nichts wird geprüft**: SMTP hat
keinen Weg, den Server zu fragen. Eine Zeitüberschreitung, nachdem der Server die Nachricht angenommen hat, oder ein
Worker, der während der Zustellung endet, lässt den nächsten Versuch **die Mail ein zweites Mal senden**. Es gibt keinen
Entwurf, und der gescheiterte Auftrag nennt nur die Klasse des Fehlers:
`delivery`, oder `smtp_timeout`, wenn die Zustellung aus Zeitgründen abgebrochen wurde. Führt das Konto einen Ordner „Gesendet“,
sieh dort nach, bevor du die Mail erneut einreihst; das Protokoll des Mailservers sagt den Rest.

Eine Zustellung hat insgesamt 45 Sekunden, die Testmail der Einstellungsseite 15, dazu kommt die Auflösung des
Servernamens, die der Resolver des Hosts begrenzt. Eine SMTP-Zustellung, die länger braucht, wird abgebrochen, egal wie
der Server antwortet (`smtp_timeout`), mit dem Konto der Einstellungsseite ebenso wie mit `MAIL_MAILER=smtp`. Die Mail der
Warteschlange wird dann wie nach jeder abgebrochenen Zustellung erneut versucht. Dasselbe gilt für einen Server, der viel zu viel antwortet (`smtp_answer_too_large`): eine Zeile über 4 KiB oder mehr
als 64 KiB Antworten in einer Zustellung. Verschlüsselte Verbindungen brauchen
TLS 1.2 oder neuer.

## SMTP

Für einen Mailserver ohne JMAP oder ein Relay im eigenen Netz: Server, Port, Verschlüsselung (STARTTLS auf 587, TLS von
Anfang an auf 465 oder STARTTLS nur wenn angeboten), Benutzername und Passwort, falls der Server sie verlangt, und der
Absender. Ein gespeichertes Passwort wird nie wieder angezeigt; lass das Feld leer, um es zu behalten. „Wenn angeboten“
sendet eine Mail im Klartext, wenn der Server kein STARTTLS anbietet, aber nur ohne Benutzernamen: Mit Anmeldung ist
STARTTLS Pflicht, damit das Passwort nie unverschlüsselt übertragen wird.

Ein gespeichertes Passwort bleibt nur für denselben Server, Port und Benutzernamen und eine Verschlüsselung, die nicht
schwächer ist. Änderst du eines davon, verlangt das Formular das Passwort erneut: Es wird nie an einen Server
gesendet, für den es nicht eingegeben wurde.

## Verschlüsselung mit PGP

Einladungs-, Wiederherstellungs- und Bestätigungsmails werden als **PGP/MIME** (RFC 3156) verschlüsselt, wenn der
Empfänger einen Schlüssel hat: Der Betreff bleibt lesbar, Text und Link gibt es nur verschlüsselt.

- Wer ein Konto hat, hinterlegt seinen Schlüssel unter **Mein Konto** ([Verschlüsselung](/tesserarr/de/using/encryption/)).
- Für eine Einladung an jemand Neuen fügst du dessen öffentlichen Schlüssel neben der Adresse in den Einladungsdialog
  ein. Adresse und Schlüssel werden nur für diese eine Mail verwendet und nicht mit der Einladung gespeichert.

**Wenn sich eine Mail nicht einreihen lässt** (die Warteschlange liegt in der Datenbank, die in dem Moment ausfallen
kann), bleibt die Einladung bestehen: Dialog, Kommandozeile und API (`mail`: `queue_failed`) geben dir den Link zum
Weitergeben, und das Protokoll vermerkt `invitation.mail_failed` mit `queue_failed`, soweit es geht.

**Empfänger ohne PGP-Schlüssel:** Du legst fest, ob Mail an sie **unverschlüsselt** hinausgeht (Standard) oder
**gar nicht**. Mit **Nicht senden** wird die Einladung trotzdem erstellt, Dialog und Kommandozeile zeigen den Link zum
Weitergeben, und das Protokoll vermerkt `mail.withheld_no_key`. **Nicht senden** gilt für jede Mail, ohne Ausnahme: Ein
Konto ohne Schlüssel kann die Mail, die eine Adresse bestätigt, nicht anfordern (die Anfrage wird mit dem Hinweis
abgelehnt, zuerst einen Schlüssel zu hinterlegen, wofür es einen Passkey oder eine Authenticator-App braucht), die
Hinweise an ein Konto (ein Wiederherstellungslink wurde ausgestellt, die Adresse ändert sich) werden nicht verschickt,
und die Testmail wird abgelehnt.

**Sicherheitsmails** (der Hinweis auf einen Wiederherstellungslink, der Bestätigungslink und der Hinweis an die alte
Adresse) kommen zusammen mit der Änderung, um die es geht, in die Warteschlange und gehen deshalb nicht verloren, wenn
der Web-Prozess gleich danach endet. Jede Mail an ein Konto endet mit einem Eintrag im Audit-Protokoll, mit ihrer Art:
`mail.account_sent`, `mail.withheld_no_key` (kein Schlüssel und **Nicht senden**, ein zurückgehaltenes Konto oder ein
Schlüssel, der nicht verschlüsseln kann, mit Grund) oder `mail.account_failed` (keine bestätigte Adresse, kein
Mailkonto oder von der Warteschlange aufgegeben, mit Grund). Eine wartende Mail, die aus der Warteschlange genommen
wird (das Konto wird entfernt, oder ein Wiederherstellungslink endet mit dem Adresswechsel), bekommt
`mail.account_withdrawn`. Eine Mail an ein Konto, an der der Worker gerade arbeitet, bleibt bei ihm: Unmittelbar bevor er sie an den
Mailserver übergibt, prüft er, ob es das Konto noch gibt und, bei einem Wiederherstellungslink, ob der Link nicht
widerrufen wurde, und schreibt dann diesen einen Eintrag, statt zu senden. Auch eine wartende Einladung ohne Konto wird
nicht mehr gesendet, sobald die Einladung widerrufen ist; im Audit-Protokoll steht dann `invitation.mail_failed` mit
`revoked`. Eine bereits übergebene Mail lässt sich nicht
zurückholen. Geht der Bestätigungslink nicht hinaus, sagt das die Kontoseite mit Grund, ebenso die
Benutzerseite für einen Betreiber, der das Konto verwalten darf; sende ihn auf der Kontoseite erneut. Ist nicht sicher,
ob die Mail hinausgegangen ist, sagt die Seite genau das.

Es zählt, was beim **Versand** gilt, nicht nur, was beim Einreihen galt. Eine wartende Mail an ein Konto wird an den
Schlüssel verschlüsselt, den das Konto in diesem Moment hat, auch wenn beim Einreihen ein anderer oder keiner
hinterlegt war, und sie wird verworfen, wenn dieser Schlüssel nicht verschlüsseln kann. Eine Mail, die ohne
Verschlüsselung hinausginge, weil es keinen Schlüssel (mehr) gibt, wird nicht verschickt, sobald **Nicht senden** gewählt
ist. Ein Schlüssel, den du im Einladungsdialog einfügst, bleibt der dieser Mail. Eine verworfene Mail steht im Log und
im Protokoll (`mail.withheld_no_key`, bei einer Einladung zusätzlich `invitation.mail_failed`); für eine Einladung oder
einen Wiederherstellungslink stellst du einen neuen aus.

Ein Konto, das eine Wiederherstellung zurückhält
([Sicherungen und Aktualisierungen](/tesserarr/de/admin/backups-and-upgrades/)), wird genauso behandelt, was auch immer
die Einstellung sagt: An dieses geht nichts unverschlüsselt, bis es einen Schlüssel hinterlegt oder, wo Mail ohne
Schlüssel überhaupt verschickt wird, der Inhaber ohne Schlüssel weitermacht.

Schlüssel, die nicht verschlüsseln können, werden abgelehnt: ohne Verschlüsselungs-Unterschlüssel, abgelaufen,
widerrufen, ein privater Schlüssel oder mehr als ein Schlüssel im Block. Läuft ein Schlüssel ab, nachdem eine Einladung
eingereiht wurde, scheitert diese Mail, statt unverschlüsselt hinauszugehen.

Ein Block wird auch abgelehnt, wenn er etwas anderes enthält als die Pakete eines öffentlichen Schlüssels (etwa
komprimierte Daten). Prüfung und jede Verschlüsselung laufen in einem eigenen Prozess mit einer Grenze für Zeit und
Speicher und ohne die Umgebung der Anwendung. Für Webanfragen laufen höchstens drei gleichzeitig; sind alle belegt,
bittet die Seite um einen neuen Versuch. Ein Schlüssel, der hinterlegt werden soll und nicht durch die Prüfung kommt,
etwa mit ungewöhnlich großen Parametern, wird abgelehnt. Die üblichen Arten gehen durch. Kommt eine Prüfung beim
Versand nicht zu Ende, wird die Mail erneut versucht (bis zu drei Versuche) und nie unverschlüsselt verschickt; die
Einstellung für Empfänger ohne Schlüssel ändert daran nichts.

Was **Mein Konto** von einem Schlüssel zeigt, wird beim Hinterlegen festgehalten. Für Schlüssel, zu denen noch nichts
festgehalten ist (vorher hinterlegt), holt der Scheduler das nach, alle fünf Minuten einige
(`artisan tesserarr:pgp:check-keys` tut dasselbe sofort); bis dahin nennt die Seite den Schlüssel noch nicht geprüft.
Ein hinterlegter Schlüssel, der sich nicht entschlüsseln lässt, bleibt ungeprüft und steht mit der Kontonummer im
Protokoll.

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

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:setup:status
```

```text
...
mail           done            optional
...
```

`open` heißt, dass das Mail-Konto noch nicht eingerichtet und bereit ist. Eine gescheiterte Zustellung findest du mit
`docker compose logs worker`.
