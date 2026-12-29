---
title: Plex
description: Einen Plex Media Server anbinden, um seine Bibliotheken zu lesen.
---

Eine Plex-Verbindung liest die Bibliotheken eines Plex Media Servers; du kannst mehrere Server anlegen. Plex ist
freiwillig: Tesserarr arbeitet auf den Ordnern deiner Medienfreigaben, mit oder ohne Plex. Die Anmeldung mit einem
Plex-Konto ist ein eigener [Anmeldeweg](/tesserarr/de/admin/login-methods/).

**Stand:** Verfügbar seit 0.1.0; siehe [Verbindungen](/tesserarr/de/admin/connections/).

**Anmelden:** Die Anmeldung per PIN gibt Tesserarr ein Token für dein Plex-Konto, für eine einzige Anfrage an plex.tv. Tesserarr fragt den
Server an der Adresse, wer er ist (`/identity`, ohne Token), fragt plex.tv mit dem Kontotoken nach den Servern deines Kontos
und speichert nur das Zugriffstoken, das plex.tv für den Server mit dieser Kennung aufführt, verschlüsselt. Das passiert nur,
wenn der Server dein eigener ist (nicht einer, den ein anderes Konto mit dir teilt) und plex.tv die eingetragene Adresse selbst
für ihn aufführt. Das Kontotoken wird danach verworfen: Es steht in keiner Antwort, keinem Log, keinem Audit-Eintrag und keiner
Sitzung. Welche Art Token plex.tv für einen Server aufführt (auf den Server beschränkt oder nicht), entscheidet plex.tv; mehr
sagt diese Seite dazu nicht zu. Ist der Server an der Adresse keiner der Server deines Kontos (falsche oder fremde Adresse), wird
nichts gespeichert, und die Anmeldung sagt es; ein geteilter Server wird mit eigener Meldung abgelehnt (`server_not_owned`).
Sie läuft nur gegen eine `https`-Adresse; ein Token kannst du stattdessen einfügen.

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

**Welche Adressen gehen:** Nur Server, die dein angemeldetes Plex-Konto besitzt. Die Adresse muss eine sein, die plex.tv für diesen Server aufführt (lokale oder entfernte Adresse, eine eigene Server-Zugriffs-URL oder der `plex.direct`-Name); die Adresse eines IPv6-Hosts wird mit und ohne eckige Klammern verglichen. Eine Adresse, die plex.tv für den Server nicht aufführt, wird abgelehnt, auch wenn ein Host dort die öffentliche Kennung des Servers durchreicht; ein Spiegel an einer frei gewählten Adresse bekommt also kein Token. Bei deinem eigenen Server pflegt der Besitzer des Plex-Kontos die Liste, nicht wer die Verbindung in Tesserarr bearbeitet. Ein Server, den ein anderes Konto mit dir teilt, wird abgelehnt: Dessen Adressliste pflegt der Besitzer des anderen Kontos. Eine Relay-Adresse von plex.tv wird nicht akzeptiert.

**Zertifikat:** Die Verbindung zum Server wird gegen sein TLS-Zertifikat geprüft. Eine rohe IP-Adresse funktioniert deshalb nicht: Ein Plex-Server legt ein Zertifikat für seinen `*.plex.direct`-Namen vor. Nimm den `plex.direct`-Namen (lokal oder entfernt) oder deinen eigenen Hostnamen mit gültigem Zertifikat (eine eigene Server-Zugriffs-URL).

## Medienfreigaben aus deinen Bibliotheken

Die Bibliotheken einer Plex-Verbindung, die antwortet, lassen sich als Medienfreigaben übernehmen; die Ordner, wie Plex sie sieht, werden in die Ordner übersetzt, wie Tesserarr sie sieht ([Medienfreigaben](/tesserarr/de/admin/media-shares/#medienfreigaben-aus-plex-anlegen)). Tesserarr liest die Bibliotheken nur; es schreibt nichts nach Plex. Eine so angelegte Freigabe merkt sich die Verbindung und die Bibliothek, aus der sie stammt.

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:connection:test --kind plex
```

```text
Plex [plex] plex: ok, version 1.42.2, 42 ms
```

`unauthorized` heißt, dass das Token nicht mehr gilt: Melde dich erneut bei Plex an.
