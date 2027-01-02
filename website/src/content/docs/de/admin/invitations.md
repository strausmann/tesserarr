---
title: Einladungen
description: Freunde einladen, eine Einladung widerrufen und den Zugang zu einem bestehenden Konto wiederherstellen.
---

Jedes Konto beginnt mit einer Einladung (Entscheidung 0004). Du erzeugst sie in der Weboberfläche, mit `artisan` oder über
die API und gibst den Link weiter, wie du willst, oder lässt Tesserarr ihn per Mail verschicken ([Mail](/tesserarr/de/admin/mail/)), mit PGP/MIME verschlüsselt, wenn du den Schlüssel des Empfängers angibst.

- Eine Einladung gilt **einmal**, für begrenzte Zeit (standardmäßig sieben Tage, allgemeine Einstellung „Gültigkeit
  neuer Einladungen“), und lässt sich widerrufen, bis sie eingelöst ist.
- Gespeichert wird nur ihr Hash; eine abgeflossene Datenbank verrät also keinen brauchbaren Link. Der Link wird einmal
  angezeigt, wenn er entsteht.
- Das Token steht hinter dem `#` des Links (`/invite#…`). Browser senden diesen Teil nie mit; er landet also in keinem
  Zugriffsprotokoll, keinem Referrer und keinem Verlaufseintrag des Servers.
- Eine Zugangs-Einladung darf nur erstellen, wer die Rechte hält, die ein neues Konto bekommt (die der Rolle „Nutzer“).
  Das wird beim Einlösen noch einmal geprüft: Der Link eines Kontos, das inzwischen gesperrt, gelöscht oder herabgestuft
  wurde, legt kein Konto mehr an. Mit `artisan` erstellte Links hängen an keinem Konto.
- Lösen zwei Menschen denselben Link gleichzeitig ein, gelingt es genau einem. Löst dieselbe Person zwei Links
  gleichzeitig ein, entsteht ein Konto, und der zweite Link bleibt unbenutzt.
- **Offene Links enden mit dem, worauf sie beruhen.** Wird ein Konto gesperrt, werden alle offenen Links widerrufen, die
  es ausgestellt hat, und alle Wiederherstellungslinks, die für es bestimmt sind; Entsperren holt keinen zurück. Eine
  Rollenänderung (des Kontos oder dessen, was seine Rolle darf) widerruft die offenen Einladungen, die das Konto nicht
  mehr ausstellen dürfte. Beim Widerruf eines API-Tokens lassen sich die damit erzeugten Einladungen mit widerrufen: ein
  Häkchen in der Weboberfläche, `tesserarr:token:revoke --revoke-invitations` auf der Kommandozeile. Beim eigenen Token
  braucht das kein Recht, beim Token eines anderen Kontos `invitations.revoke`. Die Rückfrage sagt,
  wie viele Links dabei verfallen.
