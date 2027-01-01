---
title: Reverse Proxy
description: HTTPS vor die Weboberfläche setzen und die echte Absenderadresse durchreichen.
---

Das Image liefert reines HTTP auf Port `8080`. Davor gehört ein Reverse Proxy, der HTTPS abschließt, zum Beispiel Caddy,
Traefik oder nginx.

- Leite den ganzen Host auf Port `8080` des Containers `web` weiter, WebSocket-Upgrades eingeschlossen: die
  Live-Aktualisierung nutzt sie unter dem Pfad `/app`, den der Webserver an den Container `reverb` weiterleitet. Der
  Proxy braucht dafür keine eigene Regel. Weitergeleitet wird genau `/app/<App-Schlüssel>`, so wie gesendet: Buchstaben, Ziffern, `.`, `_`, `~`, `+`, `=` und `-`; alles andere unter `/app`, auch mit kodierten Punkten und Schrägstrichen, antwortet 404.
- Reiche die Absenderadresse in `X-Forwarded-For` durch und trag den Proxy in `TESSERARR_TRUSTED_PROXIES` ein, damit das
  Zugriffsprotokoll und die Anmelde-Drosselung die echte Adresse sehen ([Konfiguration](/tesserarr/de/install/configuration/)).
- Setze `APP_URL` auf die öffentliche `https://`-Adresse.
- Setz die Sicherheits-Header nicht am Proxy: Die Instanz sendet sie selbst, siehe [Sicherheits-Header](/tesserarr/de/install/security-headers/).

## Welcher Adresse du vertraust

Der Webserver lauscht nur auf `127.0.0.1:8080` des Hosts. Was in `TESSERARR_TRUSTED_PROXIES` gehört, hängt davon ab, wo
der Proxy läuft.

**Proxy auf dem Host.** `web` sieht ihn als Gateway des Netzes des Stacks:

```bash
docker network inspect tesserarr_default -f '{{(index .IPAM.Config 0).Gateway}}'
```

Der Befehl gibt eine Adresse aus. Docker kann dem Netz nach `docker compose down` einen anderen Bereich geben. Leg den
Bereich deshalb in `compose.override.yaml` fest und nimm dessen Gateway:

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          gateway: 192.0.2.1
```

`192.0.2.0/24` ist ein für Beispiele reservierter Bereich: Nimm einen privaten Bereich, den in deinem Netz nichts anderes
nutzt.

Docker kann den Bereich eines bestehenden Netzes nicht ändern, deshalb steht der ganze Stack einmal. Nimm hier nicht nur
`up -d`: Das ersetzt das Netz unter der laufenden Datenbank, und der Stack bleibt unten. Sondern:

```bash
docker compose down
docker compose up -d --wait
docker network inspect tesserarr_default -f '{{(index .IPAM.Config 0).Gateway}}'
```

Die Daten bleiben in `./data`. Die letzte Zeile gibt das Gateway deines Bereichs aus:

```text
192.0.2.1
```

**Proxy in einem Container.** Er erreicht `127.0.0.1` des Hosts nicht. Füg ihn in der Override-Datei mit einem Netz, das
er sich nur mit `web` teilt, und einer festen Adresse hinzu, so wie
[einen Tunnel-Connector](/tesserarr/de/install/tunnels/#dem-connector-ein-eigenes-netz-geben), leite auf
`http://web:8080` weiter und vertraue dieser Adresse. Läuft der Proxy in einem anderen Compose-Projekt, binde dieses Netz
dort als `external` ein und gib dem Proxy darin eine feste Adresse.

## Wenn dem Proxy nicht vertraut wird

Die Grenzen je Adresse zählen je Client-Adresse: der Token-Pfad (600 Anfragen in der Minute, falsche Bearer
eingeschlossen) und die Sperre der Satelliten-Routen. Ist `TESSERARR_TRUSTED_PROXIES` leer, hat jeder Client hinter dem
Proxy die Adresse des Proxys, alle teilen einen Zähler, und falsche Anfragen von irgendwem sperren jeden rechtmäßigen
Token-Client aus.

