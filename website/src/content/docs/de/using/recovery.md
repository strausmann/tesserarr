---
title: Wiederherstellungscodes
description: Wieder hineinkommen, wenn Handy oder Passkey weg sind.
---

## Deine Codes

- Wenn du deinen ersten zweiten Faktor einrichtest (einen Passkey oder die Authenticator-App), erzeugt Tesserarr **zehn
  Wiederherstellungscodes** und zeigt sie **einmal**. Kopiere sie oder lade sie als Textdatei und bewahre sie getrennt von
  Handy und Passkeys auf: auf Papier oder im Passwortmanager.
- *Mein Konto → Wiederherstellungscodes* zeigt, wie viele übrig sind, nie einen Code. **Neue Codes erzeugen** (mit
  frischem Passkey oder App-Code) macht alle bisherigen ungültig und zeigt die neuen einmal.
- Meldet die Seite, dass sich die neuen Codes nicht laden ließen, sind die bisherigen schon ungültig. Wähle **Erneut
  versuchen**; lassen sich die Codes nicht mehr anzeigen, erzeuge neue.

## Einen Code benutzen

Im zweiten Schritt der Anmeldung, oder wenn Tesserarr nach deinem zweiten Faktor fragt, wählst du
**Wiederherstellungscode verwenden** und gibst einen Code ein. Groß- und Kleinschreibung, Leerzeichen und der Bindestrich
spielen keine Rolle. Jeder Code gilt einmal; der Betreiber sieht im Protokoll, dass einer benutzt wurde. Erzeuge neue,
wenn nur noch wenige übrig sind.

## Alles verloren?

Frag einen Betreiber. Er entfernt den verlorenen Faktor und gibt dir eine **Wiederherstellungs-Einladung**: einen Link,
der deinem Konto einen neuen Anmeldeweg hinzufügt. Freigaben und Verlauf bleiben.

## Was wann endet

- Entfernt der Betreiber einen Faktor, bist du sofort überall abgemeldet. Ein Wiederherstellungslink ohne entfernten
  Faktor ändert nichts, bis er eingelöst wird.
- Wird der Wiederherstellungslink eingelöst, bist du überall abgemeldet, „Angemeldet bleiben“ endet und deine
  API-Token sowie die von dir ausgestellten Einladungen sind widerrufen, und ein Adresswechsel, der noch auf seinen Link
  wartet, verfällt.
- Ein neues Passwort meldet deine anderen Sitzungen ab; die, in der du es änderst, bleibt, deine API-Token auch. Ein
  Adresswechsel, der noch auf seinen Link wartet, verfällt, und eine Anmeldung anderswo, die noch nach dem zweiten
  Faktor fragt, beginnt von vorn.
- Eine Sperre meldet dich überall ab und verwirft einen Adresswechsel, der noch auf seinen Link wartet; Entsperren bringt
  nichts davon zurück.
