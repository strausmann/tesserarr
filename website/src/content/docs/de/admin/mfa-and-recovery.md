---
title: MFA und Wiederherstellung
description: Einen zweiten Faktor verlangen und jemanden wieder hereinlassen, der seinen verloren hat.
---

## Wer einen zweiten Faktor braucht

- **Jedes Konto mit einem Verwaltungsrecht, immer.** Das ist jedes Recht außer dem Katalog-Lesen (`catalog.browse`) und
  den eigenen API-Token (`tokens.manage_own`). Die eingebaute Rolle *Betreiber* hat alle; eine eigene Rolle mit nur einem
  davon, etwa `audit.view`, zählt genauso. Die Regel lässt sich nicht abschalten.
- **Alle**, wenn du unter *Einstellungen → Anmeldung* den Schalter *Zweiter Faktor für alle Pflicht* einschaltest.
  Ausschalten verlangt einen frischen Passkey oder Code der Authenticator-App. Die
  Änderung landet im [Protokoll](/tesserarr/de/admin/audit-log/).

**Ein vorhandener Faktor wird immer verlangt.** Ein Konto mit bestätigter Authenticator-App oder mit Passkey muss ihn
bei jeder Anmeldung nachweisen, auch wenn nichts davon oben ihn zur Pflicht macht und die Person ihn freiwillig
eingerichtet hat. Ausnahmen sind nur diese: eine Anmeldung mit Passkey, eine vorgelagerte Anmeldung, der ihr
Anmeldeweg vertraut, und eine mit einem neuen Passkey eingelöste Wiederherstellungs-Einladung (dieser Passkey ist der
Nachweis, der frühere Faktor bleibt am Konto).
Ein Konto ohne Faktor, das keinen braucht, wird nie gefragt.

## Was als zweiter Faktor zählt

- Eine Anmeldung mit **Passkey** und Benutzerbestätigung zählt allein.
- Eine Anmeldung mit **Passwort** zählt, sobald das Konto in derselben Sitzung seinen Passkey, seine Authenticator-App
  (TOTP) oder einen Wiederherstellungscode nachgewiesen hat.
- Eine **vorgelagerte Anmeldung** (OIDC, Plex, Kopfzeile) folgt der Vertrauenseinstellung des Anmeldewegs: eigenen Faktor
  verlangen (Vorgabe), der vorgelagerten Anmeldung vertrauen oder (nur OIDC) vertrauen, wenn das ID-Token dieser Anmeldung
  einen zweiten Faktor belegt. Für ein Konto mit Verwaltungsrecht gilt Vertrauen nie.
