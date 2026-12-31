---
title: Verschlüsselung
description: Hinterlege deinen öffentlichen PGP-Schlüssel, damit dich Mails der Instanz verschlüsselt erreichen.
---

Unter **Mein Konto → Verschlüsselung** kannst du deinen **öffentlichen PGP-Schlüssel** hinterlegen. Mails der Instanz an
dich (ein Wiederherstellungslink, der Link zur Bestätigung deiner Adresse) werden dann als PGP/MIME verschlüsselt: Dein
Mailprogramm entschlüsselt sie mit deinem privaten Schlüssel, und unterwegs kann niemand den Link lesen.

1. Exportiere deinen öffentlichen Schlüssel im ASCII-Format, aus deinem Mailprogramm oder mit
   `gpg --armor --export du@example.org`.
2. Füge den ganzen Block ein, von `-----BEGIN PGP PUBLIC KEY BLOCK-----` bis zur Schlusszeile, und speichere.
3. Die Seite zeigt den **Fingerabdruck** des Schlüssels in Vierergruppen. Vergleiche ihn mit dem Fingerabdruck in deinem
   Mailprogramm.

Angenommen wird nur ein Schlüssel, der verschlüsseln kann: genau einer, mit Verschlüsselungs-Unterschlüssel, nicht
abgelaufen und nicht widerrufen. Füge nie einen privaten Schlüssel ein; die Seite lehnt ihn ab.

Der Schlüssel enthält deine Adresse, deshalb wird er verschlüsselt gespeichert und nie wieder angezeigt; ersetze ihn,
indem du einen neuen einfügst, oder entferne ihn. Ohne Schlüssel entscheidet der Betreiber, ob Mails unverschlüsselt
oder gar nicht an dich gehen. Bei „gar nicht“ hinterlegst du zuerst den Schlüssel (dafür braucht es einen Passkey oder
eine Authenticator-App) und dann deine Adresse.
