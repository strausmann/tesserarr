---
title: Plex
description: Einen Plex Media Server anbinden, um seine Bibliotheken zu lesen.
---

Eine Plex-Verbindung liest die Bibliotheken eines Plex Media Servers; du kannst mehrere Server anlegen. Plex ist
freiwillig: Tesserarr arbeitet auf den Ordnern deiner Medienfreigaben, mit oder ohne Plex. Die Anmeldung mit einem
Plex-Konto ist ein eigener [Anmeldeweg](/tesserarr/de/admin/login-methods/).

**Stand:** Verfügbar seit 0.1.0; siehe [Verbindungen](/tesserarr/de/admin/connections/).

**Anmelden:** Die Anmeldung per PIN gibt Tesserarr ein Token für dein ganzes Plex-Konto. Tesserarr behält es nicht. Es fragt den
Server an der Adresse, wer er ist (`/identity`, ohne Token), fragt plex.tv mit dem Kontotoken nach den Servern deines Kontos
und speichert nur das Zugriffstoken des Servers mit dieser Kennung, verschlüsselt. Das Kontotoken dient dieser einen Anfrage an
plex.tv und wird dann verworfen: Es steht in keiner Antwort, keinem Log, keinem Audit-Eintrag und keiner Sitzung. Ist der Server
an der Adresse keiner der Server deines Kontos (falsche oder fremde Adresse), wird nichts gespeichert, und die Anmeldung sagt es.
Sie läuft nur gegen eine `https`-Adresse; ein Token kannst du stattdessen einfügen.

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

**Bekannte Einschränkung:** Der Abgleich über `/identity` zeigt Tesserarr, welcher Server antwortet, nicht dass der Host der echte ist: Die Kennung ist öffentlich, und ein Spiegel vor einem Server kann sie durchreichen. Wer Verbindungen verwalten darf, einen frischen zweiten Faktor hat und einen solchen Host an die Adresse setzen kann, könnte nach deiner PIN-Freigabe das Token dieses einen Servers erhalten; das Kontotoken ist nie betroffen. Trage nur Adressen ein, die du selbst kontrollierst. Verfolgt in [#241](https://github.com/strausmann/tesserarr/issues/241).