- Die ersten Anmeldungen über eine OIDC-Identität aus der [automatischen Zuordnung](/tesserarr/de/admin/login-methods/#automatische-zuordnung-über-die-bestätigte-adresse)
  zählen nur mit dem eigenen Faktor des Kontos, bis er einmal nachgewiesen wurde.
- Eine Anmeldung über „Angemeldet bleiben“ beginnt ohne zweiten Faktor: Ein Konto, das einen hat oder braucht, wird
  erneut gefragt.
- Wird ein Passkey oder die Authenticator-App entfernt, endet jedes „Angemeldet bleiben“ des Kontos. Der Browser,
  in dem du entfernst, behält seines, falls er es hatte; offene Sitzungen bleiben.

## Die Tür

Ein Konto, das einen zweiten Faktor hat oder braucht und in seiner Sitzung keinen nachgewiesen hat, erreicht keine Seite
und keine Anfrage der Oberfläche. Das gilt auch für eine schon offene Sitzung: Nach dem Update von einem früheren Stand
wird eine solche Sitzung bei der nächsten Anfrage einmal gefragt. API-Token sind nicht betroffen. Die Seiten hinter
einem Bestätigungs- und einem Einladungslink bleiben offen, weil der Link ihr Nachweis ist. Eine schon offene Seite
wird nicht von selbst verlassen: Sie zeigt einen Dialog („Zweiter Faktor nötig“), und „Weiter“ führt zum Faktor und
zurück auf dieselbe Seite. Speichern oder ein anderer Knopf zeigt ihn jedes Mal, Anfragen, welche die Seite von selbst sendet,
nur einmal. Auf der Einladungsseite erscheinen stattdessen die zwei Wege: zum Faktor oder abmelden.

- Ohne jeden Faktor landet es bei *Zweiten Faktor einrichten*: Passkey oder Authenticator-App, bestätigt mit dem Passwort
  (die einzige Änderung, die das Passwort allein bestätigen darf).
- Ein Konto ohne Passwort (nur OIDC) bestätigt diese Einrichtung stattdessen mit seiner frischen OIDC-Anmeldung, einmal,
  innerhalb von fünf Minuten ([Konten ohne Passwort](/tesserarr/de/admin/login-methods/#konten-ohne-passwort)).
- Mit Faktor landet es bei *Zweiter Faktor*: ein Passkey des Kontos, der Code der App oder ein Wiederherstellungscode.

Anfragen an die Oberflächen-API antworten mit `403` und `{"error": "mfa_required", "next": "enroll"}` (oder
`"challenge"`). Abmelden geht immer. Ein Konto, das einen zweiten Faktor braucht, kann seinen letzten nicht selbst
entfernen; es richtet zuerst den anderen ein. Einen freiwillig eingerichteten Faktor kannst du jederzeit entfernen; nach
dem letzten wird das Konto nicht mehr gefragt.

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
| Authenticator-App (TOTP), auch eine in Einrichtung | Das Geheimnis liegt verschlüsselt | Das Konto richtet die App neu ein (neues Geheimnis) oder entfernt sie; eine begonnene, nicht beendete Einrichtung zählt mit |
| Client-Geheimnis eines OIDC-Anbieters | Liegt verschlüsselt | Du speicherst den Anbieter noch einmal mit ausgefülltem Geheimnisfeld. Bis dahin scheitert die Anmeldung dort, sobald der alte Schlüssel weg ist |
| API-Schlüssel einer Verbindung | Liegt verschlüsselt | Du speicherst die Verbindung noch einmal mit dem Schlüssel; die Spalte `connections.api_key_set_at` sagt, wann jeder geschrieben wurde |
| Mails und andere Aufträge in der Warteschlange (`jobs`, `failed_jobs`) | Sie werden beim Einreihen verschlüsselt | Sie sind versendet oder gelöscht; ein Auftrag, der nicht lesbar ist, scheitert. Lass die Warteschlange leerlaufen und leere `failed_jobs`, bevor der alte Schlüssel geht |

**Es gibt keinen Befehl, der das neu verschlüsselt.** `tesserarr:pii:rotate` behandelt nur die Schlüssel der
personenbezogenen Daten (`TESSERARR_PII_KEY`, `TESSERARR_BLIND_INDEX_KEY`, auch das Mailkonto), nicht `APP_KEY`.
Passkeys berührt ein Wechsel von `APP_KEY` nicht: Sie werden gegen das mitgespeicherte Handle geprüft.

**Der alte Schlüssel darf erst aus `APP_PREVIOUS_KEYS`, wenn nichts mehr an ihm hängt.** Früher entfernt, stehen die
Wiederherstellungscodes dieser Konten still, ihre App-Geheimnisse sind unlesbar, Anbieter und Verbindung fallen aus, und
Mails in der Warteschlange scheitern. Wer dann keinen funktionierenden Faktor hat, braucht einen Betreiber, der den
[Faktor zurücksetzt](#wenn-jemand-sein-gerät-verloren-hat).

**Prüfen.** Es gibt keinen Bericht, aber die Tabellen tragen die Daten. `<t>` ist der Zeitpunkt, ab dem du den neuen
Schlüssel nutzt. Das Bestätigen einer Authenticator-App verschlüsselt ihr Geheimnis mit dem aktuellen Schlüssel neu, das
Datum der Bestätigung sagt also, welcher Schlüssel es hält; eine begonnene und nicht bestätigte Einrichtung hält noch den
alten und wird gesondert gefunden:

```sql
-- Konten mit Wiederherstellungscodes aus der Zeit vor <t>
select count(distinct user_id) from recovery_codes where created_at < '<t>';
-- Konten, deren Authenticator-App vor <t> bestätigt wurde oder deren Einrichtung begonnen und nicht bestätigt ist
select count(*) from users where two_factor_confirmed_at < '<t>'
   or (two_factor_secret is not null and two_factor_confirmed_at is null)
   or two_factor_pending_secret is not null;
-- Verbindungen, deren Schlüssel vor <t> geschrieben wurde
select count(*) from connections where api_key_set_at < '<t>';
-- Aufträge in der Warteschlange und fehlgeschlagene
select (select count(*) from jobs) + (select count(*) from failed_jobs);
```

Alle müssen 0 sein. OIDC-Client-Geheimnisse tragen kein solches Datum: Speichere jeden Anbieter einmal oder behalte den alten Schlüssel.

## Wenn jemand sein Gerät verloren hat

Auf der Detailseite des Nutzers unter *Zweiter Faktor (MFA)*: **Faktor entfernen und Wiederherstellungs-Einladung
ausstellen**. Dafür braucht es einen frischen Passkey oder Code der Authenticator-App. Du wählst die
Authenticator-App, einen Passkey oder alle. In einem Schritt:

1. der Faktor wird entfernt,
2. eine [Wiederherstellungs-Einladung](/tesserarr/de/admin/invitations/) für das Konto entsteht (einmal angezeigt, auf
   Wunsch per Mail); ältere offene Wiederherstellungslinks des Kontos werden widerrufen, und eine bestätigte Adresse
   erfährt, dass ein Link ausgestellt wurde,
3. das Konto wird überall abgemeldet, „Angemeldet bleiben“ endet,
4. seine Wiederherstellungscodes gehen mit dem letzten zweiten Faktor,
5. was die Person begonnen und nicht beendet hat, geht ebenfalls: eine Einrichtung der Authenticator-App, die auf ihren ersten Code
   wartet, eine offene Verknüpfung einer Anmelde-Identität und eine Adressänderung, die auf ihren Link wartet (der Link wird danach abgelehnt),
6. das Zurücksetzen landet als `user.factor_reset` im Protokoll, mit Faktor und Einladung.

Nie das eine ohne das andere: Ein Faktor geht nur zusammen mit einer Wiederherstellungs-Einladung. Du brauchst
`users.manage`, `invitations.create` und jedes Recht, das das Konto hat; ein abgelehntes Zurücksetzen wird als abgelehnt
protokolliert und ändert nichts. Deine eigenen Faktoren änderst du unter *Mein Konto*.

**Was ein Zurücksetzen nicht entfernt.** Das Passwort, die nicht ausgewählten Passkeys, die verknüpften
Anmelde-Identitäten (OIDC, Plex, Kopfzeile), die
API-Token, der hinterlegte öffentliche PGP-Schlüssel und die bestätigte Adresse des Kontos bleiben. Ein eingelöster Wiederherstellungs-Link legt das Passwort und diese Anmeldungen still (siehe *Was eine Wiederherstellung stilllegt*), entfernt aber keine davon. Die API-Token bleiben nur, bis die Wiederherstellungs-Einladung eingelöst wird: Das Einlösen widerruft sie. Wurde das Konto übernommen und nicht nur ein Gerät verloren,
genügt das Zurücksetzen allein nicht. Sperre das Konto zuerst (`tesserarr:user:lock`): Das meldet es überall ab und
widerruft seine offenen Links. Dann:

1. Die API-Token des Kontos widerrufen (die Seite *API-Token* listet mit `tokens.manage_all` die Token aller Konten).
2. Die bestätigte Adresse und den PGP-Schlüssel prüfen: Wiederherstellungs-Mail geht an diese Adresse, verschlüsselt
   mit diesem Schlüssel.
3. Das Konto entsperren und erst dann den Faktor zurücksetzen, mit Auswahl „alle“, damit der Wiederherstellungslink
   nach dem Aufräumen entsteht.
4. Ist die Person wieder drin: unbekannte Identitäten und Passkeys entfernen lassen, den PGP-Schlüssel unter
   *Verschlüsselung* ersetzen oder entfernen und ein neues Passwort setzen.

Die Wiederherstellungs-Einladung gilt begrenzt und lässt sich widerrufen: Bis sie eingelöst ist, hat das Konto keinen
anderen Weg zurück als die oben genannten.

## Was eine Wiederherstellung stilllegt

Ein eingelöster Wiederherstellungslink legt die übrigen Anmeldewege des Kontos still (ADR-0037): sofort, wenn das Konto
keinen zweiten Faktor hat oder die Einlösung ihn nachweist, sonst sobald der neue Weg den Faktor bestanden hat. Sperre
ein übernommenes Konto zuerst und entferne Faktoren, denen du nicht traust: **Ein gestohlener Link plus neuer Passkey
ergibt eine volle Sitzung**, und wer das Konto besitzt, braucht dann einen neuen Link von dir.

Wird der Link eingelöst, bekommt die vorher bestätigte Adresse eine Mail darüber, und die Detailseite des Kontos zeigt
das Datum, solange das Protokoll den Eintrag hält. Das Protokoll enthält die Einlösung (`invitation.redeem`) und wie die Mail geendet hat.

Solange eine solche Wiederherstellung wartet, ändert ein Zurücksetzen der Faktoren, worauf sie wartet: Ist kein Faktor
mehr da, legt die nächste Anmeldung über den neuen Weg die anderen ohne Faktor still. Der Dialog zum Zurücksetzen sagt,
wenn eine Wiederherstellung wartet. Setze dann nur zurück, wenn du weißt, dass die Wiederherstellung vom Inhaber stammt.

## Jeder Betreiber braucht einen Passkey

Nach 20 Fehlversuchen in einer Stunde pausiert die **Passwort**-Anmeldung eines Kontos bis zum Ende der Stunde, und das
kann jeder auslösen, der den Benutzernamen kennt. Ein Passkey funktioniert während der Pause weiter, deshalb sollte
jeder Betreiber einen haben (mit Nutzerprüfung zählt er zugleich als zweiter Faktor).

## Im Protokoll

`user.totp_setup`, `user.totp_enable`, `user.totp_remove`, `user.passkey_add`, `user.passkey_rename`,
`user.passkey_remove`, `user.recovery_codes`, `user.recovery_code_use`, `user.factor_reset`. Kein Eintrag enthält einen
Code, ein Geheimnis oder den Namen eines Passkeys.

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:setup:status --user alice
```

```text
second_factor  open            required
mail           open            optional
...
3 of 7 steps handled. Next: second_factor.
```

Bei `second_factor` steht `done`, sobald das Konto seinen Faktor und unbenutzte Wiederherstellungscodes hat.
