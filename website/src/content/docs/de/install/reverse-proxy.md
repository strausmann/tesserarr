---
title: Reverse Proxy
description: HTTPS vor die Weboberfläche setzen und die echte Absenderadresse durchreichen.
---

Das Image liefert reines HTTP auf Port `8080`. Davor gehört ein Reverse Proxy, der HTTPS abschließt, zum Beispiel Caddy,
Traefik oder nginx.

- Leite den ganzen Host auf Port `8080` des Containers `web` weiter, WebSocket-Upgrades eingeschlossen: die
  Live-Aktualisierung nutzt sie unter dem Pfad `/app`, den der Webserver an den Container `reverb` weiterleitet. Der
  Proxy braucht dafür keine eigene Regel.
- Reiche die Absenderadresse in `X-Forwarded-For` durch und trag den Proxy in `TESSERARR_TRUSTED_PROXIES` ein, damit das
  Zugriffsprotokoll und die Anmelde-Drosselung die echte Adresse sehen ([Konfiguration](/tesserarr/de/install/configuration/)).
- Setze `APP_URL` auf die öffentliche `https://`-Adresse.
- Setz die Sicherheits-Header nicht am Proxy: Die Instanz sendet sie selbst, siehe [Sicherheits-Header](/tesserarr/de/install/security-headers/).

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
- Eine **öffentliche IPv6-Adresse zählt als ihr /64-Netz.** Wer ein Präfix zugeteilt bekommt, wählt die unteren 64 Bit
  frei; eine Grenze je volle Adresse würde nichts begrenzen. Wie bei IPv4 hinter einem NAT ist ein Haushalt oder ein
  Standort mit einem öffentlichen /64 eine einzige Quelle für alle seine Geräte: Sie teilen sich die Anmeldegrenze (30 in
  der Minute je Adresse) und den Token-Pfad (600 Anfragen in der Minute). Nutzen viele Clients eines Standorts die
  Instanz, plane das ein.
- **Private IPv6-Adressen werden nicht gekürzt:** Unique Local (`fc00::/7`), Link-Local (`fe80::/10`) und die Loopback.
  Ein Heimnetz oder ein Overlay (ein Mesh-VPN gibt allen Teilnehmern ein Präfix) teilt sich ein solches Präfix, und jedes
  Gerät hat dort eine eigene Adresse; jedes zählt für sich.

Die Zähler enthalten nur einen Hash der Adresse mit einem Schlüssel, nie die Adresse selbst.

Anfragekörper sind zweifach begrenzt: der Webserver im Image weist Körper über 2 MiB ab, die Anwendung Körper über 64 KiB
auf `/api/` mit `413`. Eine Proxy-Grenze darunter schadet nicht; eine höhere bewirkt nichts.
