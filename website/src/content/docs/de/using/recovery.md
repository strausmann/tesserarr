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

Entfernt dein Link keinen Faktor und hat dein Konto noch einen, wähle beim Öffnen **einen neuen Passkey**. Nach einem
Passwort, oder nach einem Anmeldeanbieter, der nicht als zweiter Faktor zählt, verlangt Tesserarr den vorhandenen
Faktor oder einen Wiederherstellungscode. Dass du das weißt, bestätigst du mit einem Haken, bevor der Link verbraucht
wird.

Bist du angemeldet, aber am zweiten Faktor hängengeblieben? Öffne den Link trotzdem: Du kannst den Faktor eingeben
oder dich abmelden und die Einladung einlösen.

## Was ein Wiederherstellungslink mit deinen übrigen Anmeldewegen macht

Das Einlösen **legt jeden Anmeldeweg still**, den du nicht damit eingerichtet hast: deine übrigen Passkeys als
Anmeldung, deine verknüpften Anmeldungen (OIDC, Plex, Portal) und dein altes Passwort. Nichts wird gelöscht.
Authenticator-App, Wiederherstellungscodes, Passkeys als zweiter Schritt, bestätigte Adresse und PGP-Schlüssel bleiben,
ebenso Freigaben, Rolle und Verlauf.

Hat dein Konto einen zweiten Faktor und weist der Link ihn nicht selbst nach (ein Passwort, oder ein Anbieter, der nicht
als Faktor zählt), bleiben die alten Wege, bis eine Anmeldung über den neuen Weg deinen Faktor bestanden hat. Ein
gestohlener Link ohne deinen Faktor legt so nichts still. Ein über den Link gesetztes Passwort ersetzt dein altes trotzdem.

Wird ein Wiederherstellungslink eingelöst, bekommt deine bestätigte Adresse eine Mail: wann, welcher neue Anmeldeweg,
und was zu tun ist, wenn du es nicht warst (sofort dem Betreiber Bescheid sagen). Sie geht an die Adresse und den
PGP-Schlüssel, die du vorher hattest.

Solange der neue Weg wartet, bietet *Mein Konto* eine Antwort, mit deinem Passkey oder der Authenticator-App
bestätigt. **Das war ich nicht** entfernt das neue Passwort oder die neue Verknüpfung, meldet alle anderen Sitzungen ab,
entzieht die API-Zugänge und wird protokolliert; es wird abgelehnt, wenn das Konto danach keinen Anmeldeweg mehr hätte.
Deine bestätigte Adresse bekommt eine Mail, dass der neue Weg verworfen wurde.

Hat jemand anderes einen eigenen Anmeldeweg und einen zweiten Faktor an deinem Konto, kann er **Das war ich nicht**
gegen deine Wiederherstellung verwenden, auch beim nächsten Link wieder. Ein neuer Link bringt dich nur zurück, wenn du
darüber einen **neuen Passkey** einrichtest oder wenn dein Betreiber **zuerst die zweiten Faktoren zurücksetzt** und
dann den Link schickt. Auf der Betreiberseite deines Kontos steht, wann eine Wiederherstellung verworfen wurde.

Solange eine Wiederherstellung wartet, lassen sich deine Adresse und dein PGP-Schlüssel nicht ändern oder entfernen,
damit diese Mails dich erreichen.

War die Wiederherstellung von dir,
gibt es nichts zu drücken: Melde dich mit dem neuen Weg an und bestätige deinen zweiten Faktor, dann werden die alten
Wege stillgelegt. Bis dahin kannst du deinen letzten zweiten Faktor nicht entfernen.

Ein Link, dessen Anmeldung danach abgelehnt würde, wird nicht verbraucht: etwa bei einem Anbieter, der einen eigenen
zweiten Faktor verlangt, den das Konto nicht hat, oder bei einer abgeschalteten Anmeldeart. Öffne den Link sofort erneut und
wähle einen anderen Weg.

Unter *Mein Konto* führt **Das Konto wurde wiederhergestellt** auf, was stillgelegt ist. Wähle **Wieder erlauben** für
Bekanntes und **Entfernen** für den Rest, beides mit frischer Bestätigung (ohne zweiten Faktor: das neue Passwort oder
eine frische Anmeldung beim Anbieter). Entfernen löscht auch die Sperre: Ist das automatische Verknüpfen an, kann
dasselbe Konto beim Anbieter wieder verknüpft werden. Stillgelegt lassen verhindert das. Prüfe dort auch Passkeys, App, Adresse und PGP-Schlüssel. **Durchgesehen**
schließt den Hinweis, sobald nichts mehr stillgelegt ist.
