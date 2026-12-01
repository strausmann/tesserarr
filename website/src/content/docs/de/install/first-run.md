---
title: Ersteinrichtung
description: Mit dem einmaligen Einrichtungscode der erste Betreiber werden.
---

Eine neue Instanz hat kein Konto. Bis sie einen Betreiber hat, ist ihre Startseite die **Einrichtungsseite**, und nur
wer den einmaligen **Einrichtungscode** hat, kann der erste Betreiber werden.

1. Starte die Instanz (`web`, `worker`, `scheduler`). Der Web-Container schreibt den Code bei jedem Start einmal in sein
   Log:

   ```text
   First run: no operator yet. Setup code (valid 24 hours, once): <43 Zeichen>
   ```

   Oder lass dir jederzeit einen neuen geben: `docker compose exec web artisan tesserarr:setup-code`. Ein neuer Code macht
   jeden älteren ungültig.
2. Öffne die Instanz im Browser. Gib den Code ein und wähle **Weiter**.
3. Wähle einen Benutzernamen und einen Passkey (empfohlen) oder ein Passwort. Du bist als Betreiber angemeldet.

Der Code besteht aus 32 Zufallsbytes; gespeichert wird nur sein SHA-256. Er gilt 24 Stunden und einmal. Erlaubt sind
fünf Versuche je Minute und Adresse und 20 je Stunde insgesamt.

Sobald es einen Betreiber gibt, antwortet die Einrichtungsseite mit 404, offene Codes werden widerrufen und der Start
schreibt keinen Code mehr. Sind alle Betreiber gesperrt, öffnet sich die Ersteinrichtung wieder: Sperre mit Bedacht.
