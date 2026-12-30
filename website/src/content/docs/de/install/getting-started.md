---
title: Erste Schritte
description: Die Zentrale mit Docker Compose installieren, prüfen und das erste Konto anlegen.
---

**Stand:** 0.1.0 ist in Entwicklung. Nutz ein Vorschau-Image (`0.1.0-rc.N`) nur zum Testen.

## Was du brauchst

- Docker Engine mit dem Compose-Plugin.
- Eine Adresse, die deine Freunde erreichen, meist über einen [Reverse Proxy](/tesserarr/de/install/reverse-proxy/) oder
  einen [Tunnel](/tesserarr/de/install/tunnels/).

## Die zwei Dateien

```bash
mkdir tesserarr
cd tesserarr
curl -fsSLO https://raw.githubusercontent.com/strausmann/tesserarr/main/deploy/compose.yaml
curl -fsSL -o .env https://raw.githubusercontent.com/strausmann/tesserarr/main/deploy/env.example
chmod 600 .env
```

`compose.yaml` startet PostgreSQL 18, den einmaligen Schritt `migrate` sowie `web`, `worker`, `scheduler` und `reverb`
aus einem Image. Alle Daten liegen unter `./data`.

Die Container laufen ohne Linux-Capabilities (die Datenbank und der einmalige Schritt `prepare` bekommen die wenigen
zurück, die sie zum Übernehmen ihrer Datenordner brauchen), können keine Rechte dazugewinnen und haben ein nur lesbares
Dateisystem: Was sie im Betrieb schreiben, landet in einem tmpfs oder unter `./data`. Ein Dienst, den du in
`compose.override.yaml` änderst, behält diese Grenzen.

## .env ausfüllen

Setz `TESSERARR_IMAGE_TAG` und `APP_URL` und gib dann jedem `CHANGE_ME` einen eigenen Wert:

| Variable | Wert erzeugen mit |
| --- | --- |
| `APP_KEY`, `TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY` | `echo "base64:$(openssl rand -base64 32)"`, je einmal |
| `DB_PASSWORD` | `openssl rand -hex 24` |
| `REVERB_APP_KEY`, `REVERB_APP_SECRET` | `openssl rand -hex 16`, je einmal |

**Bewahr eine Kopie der `.env` außerhalb des Servers auf.** Eine Datenbank-Sicherung ist nur mit ihren Schlüsseln
vollständig lesbar, siehe [was ohne sie verloren ist](/tesserarr/de/admin/backups-and-upgrades/#ohne-die-schlüssel).

`APP_URL` ist die Adresse, die man eintippt. Passkeys sind an ihren Hostnamen gebunden, leg sie also vor dem ersten
Konto fest. Alle weiteren Variablen: [Konfiguration](/tesserarr/de/install/configuration/).

## Starten und prüfen

```bash
docker compose up -d --wait
docker compose exec web php artisan tesserarr:selftest
```

Der Selbsttest endet so:

```text
OK    database       The database answers.
OK    migrations     Every migration of this release has run.
OK    worker         A worker looped 18 s ago.
OK    scheduler      The scheduler ran 13 s ago.
OK    reverb         The WebSocket server answers.
...
Result: ok
```

Direkt nach dem Start brauchen `worker` und `scheduler` bis zu einer Minute, bis sie sich melden. `docker compose ps -a`
zeigt `prepare` und `migrate` als beendet mit Code 0: Beide laufen einmal je Start. Ist `migrate` fehlgeschlagen, lies
`docker compose logs migrate`.

Der Webserver lauscht nur auf `127.0.0.1:8080`. Setz einen Proxy oder Tunnel davor; auf dem Host selbst antwortet
`curl http://127.0.0.1:8080/up` mit `ok`.

## Das erste Konto

Es gibt keine Registrierungsseite. Hol dir den einmaligen Einrichtungscode und öffne deine `APP_URL`, siehe
[Ersteinrichtung](/tesserarr/de/install/first-run/).

## Medien auf diesem Host

Um Ordner zu teilen, die auf derselben Maschine liegen, ohne [Satellit](/tesserarr/de/install/satellite/), setz
`TESSERARR_MEDIA_DIR` in der `.env` auf den Ordner, zum Beispiel `TESSERARR_MEDIA_DIR=/srv/media`, und führe
`docker compose up -d` aus. `web` und `worker` sehen ihn nur lesend als `/media`. Die Container laufen als Benutzer
`10001`, der die Ordner lesen können muss. Ohne die Einstellung sehen sie einen leeren Ordner, `./data/media`.

```bash
docker compose exec worker ls /media
```

Der Befehl listet deine Ordner auf. `Permission denied` heißt, dass Benutzer `10001` sie nicht lesen kann.

## Die Installation entfernen

```bash
docker compose down
```

Das entfernt die Container und das Netz und behält `./data` und `.env`. Willst du alles endgültig löschen, lösch danach
den Ordner `tesserarr`; dafür brauchst du `sudo`, weil die Dateien den Benutzern der Container gehören. Entferne den
Eintrag im Proxy oder Tunnel und widerrufe, was du anderen Diensten gegeben hast (die API-Schlüssel deiner Verbindungen).
