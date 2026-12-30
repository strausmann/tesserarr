---
title: Hinter CGNAT oder DS-Lite
description: Die Zentrale über Pangolin, Cloudflare Tunnel oder Tailscale Funnel erreichbar machen, samt WebSockets.
---

Freunde, ihre Arr-Dienste und deine Satelliten müssen die Zentrale erreichen. Syncthing selbst kommt über seine eigenen
Relays durch, die Weboberfläche und die API brauchen aber eine erreichbare Adresse. Tesserarr hat kein eigenes Relay
(Entscheidung 0014): Hat dein Anschluss keine öffentliche IPv4-Adresse, setz einen Tunnel davor.

| Tunnel | Passt, wenn | Adresse |
| --- | --- | --- |
| [Pangolin](#pangolin) | du einen eigenen Tunnel-Server auf einer kleinen Cloud-VM betreibst | deine Domain |
| [Cloudflare Tunnel](#cloudflare-tunnel) | deine Domain bei Cloudflare liegt | deine Domain |
| [Tailscale Funnel](#tailscale-funnel) | dein Homelab schon in einem Tailnet ist | ein Name unter `*.ts.net` |

**Was wir getestet haben:** die Seite des Stacks, mit einem Ersatz-Connector in einem eigenen Compose-Netz: die vertraute
Proxy-Adresse, die Client-Adresse im Zugriffslog, das WebSocket-Upgrade und dessen Herkunftsprüfung. Die drei Dienste
selbst sind nicht mit einem Konto gelaufen; was hier über sie steht, folgt der verlinkten Dokumentation der Anbieter.

## Was jeder Tunnel braucht

- Den ganzen Host an Port `8080` des Containers `web` weiterleiten, samt WebSocket-Upgrades. Die Live-Aktualisierung
  nutzt den Pfad `/app`; eine eigene Regel ist nicht nötig.
- Den öffentlichen Hostnamen in der Kopfzeile `Host` behalten. Die Instanz weist andere Hosts ab.
- `APP_URL` auf die öffentliche `https://`-Adresse setzen.
- `TESSERARR_TRUSTED_PROXIES` auf die Adresse setzen, unter der der Container `web` den Connector sieht, und nicht weiter.
- Keine Anmeldung des Tunnel-Dienstes vor Tesserarr setzen: Satelliten und API-Token kommen daran nicht vorbei.
  Tesserarr hat seine eigene Anmeldung.
- Am Tunnel keine Sicherheits-Kopfzeilen ergänzen, die Instanz [sendet sie selbst](/tesserarr/de/install/security-headers/).

## Dem Connector ein eigenes Netz geben

Läuft der Connector als Container, leg `compose.override.yaml` neben `compose.yaml` an. Compose liest die Datei von
selbst. Der Connector bekommt ein Netz `edge`, das er sich nur mit `web` teilt, die Datenbank erreicht er also nicht. Er
liest seine Geheimnisse aus einer eigenen Datei, `tunnel.env`, die die anderen Container nie sehen. `192.0.2.0/24` ist
ein für Beispiele reservierter Bereich: Ersetz ihn, hier und unten, durch einen privaten Bereich, den in deinem Netz
nichts anderes nutzt.

```yaml
networks:
  edge:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          ip_range: 192.0.2.128/25
          gateway: 192.0.2.1
services:
  web:
    networks:
      default: {}
      edge: {}
  tunnel:
    image: <Connector-Image, siehe unten>
    restart: unless-stopped
    env_file:
      - tunnel.env
    networks:
      edge:
        ipv4_address: 192.0.2.10
```

Leg `tunnel.env` mit `chmod 600` an, setz `TESSERARR_TRUSTED_PROXIES=192.0.2.10` in der `.env` und führe
`docker compose up -d` aus. Der Connector erreicht die Instanz unter `http://web:8080`. Prüf die Trennung:

```bash
docker compose exec tunnel getent hosts postgres || echo "postgres: not reachable"
```

```text
postgres: not reachable
```

Manche Connector-Images haben keine Shell; dann zeigt `docker compose config` die Netze jedes Dienstes.

## Pangolin

1. Leg in Pangolin eine [Site](https://docs.pangolin.net/manage/sites/install-newt) an und nimm Endpunkt, ID und Secret.
2. Trag sie in `tunnel.env` ein:

```text
PANGOLIN_ENDPOINT=https://pangolin.example.org
NEWT_ID=...
NEWT_SECRET=...
```

3. Nimm in der Override-Datei beim Dienst `tunnel` `image: fosrl/newt:<version>` (eine Version aus den
   [Releases](https://github.com/fosrl/newt/releases)).
4. Leg eine [HTTP-Ressource](https://docs.pangolin.net/manage/resources/public/http-https) auf deiner Domain an, mit dem
   Ziel `http`, `web`, `8080`. Öffne dann die Ressource, geh auf **Authentication** und schalte
   **Use Platform SSO** aus (und jede andere Anmeldeart, die du ergänzt hast), sodass die
   [Authentifizierungs](https://docs.pangolin.net/manage/resources/public/authentication)-Seite keine zeigt.
5. Ein Target-Health-Check, der den Container beim Namen ruft, braucht diesen Namen in `TESSERARR_TRUSTED_HOSTS`, siehe
   [Konfiguration](/tesserarr/de/install/configuration/).

Pangolin liefert seine Ressourcen über Traefik aus, das
[WebSocket-Verbindungen ohne weitere Einstellung durchreicht](https://doc.traefik.io/traefik/expose/overview/).

## Cloudflare Tunnel

1. [Leg im Cloudflare-Dashboard einen Tunnel an](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/)
   und kopier sein Token.
2. Trag es als `TUNNEL_TOKEN=...` in `tunnel.env` ein.
3. Nimm in der Override-Datei diese Zeilen beim Dienst `tunnel` (eine Version aus den
   [Releases](https://github.com/cloudflare/cloudflared/releases)):

```yaml
    image: cloudflare/cloudflared:<version>
    command: tunnel --no-autoupdate run
```

4. Füg eine veröffentlichte Anwendung mit deinem Hostnamen und der Service-URL `http://web:8080` hinzu. Lass den
   [HTTP Host Header](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/configure-tunnels/cloudflared-parameters/origin-parameters/)
   leer. Leg für diesen Hostnamen keine Cloudflare-Access-Anwendung an.
5. Prüf, dass [WebSockets](https://developers.cloudflare.com/network/websockets/) für die Domain eingeschaltet sind.
   Cloudflare schließt eine Verbindung, über die eine Weile keine Daten laufen; die Live-Aktualisierung sendet selbst Pings.

Cloudflare reicht die Adresse der Besucher in
[`X-Forwarded-For`](https://developers.cloudflare.com/fundamentals/reference/http-headers/) weiter. Cloudflare beendet
die TLS-Verbindung und kann den Verkehr also lesen.

## Tailscale Funnel

Funnel [braucht MagicDNS, HTTPS-Zertifikate und das Node-Attribut `funnel`](https://tailscale.com/kb/1223/funnel) und
veröffentlicht auf Port 443, 8443 oder 10000 unter einem Namen unter `*.ts.net`. Ist Tailscale auf dem Docker-Host
installiert, braucht es keinen Connector-Container. Schreib nur das in `compose.override.yaml`:

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          gateway: 192.0.2.1
```

Setz `APP_URL=https://<rechner>.<tailnet>.ts.net` und `TESSERARR_TRUSTED_PROXIES=192.0.2.1` (der Host, aus Sicht des
Containers), führe `docker compose down` und `docker compose up -d` aus (ein vorhandenes Netz wird nicht im Betrieb
geändert) und veröffentliche dann den Port:

```bash
tailscale funnel --bg 8080
tailscale funnel status
```

`status` zeigt deine Adresse unter `*.ts.net` mit dem Proxy-Ziel `http://127.0.0.1:8080`. Siehe die
[Befehlsreferenz](https://tailscale.com/docs/reference/tailscale-cli/funnel). Tailscale behält die Kopfzeile `Host` und
setzt `X-Forwarded-For`, `X-Forwarded-Host` und `X-Forwarded-Proto`
([Quelltext](https://github.com/tailscale/tailscale/blob/main/ipn/ipnlocal/serve.go)). Die Dokumentation erwähnt
WebSockets nicht, führ deshalb die Prüfung unten aus.

Jeder Prozess auf dem Host, der den Port erreicht, erscheint unter derselben Gateway-Adresse. Lass den Port an
`127.0.0.1` gebunden.

## Prüfe es

Von außerhalb deines Netzes, mit deinem Hostnamen und dem Wert von `REVERB_APP_KEY` (er ist kein Geheimnis, jede Seite
bekommt ihn). `curl` bleibt mit dem Socket verbunden und bricht nach fünf Sekunden ab:

```bash
curl -s https://media.example.org/up
curl -s -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" \
  -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: AAAAAAAAAAAAAAAAAAAAAA==" \
  -H "Origin: https://media.example.org" "https://media.example.org/app/<REVERB_APP_KEY>?protocol=7"
```

```text
ok
HTTP/1.1 101 Switching Protocols
...
{"event":"pusher:connection_established","data":"{\"socket_id\":\"...\",\"activity_timeout\":30}"}
```

Sieh dann nach, welche Adresse die Instanz gesehen hat, und führe nach ein paar Minuten Nutzung den Selbsttest aus:

```bash
docker compose logs web --tail 5
docker compose exec web php artisan tesserarr:selftest
```

Die Zeile im Zugriffslog beginnt mit der öffentlichen Adresse der Besucher, nicht mit `192.0.2.…`. Der Selbsttest
behält `OK    proxy          No sign of a reverse proxy that is not trusted.`

## Den Connector sichern, aktualisieren und entfernen

**Sichern:** `tunnel.env` und `compose.override.yaml`. Mehr brauchst du von den Connectoren nicht: Newt und
`cloudflared` nehmen ihre Zugangsdaten aus `tunnel.env`, und der Tunnel selbst ist beim Dienst angelegt. Tailscale auf
dem Host hält seine Identität und die Funnel-Einstellungen in seinem eigenen Zustandsordner (`/var/lib/tailscale`); nach
einer Neuinstallation des Hosts meldest du dich neu an und wiederholst `tailscale funnel --bg 8080`.

**Aktualisieren:** die neue Version in die Override-Datei schreiben, dann

```bash
docker compose pull tunnel
docker compose up -d tunnel
docker compose logs tunnel --tail 5
```

Das Log meldet eine Verbindung zu deinem Tunnel-Dienst. Führ die [Prüfung](#prüfe-es) noch einmal aus. Tailscale
aktualisiert sich mit den Paketen des Hosts.

**Entfernen:** Lösch zuerst die Ressource (Pangolin) oder die veröffentlichte Anwendung und den Tunnel (Cloudflare),
damit die Adresse nicht mehr antwortet. Entferne dann den Dienst `tunnel`, das Netz `edge` und die Zeilen für `web` aus
der Override-Datei, lösch `tunnel.env`, leere `TESSERARR_TRUSTED_PROXIES` in der `.env` und führe
`docker compose up -d --remove-orphans` aus. Bei Tailscale führst du `tailscale funnel reset` aus und prüfst mit
`tailscale funnel status`, dass nichts mehr aufgeführt ist.
