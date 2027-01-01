---
title: Konfiguration
description: Jede Umgebungsvariable von Tesserarr, ihr Standardwert und was sie bewirkt.
---

Tesserarr liest seine Konfiguration aus der Umgebung. Einstellungen, die in die Weboberfläche gehören (Anmeldewege, die
MFA-Regel, Mail und die [allgemeinen Einstellungen](/tesserarr/de/admin/settings/) wie Name, Sprache und Zeitzone),
setzt du dort, nicht hier. Jede Version ergänzt die Variablen ihrer Funktionen auf dieser Seite.

## Pflichtangaben

| Variable | Bedeutung |
| --- | --- |
| `APP_KEY` | Schlüssel für Sitzungen und verschlüsselte Werte. Erzeuge ihn einmal mit `artisan key:generate --show` und bewahre ihn auf: ohne ihn lassen sich verschlüsselte Werte nicht mehr lesen. Auch die Wiederherstellungscodes des zweiten Faktors hängen an ihm: Für einen Wechsel trägst du den alten Schlüssel in `APP_PREVIOUS_KEYS` ein (kommagetrennt), sonst funktioniert kein Wiederherstellungscode mehr. Der alte Schlüssel darf erst aus `APP_PREVIOUS_KEYS`, wenn nichts mehr an ihm hängt: siehe [wann ein alter Schlüssel gehen darf](/tesserarr/de/admin/mfa-and-recovery/#wann-ein-alter-schlüssel-aus-app_previous_keys-darf). Geheim. |
| `APP_URL` | Die Adresse, unter der die Weboberfläche geöffnet wird, zum Beispiel `https://media.example.org`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Die PostgreSQL-18-Datenbank der Zentrale. `DB_PASSWORD` ist geheim. `migrate` und `restore` verbinden sich damit auch mit der Wartungsdatenbank `postgres`. |
| `TESSERARR_PII_KEY` | Schlüssel für Personendaten (die E-Mail-Adressen und PGP-Schlüssel): 32 Bytes, roh oder als `base64:` gefolgt von 32 Bytes in Base64, zum Beispiel von `echo "base64:$(openssl rand -base64 32)"`. Muss sich von `APP_KEY` unterscheiden; ohne ihn startet die Zentrale nicht. Geheim. Siehe [Personendaten](/tesserarr/de/admin/privacy/). |
| `TESSERARR_BLIND_INDEX_KEY` | Schlüssel des Blindindex, über den eine Adresse gefunden wird: mindestens 32 Bytes, erzeugt wie `TESSERARR_PII_KEY`, aber ein anderer Wert. Ein Wechsel braucht `tesserarr:pii:rotate`. Geheim. |

## Schlüssel für Personendaten wechseln

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `TESSERARR_PII_PREVIOUS_KEYS` | leer | Alte Werte von `TESSERARR_PII_KEY`, durch Komma getrennt; damit wird weiter gelesen, bis `tesserarr:pii:rotate` alles neu geschrieben hat. Geheim. |
| `TESSERARR_BLIND_INDEX_PREVIOUS_KEY` | leer | Der alte `TESSERARR_BLIND_INDEX_KEY`; solange er gesetzt ist, berechnet `tesserarr:pii:rotate` den Blindindex neu. Geheim. |

## Live-Aktualisierung (Reverb)

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `BROADCAST_CONNECTION` | `reverb` im Stack, sonst `null` | `reverb` schaltet die Live-Aktualisierung ein; `null` lässt sie aus, und die Seiten fragen alle 30 Sekunden. |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | leer | Die App des WebSocket-Servers. Schlüssel und Geheimnis einmal erzeugen, zum Beispiel je `openssl rand -hex 16`. Der Schlüssel ist öffentlich: Die Seite bekommt ihn, um den Socket zu öffnen. Das Geheimnis signiert die Aufrufe der Anwendung an Reverb und erreicht nie einen Browser. Der Schlüssel ist Teil einer Adresse: Weitergeleitet werden nur Buchstaben, Ziffern, `.`, `_`, `~`, `+`, `=` und `-` (kein `.` am Anfang), also kein `openssl rand -base64`; der Selbsttest meldet jedes andere. Geheim: `REVERB_APP_SECRET`. |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `localhost`, `8081`, `http` in `.env.example` | Wo die Anwendung und der Worker Reverb erreichen, normalerweise der Container `reverb`: `reverb`, `8081`, `http`. |
| `REVERB_SERVER_PORT` | `8081` | Der Port, auf dem der Container `reverb` lauscht. |
| `REVERB_UPSTREAM` | `reverb:8081` | Am Container `web` gesetzt: wohin der Webserver `/app` weiterleitet. |
| `REVERB_ALLOWED_ORIGINS` | der Ursprung von `APP_URL` | Wessen Seiten einen Socket öffnen dürfen, durch Kommas getrennt. Ein Eintrag mit `://` ist ein Ursprung und muss in Schema, Host und Port passen (`https://media.example.org`); ein bloßer Hostname oder ein Muster (`*.example.org`) lässt jedes Schema und jeden Port zu; `*` lässt jede Seite zu. Ein Socket ohne `Origin` wird abgewiesen. |
| `REVERB_APP_MAX_CONNECTIONS` | `500` | Gleichzeitig offene Sockets, die der Server annimmt, über alle Seiten und Reiter; eine Seite darüber hinaus fragt nach. |
| `REVERB_APP_RATE_LIMITING_ENABLED`, `REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS` | `true`, `120` | Wie viele Nachrichten ein Socket in 60 Sekunden senden darf; eine Seite schickt ihre Abonnements und ab und zu ein Lebenszeichen. |
| `REVERB_APP_PING_INTERVAL` | `5` | Sekunden Stille, nach denen ein Socket in der nächsten Runde (alle 60 s) angepingt wird; wer bis zur Runde danach nicht geantwortet hat, wird getrennt. Ein toter Socket ist so nach etwa zwei Minuten weg. |

Die Verbindungsgrenze zählt alle Sockets, nicht je Konto oder Adresse. Wer sich einmal angemeldet hat, kennt den
App-Schlüssel und kann alle Plätze mit Sockets belegen, die auf die Pings antworten. Die anderen Seiten fragen dann
nach: Änderungen kommen später an, nichts geht verloren. Ein Neustart des Containers `reverb` trennt alle Sockets. Nach
dem Entfernen eines Kontos, dem du misstraust, setze außerdem neue Werte für `REVERB_APP_KEY` und `REVERB_APP_SECRET`
und starte die Container neu.

Der Container `reverb` liest die Datenbank: Bevor er ein Abonnement annimmt, prüft er, ob das Konto den Kanal noch
haben darf. Gib ihm dieselben Datenbank-Einstellungen wie dem Container `web`.

Von den Geheimnissen braucht `reverb` sonst nichts: `deploy/compose.yaml` gibt ihm nur `DB_PASSWORD`, `APP_URL` und die
`REVERB_*`-Werte, weder `APP_KEY` noch die Schlüssel der Personendaten. Hast du in der `.env` eine Variable für Reverb
ergänzt, die die Compose-Datei nicht nennt, trage sie in einer `compose.override.yaml` unter `reverb` ein.

## Passwörter

| Variable | Vorgabe | Bedeutung |
| --- | --- | --- |
| `TESSERARR_PASSWORD_BREACH_CHECK` | `true` | Ein neues Passwort wird gegen bekannte Datenlecks geprüft. Die Instanz schickt die ersten fünf Zeichen des SHA-1-Hashs des Passworts an `api.pwnedpasswords.com` und vergleicht die Antwort selbst; Passwort und ganzer Hash verlassen sie nie. Antwortet der Dienst nicht innerhalb von fünf Sekunden, wird das Passwort angenommen. `false` sendet nichts; die übrigen Passwortregeln bleiben. |

## Mail

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `MAIL_MAILER` | `tesserarr` | Der Mailer. `tesserarr` versendet über das Konto aus den Mail-Einstellungen ([Mail](/tesserarr/de/admin/mail/)). Im Notfall nimmt `smtp` die Laravel-Variablen `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` und `MAIL_FROM_ADDRESS`, `jmap` die vier `TESSERARR_JMAP_*`-Variablen unten. Den `log`-Mailer, der Nachrichten samt Adressen ins Protokoll schreibt, gibt es nur mit `APP_ENV=local`. Ohne Mailer, der versenden kann, lässt sich keine Konto-Adresse eintragen. Andere Werte gibt es nicht: Mit `failover`, `sendmail` oder irgendetwas sonst starten Web-Container, `tesserarr:migrate`, Scheduler und Worker nicht (Exit-Code 78 beim Start und bei der Migration), und `MAIL_URL` muss, falls gesetzt, mit `smtp://` beginnen. Ein leerer Wert bedeutet `tesserarr`. |
| `TESSERARR_JMAP_SESSION_URL` | leer | Nur mit `MAIL_MAILER=jmap`: die JMAP-Session-Ressource, https, zum Beispiel `https://mail.example.org/.well-known/jmap`. |
| `TESSERARR_JMAP_TOKEN` | leer | Nur mit `MAIL_MAILER=jmap`: ein Bearer-Token des Absenderkontos. Geheim. |
| `TESSERARR_JMAP_USERNAME`, `TESSERARR_JMAP_PASSWORD` | leer | Nur mit `MAIL_MAILER=jmap` und ohne Token: Benutzername und App-Passwort (HTTP Basic). Das Passwort ist geheim. |

## Rollen und Netz

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `TESSERARR_ROLE` | `central` | `central` oder `satellite`. Jeder andere Wert beendet den Start. |
| `TESSERARR_CENTRAL_URL`, `TESSERARR_SATELLITE_TOKEN_FILE`, `TESSERARR_SATELLITE_TOKEN`, `TESSERARR_CENTRAL_CA_FILE`, `TESSERARR_SATELLITE_ROOTS`, `TESSERARR_SATELLITE_SYNCTHING_URL`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY` | leer | Nur mit `TESSERARR_ROLE=satellite`: wohin der Satellit ruft, wie er sich anmeldet, die CA der Zentrale und die Ordner, die er lesen darf. Beschrieben unter [Satellit](/tesserarr/de/install/satellite/#einstellungen-des-satelliten). |
| `TESSERARR_TRUSTED_PROXIES` | leer | Reverse Proxies, deren Kopfzeile `X-Forwarded-For` vertraut wird, kommagetrennte Adressen oder Bereiche, zum Beispiel `192.0.2.10`. Leer vertraut keinem. |
| `TESSERARR_HSTS_MAX_AGE` | leer (aus) | Sekunden, die ein Browser sich merkt, diesen Hostnamen nur über https anzusprechen, auf jedem Port und bei jedem Dienst darunter (`Strict-Transport-Security`). Leer sendet nichts; nur eine ganze Zahl in Sekunden gilt (`300`, nicht `300s` oder `-5`): alles andere sendet auch nichts, und der Selbsttest und das Protokoll sagen es. Eine Zahl wird nur gesendet, wenn die Anfrage als https erkannt ist; `0` sendet `max-age=0` und widerruft damit, was ein Browser sich gemerkt hat. Fang kurz an, siehe [Sicherheits-Header](/tesserarr/de/install/security-headers/#hsts-aus-bis-du-es-einschaltest). |
| `SESSION_DRIVER` | `database` | Sitzungen liegen in der Datenbank. Einen anderen Wert gibt es nicht: Mit allem anderen starten der Web-Container, `tesserarr:migrate`, der Scheduler und der Worker nicht (Exit-Code 78 beim Start und bei der Migration); `array` gibt es nur mit `APP_ENV=local`. Am besten nicht setzen. |
| `SESSION_ENCRYPT` | `true` | Sitzungen werden mit `APP_KEY` verschlüsselt gespeichert. Wer es bei einer bestehenden Installation einschaltet, meldet einmal alle ab (die alten Sitzungen lassen sich nicht lesen). |
| `SESSION_SECURE_COOKIE` | aus `APP_URL` | Ob Cookies nur über https gesendet werden. Nicht gesetzt oder leer: ja, wenn `APP_URL` https ist, auch hinter einem Proxy, dem nicht vertraut wird. Nur setzen, um das zu übersteuern. Siehe [das Sitzungs-Cookie](#das-sitzungs-cookie). |
| `TESSERARR_PASSKEY_RP_ID` | der Host von `APP_URL` | Der Host, an den Passkeys gebunden sind (die WebAuthn-Relying-Party). Passkeys funktionieren nur auf diesem Host und seinen Subdomains; unter einer anderen Adresse (einer IP, einer zweiten Domain) sagt die Seite, wo sie funktionieren. Ein späterer Wechsel macht die bisherigen Passkeys unbrauchbar. |
| `TESSERARR_PASSKEY_ORIGINS` | leer | Weitere Ursprünge, von denen eine Passkey-Zeremonie kommen darf, neben `APP_URL`, durch Kommas getrennt, zum Beispiel `https://tesserarr.example.org:8443`. Jeder muss zu `TESSERARR_PASSKEY_RP_ID` gehören. |
| `PASSKEYS_USER_HANDLE_SECRET` | `APP_KEY` | Schlüssel des User-Handles, das ein Passkey speichert (ein HMAC über die Kennung des Kontos). Bestehende Passkeys funktionieren nach einem Wechsel weiter: Sie werden gegen das mitgespeicherte Handle geprüft, nur danach angelegte Passkeys nutzen den neuen Schlüssel. Geheim. |
| `TESSERARR_SIGN_IN_TIMEBOX_MS` | `750` | Mindestdauer einer fehlgeschlagenen Passwort-Anmeldung in Millisekunden, damit die Antwortzeit einen unbekannten Namen nicht von einem falschen Passwort unterscheidet. Halte sie über der Dauer eines Passwort-Hashes bei deinen `BCRYPT_ROUNDS` (der nächtliche Zeittest prüft das 1,25-Fache). |
| `TESSERARR_OIDC_PRIVATE_HOSTS` | leer | Hostnamen von OpenID-Connect-Anbietern im eigenen Netz, durch Komma getrennt, zum Beispiel `auth.home.example`. Tesserarr holt Discovery, Schlüssel und Tokens selbst und verbindet sich sonst nur über https zu öffentlichen Adressen; ein eingetragener Host darf auf eine private zeigen. Nur Hostnamen, nie Adressen oder Bereiche ([Anmeldewege](/tesserarr/de/admin/login-methods/#openid-connect)). |
| `TESSERARR_HEADER_AUTH_PRESET` | `pangolin` | Welcher Wächter die Identitäts-Kopfzeilen sendet: `authelia`, `authentik`, `oauth2-proxy`, `pangolin`, `tinyauth` oder `traefik-forward-auth` ([Kopfzeilen-Anmeldung](/tesserarr/de/admin/login-methods/#kopfzeilen-anmeldung-hinter-einem-forward-auth-proxy)). |
| `TESSERARR_HEADER_AUTH_PROXIES` | leer | Adressen oder Netze des Wächters, durch Komma getrennt. Nur eine Verbindung von dort darf die Kopfzeilen-Anmeldung nutzen; leer vertraut niemandem. |
| `TESSERARR_HEADER_AUTH_SECRET` | leer | Das Geheimnis, das der Wächter jeder weitergeleiteten Anfrage hinzufügt, 32 Bytes oder mehr. Mit einem kürzeren startet Tesserarr nicht; ohne lässt sich die Kopfzeilen-Anmeldung nicht einschalten. |
| `TESSERARR_HEADER_AUTH_SECRET_HEADER` | `X-Tesserarr-Header-Auth` | Die Kopfzeile, die das Geheimnis trägt. |
| `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`, `_NAME`, `_EMAIL` | die des Presets | Überschreibt einen Kopfzeilen-Namen des Presets. |
| `TESSERARR_SHARE_ROOTS` | leer | Ordner, in denen eine Medienfreigabe liegen darf, vollständige Pfade durch Komma getrennt. Leer erlaubt jeden Ordner, der nicht ohnehin für Freigaben gesperrt ist (Systemordner und die Ordner von Tesserarr selbst). Mit einer Liste wird eine Freigabe außerhalb abgelehnt, im Formular von Hand und im Import aus Plex. Eine Liste ohne einen gültigen Pfad erlaubt nichts. |
| `TESSERARR_TRUSTED_HOSTS` | leer | Hostnamen, auf die die Instanz neben dem Host von `APP_URL` antwortet, durch Komma getrennt. Anfragen mit einem anderen `Host`-Kopf werden abgelehnt; `localhost` und `127.0.0.1` bleiben für den Gesundheitscheck im Container erlaubt. Ein Gesundheitscheck, der den Container über seinen Namen aufruft, etwa der Ziel-Check von Pangolin (`healthcheck.hostname`), schickt diesen Namen als `Host`: Er gehört hierher (für einen Container `tesserarr`: `TESSERARR_TRUSTED_HOSTS=tesserarr`), sonst bekommt der Check 400. Links in Mails entstehen immer aus `APP_URL`. |

### Das Sitzungs-Cookie

Beginnt `APP_URL` mit `https://`, ist das Sitzungs-Cookie `Secure` und sein Name beginnt mit `__Host-` (nur genau dieser
Host kann es setzen, und nur über https). Das Cookie von „Angemeldet bleiben“ bekommt dasselbe Präfix. Ist
`SESSION_DOMAIN` gesetzt oder `SESSION_PATH` ein anderer, entfällt das Präfix. Mit einer `APP_URL` mit `http://` ändert sich nichts, die Installation läuft wie bisher.

- **Nach der Aktualisierung, die das eingeführt hat, melden sich auf einer https-Installation alle einmal neu an**, auch
  wer „Angemeldet bleiben“ gewählt hatte: Beide Cookies haben neue Namen. Ein Cookie mit dem bisherigen Namen wird nicht
  mehr angenommen und gelöscht.
- Eine solche Installation muss über https geöffnet werden. Über http sendet ein Browser ein `Secure`-Cookie nicht, das
  Anmelden scheitert dort. Kommt eine Anfrage für den Host von `APP_URL` als http an, warnt der
  [Selbsttest](/tesserarr/de/admin/status/#selbsttest): meist ein Proxy, der nicht in `TESSERARR_TRUSTED_PROXIES` steht,
  siehe [Reverse Proxy](/tesserarr/de/install/reverse-proxy/).

Die API erlaubt keine Aufrufe aus Seiten eines anderen Ursprungs (keine CORS-Header).

## Sicherungen und Protokolle

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `TESSERARR_BACKUP_DIR` | `/var/lib/tesserarr/backups` | Wohin `tesserarr:migrate` vor dem Migrieren die Sicherung mit `pg_dump` schreibt. Häng hier ein Volume ein. |
| `TESSERARR_BACKUP_KEEP` | `5` | Wie viele Sicherungen bleiben, 1 bis 50. Die Einstellung *Sicherungen behalten* der Oberfläche; die Variable überschreibt sie, nur für den Notfall. |
| `TESSERARR_PG_DUMP` | `pg_dump` | Das Programm `pg_dump` für die Sicherung. |
| `TESSERARR_ACCESS_LOG` | `php://stdout` | Wohin das Zugriffsprotokoll geht (Format „combined“). |

## Notfall-Überschreibungen der allgemeinen Einstellungen

Diese Variablen überschreiben die [allgemeinen Einstellungen](/tesserarr/de/admin/settings/) der Oberfläche. Lass sie im
Normalbetrieb ungesetzt: Eine gesetzte Variable sperrt ihr Feld in der Oberfläche.

| Variable | Überschreibt |
| --- | --- |
| `TESSERARR_DISPLAY_NAME` | Anzeigename |
| `TESSERARR_DEFAULT_LOCALE` | Standardsprache, `de` oder `en` |
| `TZ` | Zeitzone, ein IANA-Name |
| `TESSERARR_PAGE_SIZE` | Listengröße, `25`, `50` oder `100` |
| `TESSERARR_THEME_DEFAULT` | Standard-Thema, `system`, `light` oder `dark` |
| `TESSERARR_INVITATION_DAYS` | Gültigkeit neuer Einladungen, 1 bis 90 |
| `TESSERARR_AUDIT_RETENTION_DAYS` | Aufbewahrung des Protokolls, 30 bis 3650; ungültig: das tägliche Aufräumen löscht nichts |

## Aktualisierungen

| Variable | Standard | Bedeutung |
| --- | --- | --- |
| `TESSERARR_RELEASE_CHECK` | `false` | Nur auf Wunsch. `true`: Die Zentrale fragt alle sechs Stunden bei den GitHub-Releases von Tesserarr nach, ob es eine neuere Version gibt, nur mit dem User-Agent `Tesserarr`; der Betreiber sieht es unter „Über“. `false` sendet nichts. Siehe [Version und Aktualisierungen](/tesserarr/de/using/updates/). |
| `TESSERARR_RELEASE_CHECK_TIMEOUT` | `5` | Sekunden, die die Prüfung auf eine Antwort wartet. |
| `TESSERARR_RELEASE_CHECK_URL` | das neueste Release von `strausmann/tesserarr` auf `api.github.com` | Wo die Prüfung fragt, für einen Spiegel, der wie die Releases-API von GitHub antwortet. |

## Variablen der Compose-Datei

`deploy/compose.yaml` liest drei weitere aus der `.env`: `TESSERARR_IMAGE_TAG` (der Image-Tag, Pflicht),
`TESSERARR_HTTP_BIND` (wo der Webserver auf dem Host lauscht, Standard `127.0.0.1:8080`) und `TESSERARR_MEDIA_DIR` (ein
Ordner mit Medien auf diesem Host, nur lesend als `/media` eingehängt; leer heißt keiner).

`TESSERARR_WEB_MEMORY` (Speichergrenze des Containers `web`, Standard `2g`; mit weniger kann eine Flut
langsamer Clients den Container neu starten):
siehe [Arbeitsspeicher](/tesserarr/de/install/reverse-proxy/#arbeitsspeicher).

## Die Adresse der Instanz ändern

Trag den neuen Wert in `APP_URL` und im Proxy oder [Tunnel](/tesserarr/de/install/tunnels/) ein, dann
`docker compose up -d --wait`. Live-Updates und Links in Mails folgen `APP_URL`, und der alte Hostname wird ab dann mit
`400` beantwortet. Ändere außerdem:

- **Passkeys** funktionieren nur unter dem alten Hostnamen, es sei denn, `TESSERARR_PASSKEY_RP_ID` ist eine Domain, die
  beide abdeckt. Die Leute melden sich anders an und legen einen neuen Passkey an.
- **OpenID-Connect-Anbieter**: Trag bei jedem Anbieter die neue Weiterleitungsadresse ein.
- **Satelliten**: Setz die neue `TESSERARR_CENTRAL_URL` und führe auf jedem `docker compose up -d` aus. Ein `restart`
  behält den alten Wert.
- `TESSERARR_TRUSTED_HOSTS`, `REVERB_ALLOWED_ORIGINS` und `TESSERARR_PASSKEY_ORIGINS`, falls du sie gesetzt hast.

`docker compose exec web php artisan tesserarr:selftest` nennt dann unter *Passkey-Host* den Host, an den die Passkeys gebunden sind.

## Ein Passwort oder ein Reverb-Geheimnis ändern

**Datenbank-Passwort.** PostgreSQL behält das Passwort seines ersten Starts, ändere es also auch in der Datenbank. Tipp
das neue Passwort zweimal ein, wenn `psql` danach fragt, damit es nicht in der Shell-Historie landet:

```bash
docker compose exec postgres psql -U tesserarr -c '\password tesserarr'
```

Trag denselben Wert als `DB_PASSWORD` in die `.env` ein und führe `docker compose up -d --wait` aus.

**Reverb.** Setz in der `.env` neue Werte für `REVERB_APP_KEY` und `REVERB_APP_SECRET` und führe
`docker compose up -d --wait` aus. Offene Seiten verbinden sich nach dem Neuladen wieder.

Nach jeder dieser Änderungen meldet der Selbsttest keinen Fehler:

```bash
docker compose exec web php artisan tesserarr:selftest
```

```text
OK    database       The database answers.
OK    reverb         The WebSocket server answers.
...
Result: ok
```

Die Schlüssel `APP_KEY`, `TESSERARR_PII_KEY` und `TESSERARR_BLIND_INDEX_KEY` werden anders gewechselt: siehe die Tabellen
oben und [ohne die Schlüssel](/tesserarr/de/admin/backups-and-upgrades/#ohne-die-schlüssel).

**Andere Geheimnisse** erneuerst du dort, wo sie benutzt werden:

| Geheimnis | So erneuerst du es |
| --- | --- |
| API-Schlüssel von Sonarr, Radarr, Prowlarr oder Syncthing | Im Dienst einen neuen Schlüssel erzeugen, dann die [Verbindung](/tesserarr/de/admin/connections/) bearbeiten und ihn eintragen. |
| Plex-Token | **Erneut anmelden** auf der Seite der Verbindung. |
| Client-Secret eines OpenID-Connect-Anbieters | Beim Anbieter ein neues erzeugen und auf der Seite des Anbieters unter [Anmeldung](/tesserarr/de/admin/login-methods/#openid-connect) eintragen. |
| Geheimnis der Header-Anmeldung | Den neuen Wert im Wächter und in `TESSERARR_HEADER_AUTH_SECRET` setzen, dann `docker compose up -d --wait`. Solange beide nicht übereinstimmen, melde dich anders an. |
| Passwort oder Token des Mail-Kontos | Auf der [Seite der Mail-Einstellungen](/tesserarr/de/admin/mail/) neu eintragen. |
| Satelliten-Token | Den Satelliten widerrufen und neu registrieren ([Satellit](/tesserarr/de/install/satellite/#widerrufen)). |
| API-Token eines Kontos | Widerrufen und ein neues ausstellen ([Rollen und Token](/tesserarr/de/admin/roles-and-tokens/)). |
| Token eines Tunnels | Den neuen in `tunnel.env` eintragen, dann `docker compose up -d tunnel` ([Tunnel](/tesserarr/de/install/tunnels/)). |

## Prüfe es

Im Produktivbetrieb startet die Instanz nicht, solange ein Geheimnis leer oder noch `CHANGE_ME` ist: `APP_KEY`, die
beiden Schlüssel für personenbezogene Daten, `DB_PASSWORD` und, mit Reverb, dessen drei Werte. `docker compose up` bricht
dann bei `prepare` oder `migrate` ab, und `docker compose logs` nennt die Variable. Compose selbst bricht nur bei
fehlendem `TESSERARR_IMAGE_TAG` oder `DB_PASSWORD` ab. Mit vollständiger `.env` listet es die Dienste:

```bash
docker compose config --services
```

```text
postgres
prepare
migrate
reverb
scheduler
web
worker
```
