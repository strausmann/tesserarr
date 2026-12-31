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

**Ein Code lässt dich hinein, ersetzt aber nicht, was du verloren hast.** Ist dein einziger Passkey oder deine
Authenticator-App weg, kannst du keinen neuen Faktor anlegen und keine neuen Codes erzeugen: Diese Änderungen verlangen
den verlorenen Faktor. Jede weitere Anmeldung kostet einen Code. Bitte einen Betreiber um das Zurücksetzen, **bevor
die Codes ausgehen**.

## Einen Faktor oder alles verloren?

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

## Was nach einem Wiederherstellungslink bleibt

Ein Wiederherstellungslink entfernt nichts, womit du dich anmeldest oder worüber du erreicht wirst:

- deine Passkeys und die Authenticator-App,
- deine Wiederherstellungscodes,
- deine verknüpften Anmeldungen (OIDC, Plex, Portal),
- dein Passwort, wenn du mit dem Link kein neues setzt,
- deine bestätigte E-Mail-Adresse,
- deinen hinterlegten PGP-Schlüssel,
- deine Freigaben, deine Rolle und deinen Verlauf.

Wer dein Konto hatte, kann eines davon hinzugefügt haben oder kennen. *Mein Konto* zeigt nach der Wiederherstellung den
Hinweis **Das Konto wurde wiederhergestellt** mit allem, was dein Konto hat und was du nicht bei der Wiederherstellung
oder seither aus einer Anmeldung mit dem neu Eingerichteten angelegt hast: seit wann und, wo erfasst, wann zuletzt
benutzt. Dazu gehören auch danach erzeugte API-Token. Entferne oder ändere, was du nicht kennst (auch Passwort und
Wiederherstellungscodes), oder wähle **Alle kenne ich**. Der Hinweis bleibt, bis eines von beidem geschehen ist. Der
Betreiber sieht beim Erzeugen des Links, wie viele solche Einträge dein Konto hat.

Antworten kannst nur du: Melde dich mit genau dem an, was du bei der Wiederherstellung eingerichtet hast (neues
Passwort, Passkey oder verknüpfte Anmeldung), und bestätige mit einem Passkey oder einer Authenticator-App, die damals
oder seither eingerichtet wurde. Ohne zweiten Faktor bestätigt das neue Passwort. Ein anderer Weg, auch ein anderes
Konto beim selben Anbieter, oder „Angemeldet bleiben“ kann nicht antworten. Solange der Hinweis offen ist, kann eine
solche Anmeldung nichts ersetzen oder entfernen (Anmeldewege, Wiederherstellungscodes, Adresse, PGP-Schlüssel,
API-Token). Was dein Konto noch nicht hat, etwa einen verlangten zweiten Faktor, kann sie einrichten; das steht dann in
der Liste. Ist das neu Eingerichtete weg, bitte den Betreiber um einen neuen Wiederherstellungslink. Dein altes Passwort
kannst du entfernen, solange du einen anderen Anmeldeweg hast.

Entfernt dein Link keinen Faktor und hat dein Konto noch einen, wähle beim Öffnen **einen neuen Passkey**. Nach einem
Passwort, oder nach einem Anmeldeanbieter, der nicht als zweiter Faktor zählt, verlangt Tesserarr den vorhandenen
Faktor oder einen Wiederherstellungscode. Dass du das weißt, bestätigst du mit einem Haken, bevor der Link verbraucht
wird.

Bist du angemeldet, aber am zweiten Faktor hängengeblieben? Öffne den Link trotzdem: Du kannst den Faktor eingeben
oder dich abmelden und die Einladung einlösen.
