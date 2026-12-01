---
title: Ersteinrichtung
description: Mit dem einmaligen Einrichtungscode der erste Betreiber werden.
---

Eine neue Instanz hat kein Konto. Bis sie einen Betreiber hat, ist ihre Startseite die **Einrichtungsseite**, und nur
wer den einmaligen **Einrichtungscode** hat, kann der erste Betreiber werden.

1. Starte die Instanz (`web`, `worker`, `scheduler`). Der Web-Container schreibt den Code beim Start in sein Log, wenn
   kein gültiger Code existiert (ein Neustart behält einen gültigen Code und vermerkt nur, bis wann er gilt):

   ```text
   First run: no operator yet. Setup code (valid 24 hours, once): <43 Zeichen>
   ```

   Oder lass dir jederzeit einen neuen geben: `docker compose exec web artisan tesserarr:setup-code`. Ein neuer Code macht
   jeden älteren ungültig.
2. Öffne die Instanz im Browser. Gib den Code ein und wähle **Weiter**.
3. Wähle einen Benutzernamen und einen Passkey (empfohlen) oder ein Passwort. Du bist als Betreiber angemeldet.

Der Code besteht aus 32 Zufallsbytes; gespeichert wird nur sein SHA-256. Er gilt 24 Stunden und einmal. Erlaubt sind
fünf Versuche je Minute und Adresse und 20 je Stunde insgesamt.

Sobald es den ersten Betreiber gibt, angelegt von der Einrichtung oder per `artisan`, ist die Ersteinrichtung dauerhaft
geschlossen: Die Einrichtungsseite
antwortet mit 404, offene Codes werden widerrufen, und weder der Start noch `tesserarr:setup-code` schreiben noch einen
Code, auch wenn später alle Betreiber gesperrt sind. Der Weg zurück führt über `artisan`: `tesserarr:user:unlock`, `tesserarr:invite:recovery` oder eine neue Einladung und
`tesserarr:role:assign`.
