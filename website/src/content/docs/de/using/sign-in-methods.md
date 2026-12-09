---
title: Anmeldewege
description: Mehrere Anmeldewege verbinden, einen wieder lösen, und warum immer einer bleibt.
---

Du kannst dich auf mehreren Wegen anmelden: mit einem Passkey, einem Passwort, einem oder mehreren OIDC-Anbietern,
Plex oder dem Portal deines Betreibers. Alle führen in dasselbe Konto. Du verwaltest sie unter *Mein Konto*, bei
*Verbundene Anmeldewege*.

## Einen weiteren Weg verbinden

1. Öffne *Mein Konto* und wähle *Mit … verbinden* für den gewünschten Weg. Jeder Anbieter, den dein Betreiber
   eingeschaltet hat, steht einmal in der Liste.
2. Tesserarr fragt nach einem Passkey oder einem Code aus deiner Authenticator-App. Dieser Nachweis gilt nur für diese
   Änderung.
3. Du gehst zum Anbieter und meldest dich dort an. Wenn du zurückkommst, ist der Weg verbunden. Niemand wird ein
   zweites Mal angemeldet; du bleibst in deiner laufenden Sitzung.

Für den Nachweis brauchst du einen Passkey oder eine Authenticator-App. Hast du keines von beiden, richte zuerst eines
ein. Ein Konto, das nur mit einem Passkey begonnen hat, kann so später einen Anbieter dazunehmen.

- **Mehrere Anbieter.** Du kannst mehr als einen OIDC-Anbieter verbinden, zum Beispiel einen für zu Hause und einen für
  die Arbeit. Jeder Anbieter lässt sich pro Konto einmal verbinden.
- **Ein Weg, der jemand anderem gehört.** Ist das Konto beim Anbieter schon mit einem anderen Tesserarr-Konto
  verbunden, wird die Verbindung abgelehnt. Die Meldung sagt nicht, wessen Konto es ist.
- **Lass dir Zeit, aber nicht zu viel.** Der Schritt von *Mit … verbinden* bis zu deiner Rückkehr gilt fünf Minuten.
  Danach fängst du neu an.

## Einen Weg lösen

Öffne den Weg in der Liste und wähle *Anmeldeweg lösen*. Tesserarr fragt erneut nach dem Nachweis. Dein Konto, deine
Freigaben und dein Protokoll bleiben; du verlierst nur diesen Zugang.

## Ein Weg bleibt immer

Tesserarr lehnt ab, deinen letzten Anmeldeweg zu entfernen: weder einen gelösten Anbieter noch den letzten Passkey, den
du löschst. Ist es dein einziger Weg, sagt die Seite das, und die Schaltfläche bleibt aus. Verbinde zuerst einen
anderen Weg.

## Was das Protokoll zeigt

*Mein Konto* listet jede Verbindung und jedes Lösen als `identity.linked` und `identity.unlinked`, mit der Art des
Wegs und dem Anbieter. Die Kennung, die dein Anbieter für dich nutzt, steht nicht vollständig im Protokoll.
