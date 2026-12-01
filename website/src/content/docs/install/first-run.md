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

   Or print a new one at any time with `docker compose exec web artisan tesserarr:setup-code`. A new code makes every
   older one invalid.
2. Open the instance in the browser. Enter the code and choose **Continue**.
3. Pick a user name and a passkey (recommended) or a password. You are signed in as the operator.

The code is 32 random bytes; only its SHA-256 is stored. It is valid for 24 hours and once. Five attempts a minute per
address and 20 an hour in total are allowed.

Once the first operator exists, made by the setup or with `artisan`, the first run is closed for good: the setup page answers 404, open codes are
revoked and neither the start nor `tesserarr:setup-code` writes a code any more, even if every operator is locked later.
The way back in goes through `artisan`: `tesserarr:user:unlock`, `tesserarr:invite:recovery` or a new invitation and
`tesserarr:role:assign`.