Der [Selbsttest](/tesserarr/de/admin/status/) warnt davor (Prüfung *Reverse Proxy*). Er betrachtet drei Dinge
zusammen: Die Anfrage trägt `X-Forwarded-For`, der Absender steht nicht in `TESSERARR_TRUSTED_PROXIES`, und der Absender
hat keine öffentliche Adresse (ein Proxy steht neben der Anwendung, auf Loopback oder in einem privaten Netz; ein Client
aus dem Internet kann die Kopfzeile ebenfalls senden und zählt nicht). Eine einzelne Anfrage ist kein Zeichen: Es braucht
drei Zählungen im Abstand von mindestens 30 Sekunden innerhalb von 15 Minuten. Einmal angezeigt, bleibt die Warnung
stehen, solange solche Anfragen kommen, und verschwindet von selbst 15 Minuten nach der letzten (bis zu 30 Sekunden
früher) oder wenn sich die Liste ändert.

!!! note "Eine Warnung heißt nicht immer: Proxy"
    Jeder auf der privaten Seite des Netzes kann `X-Forwarded-For` von Hand senden, und ohne Proxy sieht die Warnung
    nur das. Sie speichert nur eine Zahl, nie eine Adresse oder einen Kopfzeilenwert, und kann deshalb nicht sagen,
    wer. Hinter einem Proxy trag dessen Adresse in `TESSERARR_TRUSTED_PROXIES` ein.

## Was als eine Client-Adresse zählt

Grenzen je Adresse zählen eine *Quelle*, und die Adresse wird vorher in eine einheitliche Form gebracht:

- Eine IPv4-abgebildete Adresse (`::ffff:203.0.113.7`) und eine Adresse aus dem NAT64-Präfix (`64:ff9b::/96`) zählen als
  die IPv4-Adresse darin. Eine Zonenkennung (`fe80::1%eth0`) wird abgeschnitten, und die Schreibweise einer IPv6-Adresse
  spielt keine Rolle.
- **Jede IPv6-Adresse zählt als ihr /64-Netz**, öffentlich, Unique Local (`fc00::/7`) und Link-Local (`fe80::/10`) gleich;
  nur die Loopback `::1` bleibt ganz. Ein Gerät wählt die unteren 64 Bit frei, im Heimnetz wie im Internet; eine Grenze
  je volle Adresse würde nichts begrenzen. Es gibt keine Ausnahme für einen privaten Bereich oder ein Overlay und keine
  Einstellung dafür.
- **Was das für dich heißt:** Alle Rechner, die ein IPv6-Präfix teilen, zählen als eine Quelle, wie IPv4 hinter einem
  NAT: die Rechner eines Heimnetzes oder Standorts und die Teilnehmer eines Overlays oder Mesh-VPNs, das ihnen ein Präfix
  gibt. Sie teilen sich die Anmeldegrenze (30 in der Minute) und den Token-Pfad (600 Anfragen in der Minute).
- **Neue Sitzungen:** Ein Seitenaufruf, der keine eigene Sitzung mitbringt (kein Cookie oder das einer beendeten
  Sitzung), beginnt eine. Eine Quelle beginnt höchstens 600 in der Minute und bekommt darüber `429`; ein Browser, dessen
  Sitzung noch besteht, zählt nicht. Ein Proxy, den du nicht als vertrauenswürdig eingetragen hast, macht alle Besucher
  zu einer Quelle.
- **Satelliten:** Ein ruhender Satellit macht etwa 14 Anfragen in der Minute (alle 30 Sekunden ein Herzschlag, alle 5
  Sekunden eine Auftragsabfrage). Etwa 40 Satelliten hinter einem Präfix bleiben unter den 600 in der Minute des
  Token-Pfads; das Indizieren kommt mit den Anfragen für seine Pakete dazu, plane also weniger ein, wenn viele
  gleichzeitig indizieren. Andere API-Clients hinter demselben Präfix zählen mit.

Die Zähler enthalten nur einen Hash der Adresse mit einem Schlüssel, nie die Adresse selbst.

Anfragekörper sind zweifach begrenzt: Der Webserver im Image weist Körper über 1,25 MiB ab, die Anwendung Körper über
64 KiB mit `413`, unter jeder Adresse und bevor sie sie liest. Einige Routen nehmen mehr, jede hinter ihrer Anmeldung:
eine Einladung oder dein eigener PGP-Schlüssel 80 KiB, das Ergebnis eines Satelliten-Auftrags 270 000 Byte, das Logo
eines Anmeldeanbieters 272 KiB und Index-Pakete, Sammeländerungen an Freigaben und der Import aus Plex bis etwa 1,1 MiB.
Eine Proxy-Grenze unter 1,25 MiB schneidet diese ab; eine höhere bewirkt nichts.

