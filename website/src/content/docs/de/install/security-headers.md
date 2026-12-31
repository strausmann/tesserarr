---
title: Sicherheits-Header
description: Was die Instanz an den Browser sendet, was ein vorgeschalteter Proxy in Ruhe lassen muss und wie man es prüft.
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
| `Cross-Origin-Resource-Policy` | `same-origin` | keine Seite anderer Herkunft lädt eine Antwort der Anwendung (ein Bild, ein Skript, ein `fetch` ohne CORS) |
| `Cross-Origin-Opener-Policy` | `same-origin`, auf Seiten; nur über https (laut `APP_URL` oder Anfrage) und auf `localhost`, sonst ignoriert ein Browser sie | eine Seite anderer Herkunft, die eine unserer Seiten geöffnet hat, behält keinen Zugriff auf das Fenster |
| `Permissions-Policy` | Sensoren, Kamera, Mikrofon, Standort und Ähnliches aus; Passkeys und Zwischenablage an für diese Herkunft | die Oberfläche fragt nach nichts anderem |
| `Strict-Transport-Security` | nur auf Wunsch, siehe unten | ab Werk aus |

Seiten gehen außerdem mit `Cache-Control: private, no-store` hinaus: Die Nonce darin gehört zu genau einer Antwort, und
eine Seite kann ohne erneutes Laden die Seiten eines Kontos zeigen, deshalb wird keine Kopie aufbewahrt.

## Zurück nach dem Abmelden

Die Oberfläche behält die gesehenen Seiten im Verlauf des Browsers, damit „Zurück“ sofort da ist.

- Über https (und auf `localhost`) sind diese Einträge verschlüsselt. Ein Tab verwirft seinen Schlüssel, sodass „Zurück“
  wieder den Server fragt, sobald er von einer Änderung erfährt: auf einer Seite ohne Konto, bei einer Antwort für ein
  anderes Konto, wenn die Live-Verbindung einer Seite (Status, Satelliten) nach Sperre oder Abmeldung abgewiesen wird,
  und wenn die Ruhezeit der Anmeldung (`SESSION_LIFETIME`) ohne Antwort verstrichen ist.
- Über reines http kann ein Browser nicht verschlüsseln. Die Oberfläche zeigt dann keine aufbewahrte Seite: „Zurück“
  lädt die Seite vom Server.

Andere Tabs desselben Browsers ziehen mit: Bevor „Zurück“ etwas zeigt, verwirft ein Tab seinen Schlüssel, wenn ein
anderer Tab von einem anderen Konto oder von keinem erfahren hat.

Wovon ein Tab nicht erfährt, darauf kann er nicht reagieren. Wird eine Anmeldung auf dem Server beendet (Sperre,
Zurücksetzen, Abmelden an anderer Stelle) und kein Tab des Browsers stellt eine Anfrage, behält eine Seite ohne
Live-Verbindung ihren Schlüssel, bis die Ruhezeit verstrichen ist: Bis dahin zeigt „Zurück“ weiter die gesehenen Seiten.
Was auf dem Bildschirm steht, bleibt bis zur nächsten Anfrage.

### HSTS: aus, bis du es einschaltest

`Strict-Transport-Security` lässt einen Browser für einen Hostnamen nur noch https benutzen. Es gilt für **jeden Port und
jeden Dienst unter diesem Namen**: Liegt die Instanz unter `https://nas.example` und ein anderer Dienst antwortet unter
`http://nas.example:8096`, oder erreichst du denselben Namen im LAN über reines http, spricht der Browser mit beiden für
die ganze Dauer kein http mehr. Deshalb sendet die Instanz nichts, bis du dich entscheidest.

`TESSERARR_HSTS_MAX_AGE` ist die Zahl der Sekunden:

- nicht gesetzt oder leer: nichts wird gesendet (Voreinstellung);
- eine Zahl: `max-age=<Zahl>`, und nur wenn die Anfrage als https erkannt ist: direkt oder über
  `X-Forwarded-Proto: https` von einem Proxy aus `TESSERARR_TRUSTED_PROXIES`. Ohne vertrauten Proxy sieht eine Instanz
  hinter einem Proxy reines http und sendet nichts;