- Eine **Wiederherstellungs-Einladung** bindet einen neuen Anmeldeweg an ein **bestehendes** Konto. Rolle, Freigaben,
  Kontingente, das Protokoll und die Syncthing-Kopplung bleiben. Sie entfernt **keinen** zweiten Faktor: Ist ein Gerät
  verloren, das der zweite Faktor war, nimm stattdessen
  [Faktor entfernen und Wiederherstellungs-Einladung ausstellen](/tesserarr/de/admin/mfa-and-recovery/#wenn-jemand-sein-gerät-verloren-hat).
  Hat das Konto noch einen Faktor, bietet die Einlöseseite zuerst einen neuen Passkey an, der selbst als Nachweis zählt.
  Ein Passwort und ein Anmeldeanbieter, dessen Anmeldung nicht als zweiter Faktor zählt, brauchen einen zusätzlichen
  Haken, weil Tesserarr danach den vorhandenen Faktor oder einen
  Wiederherstellungscode verlangt; ohne Haken wird der Link nicht verbraucht. Nimm die einfache Einladung, wenn die
  Anmeldewege verloren sind und kein Faktor im Weg steht, oder wenn ein neuer Passkey genügt.
  Sie gilt einen Tag (höchstens drei), und beim Einlösen prüft Tesserarr noch einmal, ob wer sie erstellt hat das
  noch darf: Dieses Konto muss noch bestehen, nicht gesperrt sein, die Rechte zum Erstellen halten und jedes Recht, das
  das Zielkonto inzwischen hat; das Zielkonto selbst darf nicht gesperrt sein. Das Recht, eine zu erstellen, ist deshalb eine Vertrauenssache: Wer den
  Link hat, bekommt das ganze Konto, samt jedem Ordner, der mit ihm geteilt ist.

Einladungen, die seit 90 Tagen beendet sind (abgelaufen, widerrufen oder eingelöst), werden einmal am Tag gelöscht;
das Protokoll behält, was mit ihnen geschah. Die Einladung, aus der ein bestehendes Konto entstand, bleibt.

## In der Weboberfläche

Unter **Nutzer** listet der Abschnitt „Offene Einladungen“ jede Einladung, die noch niemand eingelöst hat, mit Notiz,
Gültigkeit und wer sie erstellt hat. **Einladen** fragt nach einer Notiz (zum Wiedererkennen) und der Gültigkeit (ein,
sieben oder 30 Tage) und zeigt den Link dann einmal an, mit einem Knopf zum Kopieren. Öffne eine Einladung, um ihre
Angaben zu sehen oder sie zu widerrufen.

Eine Wiederherstellungs-Einladung entsteht auf der Detailseite des Kontos unter „Anmeldewege“. Sie braucht die Rechte
„Einladungen erzeugen“ und „Nutzer verwalten“, und nur wer jedes Recht dieses Kontos hält, darf sie ausstellen: Der Link
ist ein Weg hinein. Das Ausstellen verlangt einen frischen Passkey oder Code der Authenticator-App. Für das eigene
Konto stellt niemand einen aus, und ein API-Token stellt keine aus. Ein Konto hat höchstens einen offenen
Wiederherstellungslink: Ein neuer, ein Faktor-Reset, eine Einlösung und ein Wechsel der Adresse des Kontos widerrufen
die älteren. Wer eine bestätigte Adresse hat, erfährt per Mail, dass ein Link ausgestellt wurde, ohne den Link. Wird er
eingelöst, ist das Konto überall abgemeldet, „Angemeldet bleiben“ endet, seine API-Tokens und alle offenen Einladungen,
die es ausgestellt hat, sind widerrufen (der Abschnitt zur Wiederherstellung sagt, wie viele), und ein Adresswechsel, der
noch auf seinen Link wartet, verfällt.

## Mit artisan

```sh
php artisan tesserarr:invite [--days=7] [--note="Für Sam"]
php artisan tesserarr:invite:revoke 12
php artisan tesserarr:invite:recovery sam [--days=1]
```

`tesserarr:invite` ist auch der Weg zur ersten Einladung einer frischen Instanz; es gibt keinen Endpunkt, der ohne Konto
eine erzeugt. Jeder Befehl gibt die Nummer der Einladung und ihren Link aus.

## Über die API

`POST /api/v1/invitations` mit einem Token, das `invitations.create` trägt (die Token-Vorgabe „Einladungen erzeugen“),
erzeugt eine Einladung und antwortet mit `201` und `id`, `url` und `expires_at`. Freiwillige Felder: `days` (1 bis 90)
und `note`. `DELETE /api/v1/invitations/{id}` mit `invitations.revoke` widerruft eine. Die API-Referenz führt beide. Ein
Token stellt keine Wiederherstellungs-Einladung aus und darf 30 Einladungen je Minute erzeugen, wie die Weboberfläche.

## Im Protokoll

Jede erstellte, widerrufene und eingelöste Einladung steht im Protokoll. Eine Einlösung nennt das Konto, die Identität,
den Anmeldeweg, die Zeit und die Quelladresse. Ein Link, der sich nicht verwenden lässt (unbekannt, eingelöst,
widerrufen, abgelaufen), bekommt für jeden Grund dieselbe Antwort. Ein Link, der schon beim Öffnen nicht mehr
verwendbar ist, hinterlässt keinen Eintrag. Eine spätere Ablehnung, während eine Einlösung mit Passwort oder Passkey
läuft, steht mit ihrem Grund im Protokoll, aber ohne Konto. Eine abgelehnte Einlösung über OIDC, Plex oder die
Kopfzeilen-Anmeldung hinterlässt keinen Eintrag.

**Stand:** Einladungen kommen mit 0.1.0. Die Anmeldewege, die sie einlösen (Passwort und Passkey, OIDC, Plex, die Kopfzeile
eines Forward-Auth-Proxys), werden in derselben Version nach und nach eingeschaltet.

## Prüfe es

```bash
docker compose exec web php artisan tesserarr:invite --note Alex --days 3
```

```text
Invitation 2, valid until 2027-01-01T22:32:27+00:00. It can be redeemed once:
https://media.example.org/invite#<token>
The link is shown only now. Pass it on in a way you trust.
```

`tesserarr:invite:revoke 2` nimmt sie zurück: `Invitation 2 revoked: its link no longer works.`
