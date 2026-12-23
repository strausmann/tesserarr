---
title: Sicherheits-Header
description: Was die Instanz an den Browser sendet, was ein vorgeschalteter Proxy nicht doppelt setzen darf und wie man es prüft.
---

Jede Antwort der Instanz trägt Sicherheits-Header. Die Entscheidung und ihre Gründe stehen in
[ADR-0023](https://github.com/strausmann/tesserarr/blob/main/docs/decisions/0023-security-headers-and-an-enforced-content-security-policy.md)
(englisch).

## Was die Instanz sendet

| Header | Wert | Warum |
| --- | --- | --- |
| `Content-Security-Policy` | Seiten: Skripte nur von dieser Herkunft, kein Inline-Skript, kein `eval`, Stile per Nonce, kein Einbetten, kein `<base>`, keine Plug-ins; die API-Referenz `/docs/api` hat eine eigene, weitere Stil-Regel; alles, was keine Seite ist: nichts darf laden | ein eingeschleustes Skript läuft nicht |
| `X-Content-Type-Options` | `nosniff` | der Browser rät nie einen Typ, auch bei Dateien nicht |
| `X-Frame-Options` | `DENY` | dasselbe wie `frame-ancestors 'none'`, für alte Browser |
| `Referrer-Policy` | `same-origin` | ein Link auf eine andere Seite trägt keinen `Referer`, so verlässt kein Einladungs- oder Wiederherstellungslink die Instanz |
| `Permissions-Policy` | Sensoren, Kamera, Mikrofon, Standort und Ähnliches aus; Passkeys und Zwischenablage an für diese Herkunft | die Oberfläche fragt nach nichts anderem |
| `Strict-Transport-Security` | `max-age=31536000`, nur bei https | siehe unten |

Seiten gehen außerdem mit `Cache-Control: private, no-cache` hinaus, weil die Nonce darin zu genau einer Antwort gehört.

### HSTS

`Strict-Transport-Security` wird nur gesendet, wenn die Anfrage als https erkannt ist: direkt oder über
`X-Forwarded-Proto: https` von einem Proxy aus `TESSERARR_TRUSTED_PROXIES`. Ohne vertrauten Proxy sieht eine Instanz
hinter einem Proxy reines http und sendet keinen: Der Header wäre auf einer Anfrage, die kein https ist, falsch, und ein
Browser, der ihn sich für eine Adresse merkt, die kein https kann, sperrt sich selbst aus. Es gibt kein
`includeSubDomains` und kein `preload`: Sie entscheiden für eine ganze Domain, und die gehört der Instanz nicht.
`TESSERARR_HSTS_MAX_AGE=0` schaltet ihn aus, eine kleinere Zahl verkürzt ihn.

## Was ein vorgeschalteter Proxy nicht doppelt setzen darf

Zwei Header gleichen Namens ersetzen sich nicht, der Browser liest beide.

| Header | Ein zweiter am Proxy |
| --- | --- |
| `Content-Security-Policy` | beide Richtlinien gelten, es zählt also das Strengere. Ein Proxy kann unsere nicht lockern, aber die Seite brechen, wenn er verbietet, was die Oberfläche braucht (zum Beispiel `style-src` ohne die Nonce). Keine setzen. |
| `X-Content-Type-Options`, `X-Frame-Options` | `nosniff, nosniff` liest mancher Browser als unbekannt. Nicht hinzufügen; muss der Proxy ihn setzen, ersetzt er unseren. |
| `Referrer-Policy` | der Browser nimmt den letzten; ein lockererer vom Proxy hebt den Schutz der Links auf. Keinen setzen. |
| `Strict-Transport-Security` | am Proxy nur setzen, wenn die Instanz https nicht sieht (`TESSERARR_TRUSTED_PROXIES` leer), und dann einmal. Mit vertrautem Proxy `TESSERARR_HSTS_MAX_AGE` hier setzen und dort nichts. |

Setzt der Proxy von sich aus Header, schalte das für diesen Host ab oder lass ihn unsere ersetzen (nginx
`proxy_hide_header`, Traefik eine Middleware ohne diese Felder, Caddy `header_down -Feld`).

Die Header einer Seite machen mit den Cookies zusammen etwa 2 KiB aus, unter den 4 KiB Puffer, mit dem ein nginx in der
Standardeinstellung sie liest. Antwortet ein Proxy mit `502` und „upstream sent too big header“ im Protokoll, erhöh
seinen Puffer (nginx `proxy_buffer_size` und `proxy_buffers`), statt einen Header zu entfernen.

## So prüfst du es

```sh
curl -sI https://tesserarr.example.org/login
```

Die Antwort trägt jeden Header oben genau einmal. Steht eine Zeile doppelt, setzt ein Proxy eigene. Bei der Richtlinie
einer Seite achte auf `script-src 'self'` und `frame-ancestors 'none'`, ohne `unsafe-inline` und `unsafe-eval` nach
`script-src`. Im Browser zeigt die Konsole eine Zeile `Refused to ...`, wenn eine Richtlinie verletzt wird, und die
Entwicklerwerkzeuge listen die Header jeder Antwort.

Eine neue Quelle für ein Skript, ein Bild oder eine Verbindung wird nicht am Proxy ergänzt, sondern im Code an einer
benannten Stelle: der Tabelle in `app/Http/Security/SecurityHeaders.php`, zusammen mit dem festgehaltenen Text in
`tests/Feature/Security/SecurityHeadersTest.php`. Der Test schlägt fehl, bis beides übereinstimmt.
