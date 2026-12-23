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
- Setz die Sicherheits-Header nicht ein zweites Mal: Die Instanz sendet sie selbst, siehe [Sicherheits-Header](/tesserarr/de/install/security-headers/).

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

Anfragekörper sind zweifach begrenzt: der Webserver im Image weist Körper über 2 MiB ab, die Anwendung Körper über 64 KiB
auf `/api/` mit `413`. Eine Proxy-Grenze darunter schadet nicht; eine höhere bewirkt nichts.
