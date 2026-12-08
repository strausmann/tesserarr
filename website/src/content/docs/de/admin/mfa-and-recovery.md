---
title: MFA und Wiederherstellung
description: Einen zweiten Faktor verlangen und jemanden wieder hereinlassen, der seinen verloren hat.
---

## Wer einen zweiten Faktor braucht

- **Jedes Konto mit einem Verwaltungsrecht, immer.** Das ist jedes Recht außer dem Katalog-Lesen (`catalog.browse`) und
  den eigenen API-Token (`tokens.manage_own`). Die eingebaute Rolle *Betreiber* hat alle; eine eigene Rolle mit nur einem
  davon, etwa `audit.view`, zählt genauso. Die Regel lässt sich nicht abschalten.
- **Alle**, wenn du unter *Einstellungen → Anmeldung* den Schalter *Zweiter Faktor für alle Pflicht* einschaltest. Die
  Änderung landet im [Protokoll](/tesserarr/de/admin/audit-log/).

## Was als zweiter Faktor zählt

- Eine Anmeldung mit **Passkey** und Benutzerbestätigung zählt allein.
- Eine Anmeldung mit **Passwort** zählt, sobald das Konto in derselben Sitzung seinen Passkey, seine Authenticator-App
  (TOTP) oder einen Wiederherstellungscode nachgewiesen hat.
- Eine **vorgelagerte Anmeldung** (OIDC, Plex, Kopfzeile) folgt der Vertrauenseinstellung des Anmeldewegs: eigenen Faktor
  verlangen (Vorgabe), der vorgelagerten Anmeldung vertrauen oder (nur OIDC) vertrauen, wenn das ID-Token dieser Anmeldung
  einen zweiten Faktor belegt.
- Die ersten Anmeldungen über eine OIDC-Identität aus der [automatischen Zuordnung](/tesserarr/de/admin/login-methods/#automatische-zuordnung-über-die-bestätigte-adresse)
  zählen nur mit dem eigenen Faktor des Kontos, bis er einmal nachgewiesen wurde.
- Eine Anmeldung über „Angemeldet bleiben“ beginnt ohne zweiten Faktor: Ein Konto, das einen braucht, wird erneut gefragt.

## Die Tür

Ein Konto, das einen zweiten Faktor braucht und in seiner Sitzung keinen hat, erreicht keine Seite und keine Anfrage der
Oberfläche:

- Ohne jeden Faktor landet es bei *Zweiten Faktor einrichten*: Passkey oder Authenticator-App, bestätigt mit dem Passwort
  (die einzige Änderung, die das Passwort allein bestätigen darf).
- Ein Konto ohne Passwort (nur OIDC) bestätigt diese Einrichtung stattdessen mit seiner frischen OIDC-Anmeldung, einmal,
  innerhalb von fünf Minuten ([Konten ohne Passwort](/tesserarr/de/admin/login-methods/#konten-ohne-passwort)).
- Mit Faktor landet es bei *Zweiter Faktor*: ein Passkey des Kontos, der Code der App oder ein Wiederherstellungscode.

Anfragen an die Oberflächen-API antworten mit `403` und `{"error": "mfa_required", "next": "enroll"}` (oder
`"challenge"`). Abmelden geht immer. Ein Konto, das einen zweiten Faktor braucht, kann seinen letzten nicht selbst
entfernen; es richtet zuerst den anderen ein.

## Wiederherstellungscodes

- Zehn je Konto, in der Form `xxxxx-xxxxx`, entstehen mit dem ersten zweiten Faktor und werden **einmal** angezeigt.
  *Neue Codes erzeugen* unter *Mein Konto* (mit frischem zweiten Faktor) macht die alten ungültig.
- Gespeichert als Hash mit Schlüssel (HMAC-SHA256, Schlüssel aus `APP_KEY` abgeleitet), nie im Klartext. Ein über
  `APP_PREVIOUS_KEYS` gewechselter Schlüssel lässt sie gültig; **ein neuer `APP_KEY` ohne ihn macht alle
  Wiederherstellungscodes unbrauchbar**.
- Jeder Code gilt einmal, anstelle des zweiten Faktors, bei der Anmeldung oder an der Tür. Jede Benutzung landet im
  Protokoll.
- Sie gehen mit dem letzten zweiten Faktor des Kontos.

## Wenn jemand sein Gerät verloren hat

Auf der Detailseite des Nutzers unter *Zweiter Faktor (MFA)*: **Faktor entfernen und Wiederherstellungs-Einladung
ausstellen**. Du wählst die Authenticator-App, einen Passkey oder alle. In einem Schritt:

1. der Faktor wird entfernt,
2. eine [Wiederherstellungs-Einladung](/tesserarr/de/admin/invitations/) für das Konto entsteht (einmal angezeigt, auf
   Wunsch per Mail),
3. das Konto wird überall abgemeldet, „Angemeldet bleiben“ endet,
4. seine Wiederherstellungscodes gehen mit dem letzten zweiten Faktor,
5. das Zurücksetzen landet als `user.factor_reset` im Protokoll, mit Faktor und Einladung.

Nie das eine ohne das andere: Ein Faktor geht nur zusammen mit einer Wiederherstellungs-Einladung. Du brauchst
`users.manage`, `invitations.create` und jedes Recht, das das Konto hat; ein abgelehntes Zurücksetzen wird als abgelehnt
protokolliert und ändert nichts. Deine eigenen Faktoren änderst du unter *Mein Konto*.

## Im Protokoll

`user.totp_setup`, `user.totp_enable`, `user.totp_remove`, `user.passkey_add`, `user.passkey_rename`,
`user.passkey_remove`, `user.recovery_codes`, `user.recovery_code_use`, `user.factor_reset`. Kein Eintrag enthält einen
Code, ein Geheimnis oder den Namen eines Passkeys.
