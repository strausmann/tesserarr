---
title: Satellit
description: Die Dateiarbeit neben deinem Medienspeicher ausführen, ohne Datenbank und ohne offenen Port.
---

Ein Satellit ist dasselbe Image mit `TESSERARR_ROLE=satellite`. Er läuft dort, wo die Medien liegen, zum Beispiel auf
einem NAS neben Syncthing, und erledigt die Dateiarbeit, die die Zentrale beschließt: Hardlinks in den Ausgangsordner
(ab 0.2.0) und lesende Prüfungen.

- Er **kennt keine Nutzer und keine Freigaben**. Er bekommt eng gefasste Aufträge, die schon entschieden sind.
- Er **wählt sich nach außen**. Er holt seine Aufträge bei der Zentrale ab; auf seinem Rechner lauscht nichts für die
  Zentrale.
- Er hat **keine Datenbank und keine Queue**, nur ein eigenes, widerrufbares Token mit dem Recht `satellite.execute`.
- Er prüft **selbst**, dass jeder aufgelöste Pfad in einem Ordner liegt, den man ihm gegeben hat
  (`TESSERARR_SATELLITE_ROOTS`), als zweite, unabhängige Schranke neben der Prüfung der Zentrale.

Ein kompromittierter Satellit kostet diesen einen Rechner, nicht die Benutzerverwaltung. Die Entscheidung hinter diesem
Entwurf steht in
[ADR-0013](https://github.com/strausmann/tesserarr/blob/main/docs/decisions/0013-satellite-pull-model.md).

## Einen Satelliten registrieren

1. Öffne **Satelliten** (du brauchst das Recht *Satelliten verwalten*) und wähle **Satellit registrieren**. Gib ihm den
   Namen des Rechners, zum Beispiel `Garage`. Tesserarr fragt nach einem frischen zweiten Faktor, wie bei jedem
   API-Token.
2. Tesserarr zeigt das **Token einmal**, dazu eine Docker-Compose-Datei für den Rechner. Speichere das Token in einer
   Datei neben der Compose-Datei (`tesserarr_satellite_token`); die Datei ist sicherer als eine Umgebungsvariable, die in
   jeder Container-Liste steht. Danach behält Tesserarr nur den Hash.
3. Starte den Container. Der Satellit erscheint als *Wartet auf erste Meldung* und wird mit seinem ersten Lebenszeichen
   *Online*.

Auf der Kommandozeile macht `php artisan tesserarr:satellite:register <name>` dasselbe und gibt das Token einmal aus;
`tesserarr:satellite:revoke <name>` widerruft es.

```yaml
services:
  tesserarr-satellite:
    image: docker.io/bstrausmann/tesserarr:<version>
    command: ["satellite"]
    restart: unless-stopped
    security_opt:
      - no-new-privileges:true
    cap_drop:
      - ALL
    read_only: true
    tmpfs:
      - /tmp
    environment:
      TESSERARR_ROLE: satellite
      TESSERARR_CENTRAL_URL: https://tesserarr.example.org
      TESSERARR_SATELLITE_TOKEN_FILE: /run/secrets/tesserarr_satellite_token
      TESSERARR_SATELLITE_ROOTS: media=/media
    secrets:
      - tesserarr_satellite_token
    volumes:
      - /srv/media:/media:ro
secrets:
  tesserarr_satellite_token:
    file: ./tesserarr_satellite_token
```

Der Satellit braucht keine Capability und schreibt nur seine Gesundheitsdatei in `/tmp`, der Container läuft deshalb
nur lesbar. Ergänze dieselben Zeilen in einer Compose-Datei aus einer früheren Version. Token-Datei und Medienordner
müssen für den Benutzer 10001 lesbar sein.

## Einstellungen des Satelliten

| Variable | Bedeutung |
| --- | --- |
| `TESSERARR_CENTRAL_URL` | Die Adresse der Zentrale. **Nur https**; einfaches http gilt nur für eine Loopback-Adresse als Zahl (`127.0.0.1`, `::1`), nicht für den Namen `localhost` (Entwicklung). Ohne Zugangsdaten und ohne Query. |
| `TESSERARR_SATELLITE_TOKEN_FILE` | Die Datei mit dem Token (ein Docker-Secret). Empfohlen. |
| `TESSERARR_SATELLITE_TOKEN` | Das Token selbst, statt der Datei. Nicht beides. Es steht in Container-Listen. |
| `TESSERARR_CENTRAL_CA_FILE` | Ein CA-Bündel, wenn die Zentrale eine eigene Zertifizierungsstelle hat. Die Zertifikatsprüfung **lässt sich nicht abschalten**; das ist der einzige Weg, einer anderen CA zu vertrauen. |
| `TESSERARR_SATELLITE_ROOTS` | Die Ordner, die dieser Satellit lesen darf, `name=/pfad` durch Komma getrennt. Die Namen sind die Wurzelnamen der Medienfreigaben. |
| `TESSERARR_SATELLITE_SYNCTHING_URL`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`, `TESSERARR_SATELLITE_SYNCTHING_API_KEY` | Das Syncthing neben dem Satelliten: die einzige Adresse, an die sein Schlüssel geschickt werden darf, und der Schlüssel (Datei empfohlen; nicht beides). Ohne die Adresse wird jede Syncthing-Prüfung abgelehnt. Siehe [Verbindungen](/tesserarr/de/admin/connections/#syncthing-über-einen-satelliten). |

Eine falsche Einstellung beendet den Start mit einer Meldung, die die Variable nennt und ihren Wert nie wiederholt.

## Wie er mit der Zentrale spricht

Alles ist eine Anfrage des Satelliten an die Zentrale, über https, mit dem Token als `Authorization: Bearer` (nie in
einer Adresse).

| Aufruf | Alle | Antwort |
| --- | --- | --- |
| `POST /api/v1/satellite/heartbeat` | 30 s | `204`; `426` mit `{"supported":[1]}`, wenn der Satellit eine Protokollversion spricht, die die Zentrale nicht kennt |
| `POST /api/v1/satellite/jobs/claim` | 5 s | `200` mit `{id, type, payload}` oder `204`, wenn kein Auftrag da ist |
| `POST /api/v1/satellite/jobs/{id}/result` | einmal je Auftrag | `204`; die Auftrags-ID ist der Idempotenzschlüssel: derselbe Status noch einmal ist `204`, ein anderer Status `409`, ein Auftrag eines anderen Satelliten `404` |

Die Zeitgrenzen sind 5 s zum Verbinden und 15 s insgesamt. Ein fehlgeschlagener Aufruf wird mit wachsender Pause
wiederholt, 1 s, verdoppelt bis 60 s, mit ±25 % Streuung; ein beantworteter Aufruf beginnt wieder bei 1 s. Ein `401` oder
`403` (Token widerrufen oder falsch) und ein `426` (Protokollversion) halten den Satelliten **15 Minuten** an und werden
protokolliert. Ein Ergebnis, das die Zentrale nicht mehr will (`404`, `409`), wird verworfen. Ein Auftrag, den ein
Satellit abgeholt und nicht beantwortet hat, verfällt nach 5 Minuten.

Eine Adresse mit 10 fehlgeschlagenen Token-Prüfungen in 5 Minuten wird 5 Minuten lang gesperrt: Währenddessen wird
eine fehlgeschlagene Prüfung mit `429` statt `401` beantwortet. Eine Anfrage mit gültigem Satelliten-Token geht weiter
durch, ein Satellit wird also nicht von fremden schlechten Anfragen derselben Adresse aufgehalten. Die Sperre steht im
[Protokoll](/tesserarr/de/admin/audit-log/). Eine fehlgeschlagene Prüfung während der Sperre beginnt die 5 Minuten neu,
und wird dieselbe Adresse innerhalb einer Stunde erneut gesperrt, verdoppelt sich die Sperre (5, 10, 20, 40 Minuten,
höchstens 1 Stunde).

Warum ein gültiges Token eine gesperrte Adresse passieren darf: Ein Satelliten-Token ist `tsr_` plus 40 zufällige
Zeichen aus `A-Z a-z 0-9` (etwa 238 Bit), Raten ist aussichtslos. Die Sperre hält Rauschen und Log-Überflutung klein;
sie ist nicht das, was das Token schützt.

!!! warning "Hinter einem Reverse Proxy `TESSERARR_TRUSTED_PROXIES` setzen"
    Die Sperre zählt je Client-Adresse. Ohne `TESSERARR_TRUSTED_PROXIES` mit dem Proxy kommt jede Anfrage von der
    Adresse des Proxys, alle Satelliten teilen sich einen Zähler, und 10 schlechte Anfragen von irgendwo sperren
    diese eine Adresse. Siehe [Reverse Proxy](/tesserarr/de/install/reverse-proxy/).

## Was er in 0.1.0 kann

| Auftrag | Tut |
| --- | --- |
| `probe` | Antwortet mit seiner Version, dem Protokoll und den Namen seiner Wurzeln. Harmlos; der Knopf *Prüfauftrag senden* der Seite schickt ihn. |
| `index_scan` | Liest den Ordnerbaum unterhalb eines Ordners in einer seiner Wurzeln und schickt die Ordner (Pfad, Zähler, Größe, Änderungszeit; nie ein Dateiname) in Stapeln von höchstens 500 an die Zentrale. Inkrementell oder vollständig, siehe [Medienfreigaben, Index](/tesserarr/de/admin/media-shares/#index). Verlässt die Wurzel nie: ein Pfad mit `..`, ein absoluter Pfad oder ein Link, der hinauszeigt, wird abgewiesen; symbolischen Links wird nicht gefolgt. |

| `syncthing_check` | Fragt das Syncthing neben ihm, ob es antwortet (der Schlüssel gehört dem Satelliten und geht nur an dessen eigene Adresse). |
| `syncthing_folders` | Liest die Ordner dieses Syncthing, nur lesend, für die Ordnerliste einer Verbindung: die Ordner mit ihrem Zustand, nie ein Pfad. |

Schreiben und Hardlinks kommen mit 0.2.0. Der Satellit nennt in jedem Lebenszeichen, was er ausführen kann, und die
Zentrale schickt nichts anderes. Ein Satellit, der zu alt ist, um `syncthing_folders` zu nennen, wird auf der
Verbindungsseite so benannt („zu alt für diese Abfrage, bitte aktualisiere ihn“).

## Gesundheitsprüfung

Der Satellit hat keinen Port. Er berührt nach jedem beantworteten Lebenszeichen die Datei
`/tmp/tesserarr-satellite-ok` und löscht sie, wenn eines fehlschlägt oder der Prozess endet. Der `HEALTHCHECK` des Images
liest sie: gesund, wenn die Datei jünger als drei Minuten ist. Nimm `docker inspect` oder dein Monitoring auf die
Container-Gesundheit, keine Adresse.

## Widerrufen

*Satellit widerrufen* auf seiner Seite (oder `tesserarr:satellite:revoke`) sperrt das Token sofort und gibt seine
offenen Aufträge auf. Der Container läuft weiter, wird aber abgewiesen und pausiert 15 Minuten zwischen den Versuchen.
Seine Medienfreigaben bleiben eingetragen.

## Prüfe es

Etwa eine Minute nach dem Start, auf der Maschine des Satelliten:

```bash
docker compose ps --format "{{.Service}} {{.Health}}"
```

```text
tesserarr-satellite healthy
```

`unhealthy` heißt, dass kein Heartbeat beantwortet wurde: Lies `docker compose logs tesserarr-satellite`.

## Aktualisieren, zurückrollen, entfernen

Ein Satellit behält keine Daten. Zum Aktualisieren oder Zurückrollen setzt du den Image-Tag und führst
`docker compose up -d` aus; nutz dieselbe Version wie die Zentrale. Sichere nur deine Compose-Datei: Ein verlorenes Token
ersetzt du, indem du den Satelliten widerrufst und neu registrierst. Zum Entfernen führst du `docker compose down` aus,
löschst die Token-Datei und widerrufst den Satelliten.
