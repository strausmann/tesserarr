---
title: First run
description: Become the first operator with the one-time setup code.
---

A new instance has no account. Until it has an operator, its start page is the **setup page**, and only the person
holding the one-time **setup code** can become the first operator.

1. Start the instance (`web`, `worker`, `scheduler`). The web container writes the code to its log when it starts and
   no valid code exists (a restart keeps a valid code and only notes until when it is valid):

   ```text
   First run: no operator yet. Setup code (valid 24 hours, once): <43 characters>
   ```

   Or print a new one at any time with `docker compose exec web php artisan tesserarr:setup-code`. A new code makes every
   older one invalid.
2. Open the instance in the browser. Enter the code and choose **Continue**.
3. Pick a user name and a passkey (recommended) or a password. You are signed in as the operator.

The code is 32 random bytes; only its SHA-256 is stored. It is valid for 24 hours and once. Five attempts a minute per
address and 20 an hour in total are allowed.

Once the first operator exists, made by the setup or with `artisan`, the first run is closed for good: the setup page answers 404, open codes are
revoked and neither the start nor `tesserarr:setup-code` writes a code any more, even if every operator is locked later.
The way back in goes through `artisan`: `tesserarr:user:unlock`, `tesserarr:invite:recovery` or a new invitation and
`tesserarr:role:assign`.

## The setup checklist

After the first sign-in, the start page of an operator (an account that may change the settings) shows a card
**Setup** while something required is still open: how many steps are done, which one is next, and **Continue setup**.
It leads to the guided setup at `/first-run`, which shows one step at a time: on a desktop the list of steps beside it,
on a phone "Step 3 of 7" with a bar. Each step opens the page that does it and brings you back to the wizard when
you have saved. You can leave at any time with **Continue later**. **Hide setup** on the card keeps it away; the
wizard stays reachable under **Settings, General**.

| Step | Done when | Required |
|---|---|---|
| Second factor | the account has a passkey or an authenticator app, and recovery codes left (the console asks all operators) | yes |
| Send mail | the mail account is set up and ready | no |
| Connect Plex | a Plex connection whose last test succeeded | no, in this version |
| Connect the satellite | every satellite that carries a share has reported in lately and is not revoked; shown only when a share is placed at a satellite | yes, when shown |
| Create a media share | at least one media share exists | yes |
| Connect Syncthing | a Syncthing connection whose last test succeeded | yes |
| Set the rules | at least one rule (grant) says who sees which folders | yes |
| First invitation | an access invitation exists that was not revoked | yes |

Nothing is ticked by hand: every step reads the real state of the instance each time the page opens, so a step
that was done and is undone shows as open again. **Skip** exists only for the two optional steps (mail, Plex); a
skipped step counts as handled and shows as "Skipped". A step needs the same permission as the page it opens; an
account without it sees the step but cannot open it. Skipping and hiding are written to the audit log.

The step **Create a media share** shows the libraries of every Plex server that answers right in the step, to take over as shares ([Media shares](/tesserarr/admin/media-shares/#create-media-shares-from-plex)); without such a server it links to the form by hand. After the import the step is read again, and the way back to this page is kept.

From the command line, `artisan tesserarr:setup:status` prints the same list (`--json` for scripts, `--user=` to see it
as one account).

## Check it

```bash
docker compose exec web php artisan tesserarr:setup:status --user alice
```

```text
second_factor  open            required
mail           open            optional
...
3 of 7 steps handled. Next: second_factor.
```

`second_factor` says `done` once the account has its factor and unused recovery codes.
