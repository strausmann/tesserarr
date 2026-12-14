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
und speichert nur das Zugriffstoken des Servers mit dieser Kennung, verschlüsselt, und nur wenn plex.tv die eingetragene
Adresse selbst für diesen Server aufführt. Das Kontotoken dient dieser einen Anfrage an
plex.tv und wird dann verworfen: Es steht in keiner Antwort, keinem Log, keinem Audit-Eintrag und keiner Sitzung. Ist der Server
an der Adresse keiner der Server deines Kontos (falsche oder fremde Adresse), wird nichts gespeichert, und die Anmeldung sagt es.
Sie läuft nur gegen eine `https`-Adresse; ein Token kannst du stattdessen einfügen.

**Adressen:** Die Adresse darf absichtlich privat sein (deine Dienste laufen im eigenen Netz). Wer Verbindungen verwalten darf, kann Tesserarr daher jeden erreichbaren Host prüfen lassen; siehe [Verbindungen](/tesserarr/de/admin/connections/#wer-dein-netz-abtasten-kann).

**Welche Adressen gehen:** Die Adresse muss eine sein, die plex.tv für deinen Server aufführt (lokale oder entfernte Adresse, eine eigene Server-Zugriffs-URL oder der `plex.direct`-Name). Eine Adresse, die plex.tv für den Server nicht aufführt, wird abgelehnt, auch wenn ein Host dort die öffentliche Kennung des Servers durchreicht; ein Spiegel an einer frei gewählten Adresse bekommt also kein Token. Die Liste pflegt der Besitzer des Plex-Kontos, nicht wer die Verbindung in Tesserarr bearbeitet. Eine Relay-Adresse von plex.tv wird nicht akzeptiert. Nur ein Host auf dem Netzwerkweg zu einer aufgeführten Adresse (etwa bei einer lokalen `http`-Adresse) könnte das Token noch sehen; nimm die `https`-Adresse.