Der Webserver liest eine Anfrage vollständig, bevor PHP sie bekommt, und sammelt die Antwort ein, bevor er sie sendet,
sodass eine langsame Verbindung PHP nicht beschäftigt. Die Fristen:

| Was | Zeit | Danach |
|---|---|---|
| Ein Anfragekörper kommt an (gezählt ab Ende der Kopfzeilen) | 10 Sekunden | `408` oder die Verbindung wird geschlossen |
| Der Client nimmt nichts von einer Antwort ab | etwa 1 Minute | die Verbindung wird geschlossen |
| Eine Antwort ist vollständig abgenommen | höchstens 120 Sekunden | die Verbindung wird geschlossen |
| Eine offene Verbindung wartet auf die nächste Anfrage | 2 Minuten | die Verbindung wird geschlossen |

Ein Körper braucht ein `Content-Length`: Enthält er Daten und kommt ohne (chunked), wird er mit `411` abgewiesen, weil
ein abgebrochener wie ein vollständiger aussähe. Ein leerer chunked Körper, ein vor dem ersten Byte abgebrochener und
eine HTTP/1.0-Anfrage ohne Länge erreichen die Anwendung als Anfrage ohne Körper. Browser, Satellit, `curl` und Python
`requests` senden die Länge mit, außer wenn ein Skript einen Körper unbekannter Größe streamt. Ein vorgeschalteter Proxy
muss sie weitergeben.

### Arbeitsspeicher

Körper und Antworten liegen im Arbeitsspeicher, solange sie unterwegs sind. Die Compose-Datei begrenzt den Container
`web` auf 2 GiB (`TESSERARR_WEB_MEMORY`), und der Webserver nimmt 70 % dieser Grenze als Grenze seines eigenen Heaps,
sodass Platz für PHP bleibt. Gemessen mit diesem Aufbau:

- 2 GiB hielten in jeder Messung: 2.000 Clients, die nie lesen, und 400 unfertige Körper zu 1,25 MiB im selben Moment,
  auch neben normaler Nutzung (Spitze etwa 1,6 GiB).
- 1 GiB hielt eines von beiden nur auf einem sonst ruhenden Server. Neben normaler Nutzung oder kurz nach einer Welle
  von Clients, die nie lesen, beendeten die Körper den Container.

Mit weniger als 2 GiB kann ein solcher Angriff den Container neu starten. Jenseits der gemessenen Zahlen kann er das
auch mit 2 GiB. Der Container startet dann neu (`restart: unless-stopped`); Anmeldungen in diesem Moment gehen verloren.
Im Container begrenzt nichts die Zahl der Verbindungen oder Anfragen. Ist Tesserarr aus dem Internet erreichbar, muss
dein Proxy beides je Besucher begrenzen, Verbindungen und Anfragen: In einer Messung verzögerten 1.000 gleichzeitige
einfache Seitenaufrufe von einer Adresse die Antworten um mehr als 10 Sekunden.

Eine Anfrageadresse über 8 KiB wird mit `414` beantwortet, ein `Referer`-Kopf über 2 KiB wird nicht beachtet.

Ein als JSON gesendeter Körper, der keines ist, wird mit `400` (`invalid_json`) abgelehnt, bevor etwas geschieht. Ein
Körper über 64 KiB auf einer der Routen mit höherer Grenze bekommt auch dann `400`, wenn er tiefer als 32 Ebenen
verschachtelt ist (`invalid_json`) oder mehr als 20.000 Objekte und Listen oder 100.000 Einträge enthält (`json_too_complex`). In der
Oberfläche erscheint bei `413`, `414` oder `415` ein kurzer Hinweis, und deine Eingaben bleiben stehen.

## Prüfe es

```bash
curl -s https://media.example.org/up
docker compose logs web --tail 1
```

```text
ok
web-1  | 203.0.113.7 - - [29/Dec/2026:22:22:14 +0000] "GET /up HTTP/1.1" 200 2 "-" "curl/8.14.1"
```

Die Zeile beginnt mit der Adresse des Clients. Steht dort die Adresse des Proxys, trag genau diese Adresse in
`TESSERARR_TRUSTED_PROXIES` ein, führe `docker compose up -d` aus und prüf noch einmal.
