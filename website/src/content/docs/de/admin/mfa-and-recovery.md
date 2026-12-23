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

## Wann ein alter Schlüssel aus `APP_PREVIOUS_KEYS` darf

Ein Wechsel von `APP_KEY` ist nur sanft, solange der alte Schlüssel in `APP_PREVIOUS_KEYS` bleibt. Tesserarr liest mit dem
neuen und dann mit jedem alten Schlüssel und schreibt immer mit dem neuen. Manche Werte **wandern nicht von selbst**:

| Was | Warum es unter dem alten Schlüssel bleibt | Wann es unter dem neuen liegt |
| --- | --- | --- |
| Wiederherstellungscodes | Gespeichert als Hash mit Schlüssel; der Code selbst ist nach der Anzeige unbekannt, niemand kann ihn neu verschlüsseln | Das Konto erzeugt neue Codes (*Neue Codes erzeugen* unter *Mein Konto*) |
| Authenticator-App (TOTP) | Das Geheimnis liegt verschlüsselt | Das Konto richtet die App neu ein (neues Geheimnis) oder entfernt sie |
| Client-Geheimnis eines OIDC-Anbieters, API-Schlüssel einer Verbindung | Liegt verschlüsselt | Du speicherst Anbieter oder Verbindung noch einmal mit ausgefülltem Geheimnisfeld |

**Es gibt keinen Befehl, der das neu verschlüsselt.** `tesserarr:pii:rotate` behandelt nur die Schlüssel der
personenbezogenen Daten (`TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY`), nicht `APP_KEY`.

**Der alte Schlüssel darf erst aus `APP_PREVIOUS_KEYS`, wenn nichts mehr an ihm hängt:** Jedes Konto mit zweitem Faktor
hat neue Wiederherstellungscodes erzeugt und, wenn es eine Authenticator-App nutzt, sie nach dem Wechsel neu
eingerichtet; die Anbieter-Geheimnisse und Verbindungsschlüssel sind neu gespeichert. Früher entfernt, werden die
Wiederherstellungscodes dieser Konten unbrauchbar und ihre App-Geheimnisse unlesbar; ein solches Konto braucht dann
einen Betreiber, der den [Faktor zurücksetzt](#wenn-jemand-sein-gerät-verloren-hat).

**Prüfen.** Es gibt keinen Bericht, aber die Tabellen tragen die Daten. `<t>` ist der Zeitpunkt, ab dem du den neuen
Schlüssel nutzt, plus ein Tag Spielraum (eine App, deren Einrichtung vor `<t>` begann und danach bestätigt wurde, ist
trotzdem alt):

```sql
-- Konten mit Wiederherstellungscodes aus der Zeit vor <t>
select count(distinct user_id) from recovery_codes where created_at < '<t>';
-- Konten, deren Authenticator-App vor <t> bestätigt wurde
select count(*) from users where two_factor_confirmed_at < '<t>';
```

Beide müssen 0 sein. Anbieter-Geheimnisse und Verbindungsschlüssel tragen kein solches Datum: Speichere jedes einmal
oder behalte den alten Schlüssel.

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
