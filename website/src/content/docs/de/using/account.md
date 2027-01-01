---
title: Dein Konto
description: Passkeys, der zweite Faktor, Wiederherstellungscodes und deine eigenen API-Token.
---

- **Passkeys.** Ein Passkey mit Benutzerbestätigung zählt allein schon als zwei Faktoren.
  Ein Konto hat höchstens 20 gültige Passkeys.
- **Zweiter Faktor.** Einen Passkey oder eine Authenticator-App (TOTP) kannst du jederzeit hinzufügen, und du musst es,
  wenn der Betreiber es verlangt. Hat dein Konto einen, fragt Tesserarr bei jeder Anmeldung danach, außer du hast dich
  mit einem Passkey oder über einen Anbieter angemeldet, dem der Betreiber dafür vertraut.
- **Authenticator-App.** *Neu einrichten* ersetzt sie, sobald der erste Code der neuen bestätigt ist; bis dahin gilt
  die alte weiter. *Entfernen* geht nicht, solange sie dein letzter zweiter Faktor ist und dein Konto einen braucht.
  Jede Einrichtung zeigt einen neuen Schlüssel: Schließt du sie vor der Code-Eingabe, beginne neu und entferne den
  unbenutzten Eintrag aus deiner App. Eine begonnene Einrichtung verfällt auch mit einem neuen Passwort, einer Sperre,
  einer Wiederherstellung oder einem Faktor-Reset.
- **Wiederherstellungscodes.** Zehn Codes, entstehen mit deinem ersten zweiten Faktor, einmal angezeigt, jeder einmal
  gültig. Ein neuer Satz macht den alten ungültig; siehe [Wiederherstellungscodes](/tesserarr/de/using/recovery/).
- **Sicherheitsänderungen** (ein neuer Passkey, ein neuer Faktor) brauchen eine frische Bestätigung per Passkey oder TOTP,
  nicht nur das Passwort.
- **API-Token** für eigene Skripte oder Arr-Dienste: Jedes Token trägt nur die Rechte, die du auswählst, nie mehr, als du
  selbst hast, und lässt sich jederzeit widerrufen.
- **E-Mail-Adresse.** Freiwillig, unter *Mein Konto*. Sie gilt, sobald du den Link öffnest, der an sie geht (60 Minuten
  gültig); bis dahin meldest du dich mit deinem Benutzernamen an. Hat ein Anmeldeanbieter Tesserarr deine Adresse
  genannt, bietet die Seite sie an. Eine bestätigte Adresse zu ändern kommt mit der Bestätigung per zweitem Faktor.
- **Deine Aktivität.** *Mein Konto* zeigt, was du getan hast und was an deinem Konto geändert wurde.

**Stand:** Die Kontoseite kommt mit 0.1.0.
