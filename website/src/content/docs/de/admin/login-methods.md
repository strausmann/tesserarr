---
title: Anmeldewege
description: Welche Anmeldewege es gibt, wie sie an Konten binden und wie weit einem vorgelagerten zweiten Faktor vertraut wird.
---

Du schaltest OpenID Connect (mehrere Anbieter gleichzeitig), Plex und die [Kopfzeilen-Anmeldung](#kopfzeilen-anmeldung-hinter-einem-forward-auth-proxy) eines Forward-Auth-Proxys (Authelia, oauth2-proxy und ähnliche, Entscheidung 0010) ein oder aus.
Passkey und Benutzername mit Passwort sind immer an, diese Version hat dafür keinen Schalter. Jeder Weg meldet ein bestehendes Konto an; keiner legt eines an (Entscheidung 0004).

**Zweiter Faktor eines vorgelagerten Anbieters.** Je Anmeldeweg wählst du (Entscheidung 0015):

| Einstellung | Für |
| --- | --- |
| Eigenen zweiten Faktor von Tesserarr verlangen | jeden Weg |
| Der vorgelagerten Anmeldung vertrauen | jeden Weg |
| Vertrauen, wenn belegt (`amr` im ID-Token dieser Anmeldung) | OpenID Connect |

„Wenn belegt“ liest nur den Claim `amr` des aktuellen ID-Tokens und prüft `auth_time` gegen `max_age`; fehlt der Claim,
gilt es als nicht belegt.

## Einen Weg Konten wegnehmen

Manche deiner Änderungen nehmen Konten einen Anmeldeweg weg: **einen OIDC-Anbieter entfernen**, **einen OIDC-Anbieter
abschalten** und **Plex oder die Kopfzeilen-Anmeldung abschalten** (Entscheidung 0025). Jede wird **abgelehnt, solange
ein Konto ohne jeden Anmeldeweg bliebe, der jetzt funktioniert**, und die Ablehnung nennt, wie viele Konten es sind:
„Konten, die ohne Anmeldeweg blieben: 3“. Es ändert sich nichts, und die Ablehnung steht als abgelehnt mit dieser
Zahl im Protokoll (nie mit den Konten).

- **Was als Anmeldeweg zählt**, ist, was die Seite des Kontos zählt, wenn seine Person einen Passkey löscht oder eine
  Identität trennt: ein gesetztes Passwort, ein Passkey, eine Identität bei einem eingeschalteten Anbieter, bei Plex
  oder der Kopfzeilen-Anmeldung (eine Identität nur, solange ihr Weg an ist). Ein Weg, den eine Wiederherstellung stillgelegt hat, zählt nicht, bis
  seine Person ihn wieder erlaubt (Entscheidung 0037), und der neue Weg einer Wiederherstellung, die noch auf den
  zweiten Faktor wartet, zählt nur, wenn das Konto keinen anderen hat. Ein Konto, das schon keinen funktionierenden Weg hat, zählt nicht: Die Änderung nimmt ihm nichts.
- **Gesperrte Konten zählen nicht.** Ein gesperrtes Konto kann sich ohnehin nicht anmelden, und es zu entsperren ist
  deine eigene Handlung: Stelle einem entsperrten Konto ohne Weg danach eine
  [Wiederherstellungs-Einladung](/tesserarr/de/admin/invitations/) aus.
- **Was tun, wenn abgelehnt wird:** Lass die Konten einen weiteren Weg verbinden (Passkey, Passwort, anderer Anbieter)
  oder stelle jedem eine Wiederherstellungs-Einladung aus (auf der Detailseite unter *Nutzer*, Abschnitt „Anmeldewege“,
  oder mit `tesserarr:invite:recovery`), dann versuche es noch einmal.
  Einschalten wird nie abgelehnt.
- Zwei Administratoren, die im selben Moment handeln, heben das nicht untereinander auf: Von zwei Änderungen, die
  zusammen ein Konto ohne Weg ließen, gilt die eine und wird die andere abgelehnt.
- **Was nicht geprüft wird,** weil Tesserarr es an den Einstellungen nicht sehen kann: ein falsches Client-Geheimnis, falsche
  Scopes oder ein falscher Issuer eines Anbieters (Issuer und Client-ID sind gesperrt, solange Identitäten bestehen), die
  Umgebungsvariablen der Kopfzeilen-Anmeldung (Geheimnis, Proxy-Adressen, die Subject-Kopfzeile: eine neue beginnt einen neuen
  Namensraum, niemand, der vorher angemeldet war, ist mehr bekannt), `TESSERARR_PASSKEY_RP_ID` und eine geänderte `APP_URL`
  (Passkeys sind an den Host gebunden). Prüfe sie gegen die [Konfiguration](/tesserarr/de/install/configuration/), bevor du
  sie änderst, und halte für dein eigenes Konto einen zweiten Weg bereit.
- Es gibt **keinen Kommandozeilen-Weg**, der einen Anmeldeweg entfernt; dort braucht es also keine Ausnahme. Die
  letzte Möglichkeit des Betreibers, das [Zurücksetzen eines Faktors](/tesserarr/de/admin/mfa-and-recovery/#wenn-jemand-sein-gerät-verloren-hat),
  ist mit Absicht ausgenommen: Es stellt dem Konto im selben Schritt eine Wiederherstellungs-Einladung aus, das Konto hat
  also immer einen Weg zurück.

## Passwort und Passkey

Beide sind immer an: Es gibt dafür keinen Schalter in der Oberfläche und keinen Befehl. Ein abgeschalteter Weg (Plex,
die Kopfzeilen-Anmeldung, ein Anbieter) antwortet für jeden Namen gleich mit 403, so erfährt niemand, welche Konten es
gibt; Anmeldeseite und Einladung zeigen nur die eingeschalteten Wege.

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

## OpenID Connect

Unter **Einstellungen → Anmeldung → OIDC-Anbieter** legst du beliebig viele Anbieter parallel an. Jeder aktive Anbieter
bekommt auf der Anmeldeseite und auf der Einladungsseite einen eigenen Knopf mit seinem Anzeigenamen und, wenn du eines
hochlädst, seinem Logo, in der von dir festgelegten Reihenfolge. Ein abgeschalteter Anbieter zeigt keinen Knopf, seine
Anmeldungen werden abgelehnt; die Konten behalten ihre Identitäten, ein erneutes Einschalten wirkt sofort. Wer einen
Anbieter entfernt, entfernt auch seine Identitäten. Beides wird
[abgelehnt, solange ein Konto ohne Anmeldeweg bliebe](#einen-weg-konten-wegnehmen).

**Das Logo** lädst du im Formular des Anbieters hoch, sobald er gespeichert ist: ein PNG-, JPEG- oder WebP-Bild mit
höchstens 256 KiB und 1024 × 1024 Pixeln. Tesserarr erkennt die Art am Inhalt der Datei, nicht an ihrem Namen; SVG wird
nicht angenommen (ein SVG kann Skript enthalten). Tesserarr speichert das Logo in seiner Datenbank und liefert es selbst
aus, die Anmeldeseite fragt also keine andere Seite an, und die Datenbanksicherung enthält es. Ein neues Logo ersetzt das
alte; „Logo entfernen“ bringt das neutrale Symbol zurück.

**Tesserarr beim Anbieter eintragen** als vertraulichen Client mit Authorization-Code-Flow, dazu:

- den **Issuer** genau so, wie der Anbieter sich in seinem Discovery-Dokument nennt (`issuer`), zum Beispiel
  `https://auth.example.org/application/o/tesserarr/` (authentik), `https://auth.example.org` (Authelia),
  `https://sso.example.org/realms/home` (Keycloak), `https://login.microsoftonline.com/<Mandanten-ID>/v2.0` (Entra ID,
  die mandantenspezifische Adresse, nie `common`), `https://zitadel.example.org` (Zitadel);
- die **Rückleitungsadresse**, die das Formular zeigt, `https://<Host von APP_URL>/auth/oidc/<Kurzname>/callback`. Sie
  enthält den Kurznamen: Wer ihn ändert, ändert sie auch beim Anbieter. Die Identitäten bleiben beim Anbieter (sie nennen
  seine interne ID, nicht den Kurznamen);
- Client-ID und Client-Geheimnis. Das Geheimnis wird verschlüsselt gespeichert und nie wieder angezeigt; ein leeres
  Feld behält es.
  Ein gespeichertes Geheimnis gehört zu seinem Issuer: Ändert sich der Issuer, gib das Geheimnis erneut ein.

Einen Anbieter anlegen oder entfernen und seinen Issuer, die Client-ID, das Vertrauen in den zweiten Faktor, `max_age`
oder die automatische Zuordnung ändern verlangt einen frischen eigenen zweiten Faktor; jede solche Änderung wird mit altem und
neuem Wert protokolliert (nie das Geheimnis). **Issuer und Client-ID bleiben fest, solange Konten über den Anbieter
verbunden sind:** Eine Identität ist der Anbieter plus das von ihm vergebene `sub`, und ein anderer Issuer könnte dasselbe
`sub` für eine andere Person schicken. Für einen anderen IdP lege ihn als neuen Anbieter an und schalte den alten ab.

Hat ein anderer Betreiber einen Anbieter geändert, nachdem deine Seite ihn angezeigt hat, wird deine Änderung abgelehnt
und nichts gespeichert: Lade die Seite neu und ändere ihn erneut.

Tesserarr nutzt den Code-Flow mit PKCE (S256), Nonce und State je Anbieter in der Sitzung, schickt `max_age`, nimmt nur
ID-Tokens an, die mit einem asymmetrischen, vom Anbieter angekündigten Verfahren signiert sind (nie `none`, nie mit dem
Client-Geheimnis), und prüft Aussteller, Empfänger, Ablauf und Nonce mit 60 Sekunden Uhr-Toleranz. Der Anbieter muss den
`nonce` der Anfrage im ID-Token zurückgeben, wie OpenID Connect es verlangt: Ein Token ohne ihn wird abgelehnt. Ein Token für mehrere
Empfänger muss die Client-ID von Tesserarr als berechtigte Partei (`azp`) nennen, und ein vorhandenes `azp` muss diese
Client-ID sein. Alles stammt aus dem
ID-Token des Token-Endpunkts, nichts aus der Rückleitungsadresse und nichts vom Userinfo-Endpunkt. Erlaubt sind 20
Anmeldestarts je Minute und Adresse.

**Ein Anbieter im eigenen Netz.** Tesserarr holt Discovery-Dokument, Schlüssel und Tokens selbst und verbindet sich
deshalb nur über https und nur zu öffentlichen Adressen. Einen Anbieter, dessen Hostname auf eine private Adresse
zeigt (etwa ein authentik neben Tesserarr), trägst du mit seinem Hostnamen in `TESSERARR_OIDC_PRIVATE_HOSTS` ein
([Konfiguration](/tesserarr/de/install/configuration/)). Die Einstellung gehört dem, der den Container betreibt; ein
Konto in der App kann den Server so nicht ins eigene Netz schicken. Die Verbindung geht an genau die geprüfte Adresse,
Weiterleitungen werden nicht verfolgt.

**Zweiter Faktor je Anbieter.** Jeder Anbieter hat seine eigene Vertrauenseinstellung; es gilt die des Anbieters, über
den die Sitzung angemeldet wurde. „Vertrauen, wenn belegt“ funktioniert mit authentik, Authelia und Keycloak (mit dem
Mapper „Authentication Method Reference (AMR)“), Entra ID (`amr` und `auth_time` als optionale Claims des ID-Tokens in
der App-Registrierung hinzufügen) und mit Vorbehalt Zitadel. Authelia und oauth2-proxy lassen sich auch als
Kopfzeilen-Anmeldung davorschalten; das ist ein [anderer Anmeldeweg](#kopfzeilen-anmeldung-hinter-einem-forward-auth-proxy) ohne `amr`. Egal wie das Vertrauen eingestellt ist: Ein Konto mit Verwaltungsrechten braucht immer einen eigenen zweiten Faktor. „Eigenen zweiten Faktor von Tesserarr verlangen“ fragt jedes Konto, das einen hat, ob Pflicht oder nicht; ein Konto ohne Faktor muss deshalb keinen einrichten ([wer einen zweiten Faktor braucht](/tesserarr/de/admin/mfa-and-recovery/#wer-einen-zweiten-faktor-braucht)).

### Automatische Zuordnung über die bestätigte Adresse

Standardmäßig aus, je Anbieter. Ist sie an, wird eine Anmeldung mit einer Identität, die Tesserarr noch nicht kennt,
einem bestehenden Konto zugeordnet, wenn und nur wenn:

- das ID-Token `email_verified: true` sagt (ein JSON-Wahrheitswert; der Text „true“ zählt nicht) und eine Adresse nennt;
- genau diese Adresse die **bestätigte** Konto-Adresse eines Kontos ist (eine nur eingetragene Adresse oder die
  Anbieter-Adresse einer anderen Identität zählt nicht);
- das Konto kein Verwaltungsrecht hat, aus keiner Rolle (solche Konten werden nur ausdrücklich verknüpft);
- das Konto nicht gesperrt ist und einen eigenen zweiten Faktor hat (Passkey oder Authenticator-App);
- das Konto bei diesem Anbieter keine Identität mit anderem Subject hat (dann wird abgelehnt und
  `identity.auto_link_conflict` protokolliert: Die Adresse wurde vielleicht neu vergeben, oder es ist ein
  Übernahmeversuch).

Jede solche Zuordnung wird protokolliert (`identity.auto_linked`, mit dem Anbieter) und an die bestätigte Adresse
gemeldet. Bis das Konto in einer Sitzung dieser Identität seinen eigenen zweiten Faktor nachweist, verlangt jede
Anmeldung darüber diesen Faktor, egal was die Vertrauenseinstellung sagt. Verliert das Konto diesen Faktor vorher (die
Person entfernt ihn, oder ein Betreiber setzt ihn nach Geräteverlust zurück), richtet die Identität keinen neuen ein:
Anmeldungen darüber werden abgelehnt und als `identity.auto_link_refused` protokolliert, eine offene Sitzung wird
abgemeldet. Das Konto richtet einen Faktor auf anderem Weg ein; danach verlangt die Identität ihn wieder. Die
Konto-Adresse ändert eine Anmeldung nie.

Wer bei diesem Anbieter eine Adresse kontrolliert, kann sich in das Konto mit dieser Adresse anmelden — nur für
Anbieter einschalten, die Adressen verlässlich bestätigen. Entra ID schickt kein `email_verified`, dort bleibt die
Option wirkungslos.

### Konten ohne Passwort

Ein Konto, das sich nur über OIDC anmeldet, hat kein Passwort, mit dem es die Einrichtung seines ersten zweiten Faktors
bestätigen könnte. Stattdessen zählt die Anmeldung selbst: Innerhalb von fünf Minuten nach einer frischen Anmeldung
(ihr `auth_time` innerhalb von `max_age` des Anbieters) bietet der Dialog „Mit dieser Anmeldung bestätigen“ an, einmal,
nur für den ersten Passkey oder die erste Authenticator-App und nur in dieser Sitzung. Danach bestätigt der neue Faktor
alles Weitere.

Administratoren bekommen nicht das Vertrauen von Tesserarr in den Anbieter: Ein Administrator, der sich nur über OIDC
anmeldet, braucht einen Anbieter, der für diese eine Bestätigung `auth_time` sendet. Ohne das gibt es kein „Mit dieser
Anmeldung bestätigen“, und der Betreiber muss den zweiten Faktor des Kontos zurücksetzen.

## Plex

Die Leute melden sich mit ihrem Plex-Konto an: **Mit Plex anmelden** auf der Anmeldeseite und auf der Einladungsseite.
Einschalten unter **Einstellungen → Anmeldung → Plex**. Bis dahin ist es aus.

So läuft es: Tesserarr holt bei plex.tv eine einmalige PIN, schickt den Browser zur Bestätigung zu plex.tv und fragt
einmal nach, wenn der Browser zurückkommt. Die PIN liegt in der Sitzung des Browsers, der sie gestartet hat, gilt
einmal und läuft zu dem Zeitpunkt ab, den plex.tv nennt (nie später als nach einer Stunde). Tesserarr kennt eine Person
an der **Nummer ihres Plex-Kontos**, nicht an ihrem Namen: Ein Name lässt sich ändern und an jemand anderen vergeben.
Der Plex-Token dient dieser einen Frage und wird verworfen; er wird weder gespeichert noch protokolliert noch irgendwo
angezeigt.

- Plex meldet nur ein bestehendes Konto an oder löst eine Einladung ein. Ohne Einladung legt es nie ein Konto an und
  ordnet auch nie über die Adresse zu: Die Adresse von Plex hat Tesserarr nicht bestätigt.
- Das Starten einer Anmeldung ist auf zehn pro Minute und Adresse begrenzt.
- Anfragen an plex.tv laufen über denselben geschützten Client wie OIDC: nur https, keine Weiterleitungen, kein Proxy
  aus der Umgebung, fünf Sekunden Verbindungsaufbau und zehn insgesamt, höchstens 1 MiB Antwort. Ein Hostname in
  `TESSERARR_OIDC_PRIVATE_HOSTS` darf auch auf eine private Adresse auflösen, `plex.tv` eingeschlossen; trag ihn nicht
  ein.
- **Zweiter Faktor.** Plex sagt Tesserarr nichts darüber, wie sich die Person angemeldet hat. Deshalb gibt es nur zwei
  Einstellungen: **den eigenen zweiten Faktor von Tesserarr verlangen** (Standard) und **der Plex-Anmeldung
  vertrauen**. „Vertrauen, wenn belegt“ wird nicht angeboten. Konten mit Verwaltungsrechten verlangen immer einen
  eigenen zweiten Faktor, egal was du wählst: Das Vertrauen gilt nur für normale Konten, für jede vorgeschaltete Methode
  (OIDC, Plex, Header).
- Plex einzuschalten und das Vertrauen zu ändern verlangt einen frischen zweiten Faktor; Ausschalten nicht, es wird aber
  [abgelehnt, solange ein Konto davon abhängt](#einen-weg-konten-wegnehmen).
- **Konten ohne Passwort.** Ein Konto, das sich nur mit Plex anmeldet, hat kein Passwort, mit dem es die Einrichtung
  seines ersten zweiten Faktors bestätigen könnte. Stattdessen zählt eine frische Plex-Freigabe, einmal („Mit dieser
  Anmeldung bestätigen“): Die PIN wurde in dieser Sitzung gestartet, die Freigabe kam höchstens zehn Minuten später, und
  die Bestätigung erfolgt innerhalb von fünf Minuten nach dem Moment, in dem Tesserarr die Freigabe gesehen hat (nach
  seiner eigenen Uhr; Plex sendet kein `auth_time`). Das gilt nur für den ersten Passkey oder die erste
  Authenticator-App, nur für ein Konto ohne Passwort und ohne Faktor, nur über eine Identität, die eingeladen oder von
  Hand verknüpft wurde (nie über eine automatisch zugeordnete), und nie beim Verknüpfen. Der Kontoinhaber bekommt eine
  Mail, wenn das Konto eine bestätigte Adresse hat, und das Protokoll hält `mfa.bootstrap.plex` fest. „Frisch“ heißt
  „in diesem Browser wurde gerade eine Freigabe abgeschlossen“, nicht „bei Plex neu angemeldet“: Die Freigabeseite
  nutzt die Sitzung, die plex.tv schon hat.
- **Eine fremde PIN.** Wer einen Code freigibt, den jemand anderes gestartet hat, meldet den fremden Browser an. Bei
  einem Konto mit eigenem zweiten Faktor, wo Tesserarr ihn verlangt (Standard, und für Administratoren immer), genügt
  das allein nicht. Es genügt für ein normales Konto unter „der Plex-Anmeldung vertrauen“, für ein normales Konto, das
  keinen Faktor hat und keinen braucht, und für den ersten Faktor eines Kontos ohne Passwort und ohne Faktor. Sag den
  Leuten, die sich mit Plex anmelden: Gib nur einen Code frei, den du selbst gestartet hast, und richte einen zweiten
  Faktor ein.

## Kopfzeilen-Anmeldung hinter einem Forward-Auth-Proxy

Steht schon ein Wächter vor Tesserarr (Pangolin, authentik, tinyauth, Authelia, oauth2-proxy, traefik-forward-auth),
können Menschen mit **dessen** Anmeldung hereinkommen, statt sich ein zweites Mal anzumelden. Du schaltest sie unter
**Einstellungen → Anmeldung → Kopfzeilen-Anmeldung** ein. Sie ist aus, bis du es tust, und sie lässt sich nur einschalten,
wenn das gemeinsame Geheimnis unten gesetzt ist.

**So läuft es.** Der Wächter meldet den Besucher an und leitet die Anfrage mit Identitäts-Kopfzeilen an `/auth/header`
weiter. Tesserarr liest diese Kopfzeilen nur, wenn **beides** stimmt:

1. Die Gegenstelle, die die Verbindung geöffnet hat, steht in `TESSERARR_HEADER_AUTH_PROXIES`. Tesserarr prüft die
   Adresse der Verbindung selbst (`REMOTE_ADDR`), nie `X-Forwarded-For` oder eine andere Kopfzeile, die ein Client
   schreiben kann;
2. die Anfrage trägt das gemeinsame Geheimnis in der Kopfzeile aus `TESSERARR_HEADER_AUTH_SECRET_HEADER` (Vorgabe
   `X-Tesserarr-Header-Auth`).

Besteht eine Anfrage eine der beiden Prüfungen nicht, bekommt sie die allgemeine „hat nicht geklappt“-Antwort, und die
Identitäts-Kopfzeilen werden nie angesehen. Das Log vermerkt nur ein Kennwort (`header_untrusted_peer`,
`header_missing_secret`, `header_bad_secret`, …), nie Adresse, Namen oder Geheimnis.

| Variable | Bedeutung |
| --- | --- |
| `TESSERARR_HEADER_AUTH_SECRET` | Das gemeinsame Geheimnis, **mindestens 32 Bytes** (`openssl rand -hex 32` ergibt 64). Mit einem kürzeren startet Tesserarr nicht und nennt Variable und Mindestlänge in der Meldung. Nicht gesetzt: Der Weg lässt sich nicht einschalten. |
| `TESSERARR_HEADER_AUTH_SECRET_HEADER` | Die Kopfzeile, die das Geheimnis trägt (Vorgabe `X-Tesserarr-Header-Auth`). |
| `TESSERARR_HEADER_AUTH_PROXIES` | Adressen oder Netze des Wächters, durch Komma getrennt (`192.0.2.5`, `192.0.2.0/24`). Leer vertraut niemandem. |
| `TESSERARR_HEADER_AUTH_PRESET` | Die Kopfzeilen-Namen deines Wächters (Tabelle unten). Vorgabe `pangolin`. |
| `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`, `_NAME`, `_EMAIL` | Überschreibt einen einzelnen Kopfzeilen-Namen, wenn dein Aufbau vom Preset abweicht (die Subjekt-Kopfzeile: höchstens 57 Zeichen). |

**Je Wächter.** Der Wächter muss das Geheimnis **selbst hinzufügen** und **jede Identitäts-Kopfzeile verwerfen, die ein
Client geschickt hat**, bevor er seine eigene setzt. Sonst könnte jeder, der die Adresse des Wächters erreicht,
behaupten, jemand anderes zu sein.

| Preset | Kopfzeile für die Person | Unveränderlich? | Wohin das Geheimnis gehört |
| --- | --- | --- | --- |
| `pangolin` | `Remote-User-Id` (Name `Remote-Name`, Adresse `Remote-Email`) | ja | die eigenen Anfrage-Kopfzeilen der Ressource |
| `authentik` | `X-authentik-uid` | ja | die zusätzlichen Kopfzeilen des Proxy-Anbieters |
| `tinyauth` | `Remote-Sub` | ja | die `headers` des Reverse-Proxys an der weitergeleiteten Anfrage |
| `authelia` | `Remote-User` | **nein** | die `headers` des Reverse-Proxys an der weitergeleiteten Anfrage |
| `oauth2-proxy` | `X-Auth-Request-Preferred-Username` | **nein** | die `headers` des Reverse-Proxys an der weitergeleiteten Anfrage |
| `traefik-forward-auth` | `X-Forwarded-User` | **nein** | die `headers` des Reverse-Proxys an der weitergeleiteten Anfrage |

**Ein Wächter ohne unveränderliche Kennung muss ausdrücklich benannt werden.** Mit `authelia`, `oauth2-proxy` oder
`traefik-forward-auth` und gesetztem Geheimnis startet Tesserarr erst, wenn `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`
gesetzt ist. `docker compose logs` nennt die Variable und die Kopfzeile des Presets. Nenne eine Kopfzeile, die sich nie
ändert, wenn dein Wächter eine senden kann; wer die Kopfzeile des Presets einträgt (bei Authelia
`TESSERARR_HEADER_AUTH_HEADER_SUBJECT=Remote-User`), nimmt in Kauf, was die Warnung darunter beschreibt. Eine
Installation, die ein solches Preset genutzt hat, muss diese Zeile beim Upgrade ergänzen. Die Kopfzeile bleibt gleich,
die Konten bleiben also verbunden.

:::danger[Ein neu vergebener Name]
Wird ein Mensch an einem Benutzernamen erkannt, meldet sich jeder, der diesen Namen später beim Wächter bekommt, im
alten Konto an, mit dessen Freigaben. Sperre oder entferne das alte Konto unter
[Benutzer](/tesserarr/de/admin/users/), bevor du den Namen beim Wächter neu vergibst.
:::

:::caution[Eine Kopfzeile, die sich ändern kann]
Pangolin, authentik und tinyauth senden eine Kennung, die eine Umbenennung beim Wächter übersteht. Authelia,
oauth2-proxy und traefik-forward-auth senden nur einen Benutzernamen oder eine Adresse, und beide können sich ändern.
Tesserarr kennt einen Menschen an diesem Wert: Ändert er sich, ist die Person ein Fremder, braucht eine neue Einladung,
und das alte Konto bleibt ungenutzt zurück. Die Einstellungsseite zeigt diese Warnung, wenn das Preset keine
unveränderliche Kennung hat. Kann dein Wächter eine unveränderliche Kennung senden (ein OIDC-`sub`), setze
`TESSERARR_HEADER_AUTH_HEADER_SUBJECT` darauf.

Dasselbe gilt, wenn **du** den Wächter wechselst. Ein Wert bedeutet nur unter der Kopfzeile etwas, aus der er kam;
deshalb speichert Tesserarr jede Identität unter ihrer Kopfzeile (`header:<Name der Subjekt-Kopfzeile>`). Wechselst du
das Preset oder die Subjekt-Kopfzeile, ist niemand, der sich vorher angemeldet hat, mehr bekannt, und alle brauchen eine
neue Einladung; das ist Absicht. Sonst würde ein Wert der neuen Quelle, der zufällig einem alten Subjekt gleicht, etwa
die Zahl `7`, einen anderen Menschen in das alte Konto anmelden. Wechselst du zurück, sind die alten Identitäten wieder da.
:::

:::caution[Unterstriche in Kopfzeilen-Namen]
PHP macht aus `Remote_User`, `Remote.User` und `Remote-User` dieselbe Variable. Ein Client, der den Proxy erreicht,
könnte also eine Kopfzeile mit Unterstrich oder Punkt einschmuggeln, die der Proxy nicht zu verwerfen weiß. Stelle den
Proxy so ein, dass er **solche Kopfzeilen verwirft**: nginx verwirft Unterstriche von Haus aus
(`underscores_in_headers off`) und mit `ignore_invalid_headers on` weitere ungültige Namen; prüfe, was dein Proxy tut,
und halte das Geheimnis aus seinem Zugriffslog heraus. Das FrankenPHP des Tesserarr-Images reicht eine Kopfzeile mit
Unterstrich oder Punkt nicht weiter (die Ende-zu-Ende-Prüfung testet das bei jedem Lauf gegen das gebaute Image), aber
das Image ist die einzige unterstützte Laufzeit, und der Proxy ist die erste Verteidigungslinie: Er muss auch **jede
Identitäts-Kopfzeile entfernen, die ein Client gesendet hat**, bevor er die echten setzt.

Eine doppelt gesendete Kopfzeile erreicht PHP als ein Wert, verbunden mit `, `. Tesserarr lehnt deshalb ein Subjekt
(und eine Adresse) mit Komma ab und startet nicht mit einem gemeinsamen Geheimnis, das eines enthält.

Die eigene Begrenzung für den Eintritt (30 Anfragen pro Minute und Adresse) hängt an der Client-Adresse, die Tesserarr
sieht: Setze neben `TESSERARR_HEADER_AUTH_PROXIES` auch `TESSERARR_TRUSTED_PROXIES` auf die Adresse des Wächters,
sonst teilen sich alle Personen hinter dem Wächter einen Zähler.
:::

**Wer hereinkommt.** Nur ein Konto, das es gibt, oder eine Einladung. Die Kopfzeilen-Anmeldung legt nie von selbst ein
Konto an und verknüpft nie über die Adresse mit einem Konto; die Adresse, die der Wächter sendet, bleibt zur Anzeige an
der Identität und wird nie in das Konto geschrieben. Anzeigename und Adresse der Identität folgen dem Wächter bei jeder
Anmeldung. Ein Anzeigename, der mit Komma ankommt, wird so übernommen, wie er gesendet wurde: Er wird angezeigt und nie benutzt, um ein Konto zu finden. **Eine Rollen-Kopfzeile wird nie gelesen.** Rollen bleiben bei Tesserarr.

**Eine Einladung einlösen.** Auf der Einladungsseite übergibt der Knopf „Mit deiner Portal-Anmeldung weiter“ das Token
im Rumpf einer Anfrage an Tesserarr (nie in einer Adresse) und schickt den Browser an `/auth/header`; das Token wird zehn
Minuten in der Sitzung gehalten und einmal verwendet.

**Schon angemeldet.** Jede Seite kann einen Browser nach `/auth/header` schicken, deshalb wechselt das Öffnen allein nie
das angemeldete Konto. Nennt der Wächter ein anderes Konto oder wartet eine Einladung, aus der eines würde, fragt
Tesserarr zuerst („Konto wechseln?“). „Konto wechseln“ beendet die Sitzung des ersten Kontos und meldet das andere an;
„Bei diesem Konto bleiben“ ändert nichts. Die Antwort gilt für das genannte Konto: Nennt der Wächter inzwischen ein
anderes, kommt die Frage erneut. Für das schon angemeldete Konto leitet `/auth/header` nur weiter: Das ist keine neue
Anmeldung, für eine frische (etwa für den ersten zweiten Faktor unten) meld dich vorher ab. Ohne angemeldetes Konto
wird nichts gefragt.

**Zweiter Faktor.** Wie bei Plex gibt es zwei Einstellungen: den eigenen zweiten Faktor von Tesserarr verlangen
(Vorgabe) oder dem Wächter vertrauen. „Vertrauen, wenn belegt“ wird nicht angeboten, eine Kopfzeile belegt nichts. Ein
Konto mit Verwaltungsrechten braucht immer einen eigenen zweiten Faktor, was du auch wählst. Mit der Vorgabe wird auch ein
normales Konto gefragt, das einen Faktor hat.

**Erster Faktor für ein Konto, das nur über den Wächter hereinkam.** Ein Konto ohne Passwort und ohne zweiten Faktor,
das nur über den Wächter hereinkommt, richtet seinen ersten Passkey oder seine erste Authenticator-App mit einer frischen
Kopfzeilen-Anmeldung als Beleg ein, nach denselben Regeln wie bei Plex: nur binnen fünf Minuten nach einer
Kopfzeilen-Anmeldung dieser Sitzung, einmal („Mit dieser Anmeldung bestätigen“), für das Konto und die Sitzung, die sich
angemeldet haben, nie über eine Identität, die auf ihren eigenen Faktor wartet, und nie beim Verknüpfen. Von selbst
geschieht nichts: Der Beleg wird erst verbraucht, wenn die Person auf der Seite „Zweiten Faktor einrichten“ den Knopf
des Bestätigungsdialogs drückt. Der Inhaber bekommt eine E-Mail, wenn das Konto eine bestätigte Adresse hat (ohne sie erfährt niemand davon, nur das
Protokoll hält es fest), und das
Protokoll hält `mfa.bootstrap.header` fest. Das gilt auch für Konten mit Verwaltungsrechten, denn sie haben sonst keinen
Weg zu einem ersten Faktor; für alles andere brauchen sie weiter einen eigenen Faktor, und das Vertrauen in den Wächter
ersetzt ihn nie.

:::caution[Angenommenes Risiko]
Eine Kopfzeilen-Anmeldung verlangt von der Person nichts: Jeder Browser mit offener Sitzung beim Wächter kann den
Eintritt auslösen und danach den Knopf drücken. Wer das tut, kann den **ersten** zweiten Faktor dieses Kontos einrichten
und, wenn „zweiter Faktor für alle“ eingeschaltet ist, den eigentlichen Inhaber aussperren, bis ein Betreiber eine
Wiederherstellungs-Einladung ausstellt. Die E-Mail und der Protokolleintrag sind die einzige Warnung. Der Betreiber hat
das angenommen (Entscheidung vom 9. Dezember 2026); wo das nicht tragbar ist, halte die eigene Sitzung des Wächters
kurz und lass Konten nicht allein auf den Wächter bauen.
:::

## Die Seite „Anmeldung“ in den Einstellungen

Die Seite führt von oben nach unten auf: **Zweiter Faktor** (der Schalter für alle; Betreiber brauchen immer einen),
**Anmeldewege** (Passkey und Passwort, als immer an gezeigt und ohne Schalter, siehe oben; Plex und die
Kopfzeilen-Anmeldung mit ihren Schaltern), **OIDC-Anbieter** und **Konten und Einladungen**.

- **Nutzer dürfen eine E-Mail-Adresse hinterlegen** ist die Einstellung `email.allowed`, aus bis zur ersten Änderung. Aus:
  Tesserarr nimmt keine neuen Konto-Adressen an und fragt nie danach; die Adresse, die ein Anbieter meldet, bleibt bei seinem Anmeldeweg gespeichert. Es löscht nichts: Bereits bestätigte Adressen
  bleiben gespeichert und gelten weiter (zum Beispiel, wenn OIDC eine Anmeldung über die bestätigte Adresse zuordnet),
  und schon verschickte Bestätigungslinks (60 Minuten) und Reservierungen (24 Stunden) funktionieren noch. An: Eine Adresse zählt, sobald ihr Link geöffnet wurde. Der Schalter
  allein lässt Adressen noch nicht funktionieren: Solange keine Mail hinausgehen kann (kein Versand eingerichtet oder das
  Mail-Konto braucht eine neue Anmeldung), sagt die Seite das unter dem Schalter.
  Ihn zu ändern, ein oder aus, braucht dasselbe wie die Mail-Einstellungen: zusätzlich zum Recht für diese Seite das
  Recht `settings.manage` und einen frischen zweiten Faktor für die Mail-Einstellungen. Ohne das Recht ist der Schalter gesperrt.
- **Einladungen gelten N Tage** zeigt nur die Einstellung `invitations.default_days`; du änderst sie in den allgemeinen
  Einstellungen (1 bis 90 Tage, Vorgabe 7), damit dieser eine Wert einen einzigen Ort hat.
- Ein Knopf **Speichern** speichert den zweiten Faktor und den Adress-Schalter zusammen; die Wege und Anbieter behalten
  ihre eigenen Knöpfe. Jede Änderung steht im Audit-Log (`setting.update`, mit dem Schlüssel und bei einem Schalter dem Wert).

## Sicherheitsänderungen bestätigen

Sicherheitsänderungen brauchen einen frischen zweiten Faktor des angemeldeten Kontos für genau diese Änderung, gültig
fünf Minuten und einmal: Passkey hinzufügen, umbenennen oder entfernen, Passwort setzen oder ändern, TOTP einrichten,
ersetzen oder entfernen, neue Wiederherstellungscodes, die bestätigte Konto-Adresse ändern, der eigene PGP-Schlüssel,
ein API-Token ausstellen und jede Änderung der Mail-Einstellungen (das Absendekonto, seine Zugangsdaten und die Regel für
Empfänger ohne Schlüssel sowie, ob Nutzer eine E-Mail-Adresse hinterlegen dürfen), einen OIDC-Anbieter anlegen und seine Sicherheitseinstellungen ändern. Die Seite der Mail-Einstellungen selbst, die Serversuche, die Testmail und die Schritte, die
eine schon begonnene Anmeldung abschließen, brauchen keine.

Ein Passkey oder ein TOTP-Code bestätigt; das Passwort nur bei einem Konto ohne beides, und nur, um das erste davon
einzurichten oder, solange es auch keine bestätigte Adresse hat, den ersten PGP-Schlüssel zu hinterlegen. Ein
sitzungsweites „Passwort bestätigen“ gibt es nicht mehr.

## Ersteinrichtung

Siehe [Ersteinrichtung](/tesserarr/de/install/first-run/): Solange es keinen Betreiber gibt, macht der Einrichtungscode
den ersten.

## Prüfe es

Bevor du einen OpenID-Connect-Anbieter anlegst, prüf, ob die Instanz sein Discovery-Dokument erreicht:

```bash
docker compose exec web curl -s -o /dev/null -w "%{http_code}\n" https://auth.example.org/.well-known/openid-configuration
```

```text
200
```

`000` heißt, der Container erreicht den Anbieter nicht (Name, Route oder Zertifikat).
