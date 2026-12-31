---
title: Anmelden
description: Eine Einladung einlösen und sich mit Passkey, Passwort oder einem externen Anbieter anmelden.
---

Eine Einladung ist ein Link, der einmal und für begrenzte Zeit gilt (sieben Tage, wenn der Betreiber nichts anderes
gewählt hat). Sie legt dein Konto an; einen anderen Weg zu einem Konto gibt es nicht.

Der Betreiber entscheidet, welche Anmeldewege es gibt. Du kannst mehrere gleichzeitig haben, alle am selben Konto:

| Anmeldeweg | Braucht eine E-Mail-Adresse |
| --- | --- |
| Passkey | nein |
| Benutzername und Passwort | nein |
| OpenID Connect (zum Beispiel Authentik, Authelia, Keycloak, Entra ID) | die des Anbieters |
| Plex-Konto | die des Anbieters |
| Anmeldung durch einen Proxy vor Tesserarr (Forward-Auth) | nein, die Adresse des Proxys wird nur angezeigt |

Ein externer Anbieter meldet nur ein bestehendes Konto an. Ohne Einladung legt er nie eines an.

## Eine Einladung einlösen

1. Öffne den Link. Die Seite zeigt, wer dich einlädt und bis wann der Link gilt.
2. Wähle **Los geht’s**. Die Einladung ist jetzt zehn Minuten für dich reserviert; niemand sonst kann sie solange nutzen.
3. Wähle, wie du dich anmeldest:
   - **Passkey** (empfohlen): Wähle einen Benutzernamen und bestätige mit Fingerabdruck, Gesicht oder Geräte-PIN. Dein
     Konto hat dann gar kein Passwort.
   - **Mit Plex anmelden** (wenn der Betreiber es eingeschaltet hat): Bestätige die Anmeldung bei plex.tv. Dein Konto
     hängt an der Nummer deines Plex-Kontos; wenn du dich bei Plex umbenennst, ändert sich hier nichts.
     Gib nur einen Code frei, den du selbst gestartet hast: Wer den Code eines anderen freigibt, meldet ihn an.
   - **Mit deiner Portal-Anmeldung weiter** (wenn der Betreiber es eingeschaltet hat): Du bist beim Portal vor Tesserarr
     schon angemeldet; der Knopf nimmt die Einladung dorthin mit. Dein Konto hängt an der Kennung, die das Portal für dich
     sendet.
4. Du bist angemeldet.

Brauchst du länger als zehn Minuten, entsteht nichts: Öffne den Link noch einmal. So reservieren lässt sich ein Link
fünfmal.

## Anmelden

- **Mit Passkey anmelden** steht oben: Es braucht keinen Namen und zählt allein schon als zweiter Faktor.
- Oder gib deinen **Benutzernamen oder deine E-Mail** und dein Passwort ein. Die E-Mail funktioniert erst, wenn du sie
  auf deiner Kontoseite bestätigt hast; bis dahin nimm den Benutzernamen. Groß und klein zählt im Benutzernamen gleich.
- Eine fehlgeschlagene Anmeldung sagt nur, dass sie fehlgeschlagen ist, nie, ob es den Namen gibt. Nach fünf Versuchen
  in einer Minute für einen Namen von einer Adresse (20 je Stunde für einen Namen, 30 je Minute von einer Adresse)
  wartest du kurz.
- Dein Konto zählt außerdem selbst, egal ob du den Benutzernamen oder die E-Mail eintippst. Von einer Adresse werden
  fünf Versuche je Minute geprüft; danach scheitert auch das richtige Passwort, bis die Minute vorbei ist, und eine
  erfolgreiche Anmeldung beginnt diese Zählung neu. Nach 20 Fehlversuchen für dein Konto innerhalb einer Uhrzeitstunde,
  von beliebigen Adressen, pausiert die Anmeldung mit Passwort, bis die Stunde vorbei ist. Hat dein Konto eine
  bestätigte Adresse, bekommst du eine Mail, bis wann. Ein Passkey, falls du einen hast, funktioniert weiter.
- Hat dein Konto einen zweiten Faktor (Authenticator-App oder Passkey), fragt Tesserarr nach jeder anderen Art der
  Anmeldung danach, auch nach „Angemeldet bleiben“. Nimm den Passkey, den Code der App oder einen
  [Wiederherstellungscode](/tesserarr/de/using/recovery/). Nach einem Anbieter, dem der Betreiber für den zweiten
  Faktor vertraut, entfällt die Frage, außer dein Konto verwaltet die Instanz.
- Entfernst du einen Passkey oder die Authenticator-App, endet „Angemeldet bleiben“ auf deinen anderen Geräten. Der
  Browser, in dem du entfernst, behält seines.

Auf dem Handy öffnet **Mit Benutzername anmelden** das Passwortformular.

Hat der Betreiber OpenID-Connect-Anbieter eingerichtet, hat jeder seinen eigenen Knopf, **Mit … anmelden**, unter dem
Formular; die Einladungsseite zeigt dieselben Knöpfe, um eine Einladung über diesen Anbieter einzulösen. Ohne Konto und
ohne Einladung sagt die Anmeldung nur, dass es noch kein Konto gibt. Hat dein Konto kein Passwort und noch keinen zweiten
Faktor, richtest du ihn direkt nach so einer Anmeldung ein: Die Bestätigung bietet fünf Minuten lang **Mit dieser
Anmeldung bestätigen** an.

## Passkeys und die Adresse der Instanz

Ein Passkey gehört zu einer Adresse (dem Host, den der Betreiber eingestellt hat). Unter einer anderen, zum Beispiel
über die IP-Adresse, lehnt der Browser ab, und die Seite nennt dir die Adresse, auf der Passkeys funktionieren.

## Eine Sicherheitsänderung bestätigen

Einen Passkey hinzufügen oder entfernen, das Passwort, die bestätigte E-Mail-Adresse oder den PGP-Schlüssel ändern, die
Authenticator-App einrichten oder entfernen und ein API-Token ausstellen fragen jeweils nach einer frischen Bestätigung:
**Mit Passkey bestätigen** oder ein Code aus der Authenticator-App. Sie gilt für diese eine Änderung und fünf Minuten.
Nur ein Konto, das weder Passkey noch Authenticator-App hat, bestätigt mit dem Passwort, und nur, um das erste davon
einzurichten. Solange es auch keine bestätigte Adresse hat, hinterlegt es so außerdem seinen ersten PGP-Schlüssel.

Wird eine Passkey-Registrierung im letzten Schritt abgelehnt (etwa wegen eines zu langen Namens), endet die bestätigte
Änderung: Für den nächsten Versuch bestätigst du erneut.

Wird das Passwortformular abgelehnt (etwa wegen eines falschen aktuellen Passworts), bleibt die Bestätigung für den
korrigierten Versuch erhalten; andere Änderungen verbrauchen sie mit dem Versuch. Ein mit Passkey angelegtes Konto setzt sein erstes Passwort in den Sicherheitseinstellungen: Die
Bestätigung ersetzt dabei das aktuelle Passwort. Codes aus der Authenticator-App, das Passwort im Bestätigungsdialog und das
aktuelle Passwort im Passwortformular teilen sich eine Grenze von 5 je Minute und 20 je Stunde; das Erreichen der
Stundengrenze wird protokolliert.