- `0`: sendet `max-age=0`, womit ein Browser vergisst, was er sich gemerkt hat. Den Wert wegzulassen tut das **nicht**:
  Ein Browser behält, was man ihm gesagt hat, bis die Dauer abläuft.

Fang mit einem kurzen Wert an (`300`, fünf Minuten), prüfe, dass jeder Dienst unter dem Namen noch läuft, und erhöhe dann.
Es gibt kein `includeSubDomains` und kein `preload`: Sie entscheiden für eine ganze Domain, und die gehört der Instanz
nicht.

## Was ein vorgeschalteter Proxy in Ruhe lassen muss

Reiche die Header der Instanz unverändert durch und setze am Proxy keine gleichen Namens. Sonst gilt:

| Was der Proxy tut | Ergebnis |
| --- | --- |
| setzt oder ersetzt einen Header gleichen Namens (gemessen mit Caddy: `header_down`) | er **ersetzt** unseren: Eine lockerere `Content-Security-Policy` oder `Referrer-Policy` am Proxy ist die, die der Browser bekommt |
| entfernt ihn | der Browser bekommt keinen: der Schutz ist weg |
| hängt eine zweite `Content-Security-Policy` an | der Browser setzt beide durch, es zählt also das Strengere; das ist der einzige Fall, der unsere nicht lockern kann, und er kann die Seite trotzdem brechen, wenn er verbietet, was die Oberfläche braucht (zum Beispiel `style-src` ohne die Nonce) |
| hängt ein zweites `X-Content-Type-Options` oder `Strict-Transport-Security` an | der Wert steht doppelt (`nosniff, nosniff`); mancher Browser liest das als unbekannt |

Gemessen sind die erste Zeile (Caddy `header_down`, ersetzt) und die zweite (`header_down -Field`, entfernt). Die letzten zwei Zeilen folgen daraus, wie ein Browser einen doppelt gesendeten Header behandelt; für sie wurde kein bestimmter Proxy gemessen. Setzt der Proxy von sich aus Header für jeden Host, schalte das für diesen Host ab. Bei HSTS setze
`TESSERARR_HSTS_MAX_AGE` hier und am Proxy keines. Muss ein Proxy wirklich für die Instanz sprechen (er beendet TLS, und
die Instanz sieht kein https), trag ihn in `TESSERARR_TRUSTED_PROXIES` ein, statt HSTS dort zu setzen.

Die Header einer Seite machen mit den Cookies zusammen etwa 2 KiB aus, unter den 4 KiB Puffer, mit dem ein nginx in der
Standardeinstellung sie liest. Antwortet ein Proxy mit `502` und „upstream sent too big header“ im Protokoll, erhöh
seinen Puffer (nginx `proxy_buffer_size` und `proxy_buffers`), statt einen Header zu entfernen.

## So prüfst du es

```sh
curl -sI https://tesserarr.example.org/login
```

Führe es einmal direkt an der Instanz aus (`http://<container>:8080/login`) und einmal über den Proxy. Beide Antworten
tragen dieselben Sicherheits-Header, jeden genau einmal, mit denselben Werten. Ein Unterschied kommt vom Proxy; steht eine
Zeile doppelt, hängt der Proxy eigene an. Bei der Richtlinie einer Seite achte auf `script-src 'self'` und
`frame-ancestors 'none'`, ohne `unsafe-inline` und `unsafe-eval` nach `script-src`. Im Browser zeigt die Konsole eine
Zeile `Refused to ...`, wenn eine Richtlinie verletzt wird, und die Entwicklerwerkzeuge listen die Header jeder Antwort.

Eine neue Quelle für ein Skript, ein Bild oder eine Verbindung wird nicht am Proxy ergänzt, sondern im Code an einer
benannten Stelle: der Tabelle in `app/Http/Security/SecurityHeaders.php`, zusammen mit dem festgehaltenen Text in
`tests/Feature/Security/SecurityHeadersTest.php`. Der Test schlägt fehl, bis beides übereinstimmt.

## Prüfe es

```bash
curl -sI https://media.example.org/login
```

```text
HTTP/2 200
content-security-policy: default-src 'none'; script-src 'self'; ...
x-content-type-options: nosniff
x-frame-options: DENY
referrer-policy: same-origin
```
