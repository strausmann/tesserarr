---
title: Mail
description: Send invitations and recovery links by mail over SMTP or JMAP, PGP/MIME encrypted where the recipient has a key.
---

Tesserarr sends invitations, recovery invitations, the links that confirm an account address and short notices to an
account (a recovery link was issued, the address changes).
It sends them from **one sending account**, which you set up on the page **Mail settings** (`/settings/mail`, **Mail & PGP** under Administration in the navigation, also linked from the invitation dialog; saving a change asks for a fresh passkey or authenticator code). Mail is optional:
without it, links are passed on by hand and accounts sign in without an address.

Every mail goes through the queue, encrypted (the job holds the recipient and the link). Neither the address nor the
link reaches a log, the audit log or an error message; a failed delivery is logged by its kind and code only.
The queue is the database of the application, and no other. With a `QUEUE_CONNECTION` other than `database`, or a
`DB_QUEUE_CONNECTION` that names another database, the web container, `tesserarr:migrate`, the scheduler and the worker
stop with a message that says which variable to change.

Tesserarr keeps no copy of a sent mail, but the **mail account does**: over JMAP every mail is filed in the Sent folder
of the sending account, with the recipient's address and, for a recipient without a PGP key, the link in plain text.
Set the retention of that folder in your mail server. See [Delivery and retries](#delivery-and-retries) for what
happens when a delivery fails.

## JMAP (recommended)

1. **Find the mail server.** Enter the sender address (for example `tesserarr@example.org`). Tesserarr looks for the
   JMAP session of its domain, in this order:
   - the configuration document `https://ua-auto-config.example.org/.well-known/user-agent-configuration.json`
     (PACC, an IETF draft),
   - the DNS record `_jmap._tcp.example.org` (SRV) and `/.well-known/jmap` on its target,
   - `https://example.org/.well-known/jmap`.

   It follows at most three redirects, https only. A server whose address is in a private network (LAN, VPN, carrier-grade NAT …) is refused until you switch on **Allow mail servers in private networks**. Found nothing? Tick
   **Enter the session address myself** and enter it, for example `https://mail.example.org/jmap/session`.

   NAT64 counts as private: on a host that reaches IPv4 servers only through NAT64 and DNS64, the name of a public
   mail server resolves to an address of the NAT64 prefix (`64:ff9b::/96` and `64:ff9b:1::/48`) and is refused, because
   such an address can lead to any IPv4 address, your own network included. **Allow mail servers in private networks**
   lets it through, and with it every other private address. To keep the check, give the host an IPv4 address or use a
   mail server with a native IPv6 address.
2. **Sign in with the mail account.** When the server offers it, Tesserarr tries to register itself as a client and shows a
   **code**. A server may refuse that registration (see the Stalwart example); the page then says so, opens the
   **Client ID** field and leaves the other ways below it open. Open the sign-in page of the mail server, sign in as the sending account and enter the code; Tesserarr
   notices it within the interval the server sets. This needs no address of Tesserarr that the mail server can reach, so
   it works behind any reverse proxy or tunnel.

   Other ways, when the server has no code sign-in:
   - **A client the mail server's administrator registered**, with the redirect address the page shows
     (`https://<your instance>/admin/mail/oauth/callback`). Tesserarr uses the authorization code flow with PKCE (S256).
   - **A token or an app password** of the sending account.

   The sign-in must allow sending mail (OAuth scope `urn:ietf:params:oauth:scope:mail`). Without it the server answers
   as if sending did not exist; Tesserarr says so and stores nothing.
3. **Send a test mail.** It goes to the confirmed address of your own account.

A sign-in, a token or an app password goes to the server the page shows. If the server was looked up again in the
meantime (another tab, another session), the step is refused and you check the address shown.

Every request to the mail server is made without a proxy from the environment (`HTTPS_PROXY` and its relatives), and
an answer that is compressed or larger than 4 MiB is not read.

Tokens are stored encrypted with the key for personal data (`TESSERARR_PII_KEY`). Tesserarr renews the access token
shortly before it expires, one process at a time: the mail server issues a new refresh token each time and revokes the
whole sign-in when an old one comes back. When the mail server refuses the renewal, the account shows **New sign-in
needed** and no mail goes out until you sign in again. Tesserarr never falls back to another way of sending.

### Example: Stalwart

Stalwart offers all three discovery ways (depending on its configuration and your DNS) and the code sign-in, but it
does **not** let Tesserarr register a client for the code sign-in by itself: it refuses the registration of a device
client that was made on the fly. The page then says that the server does not let Tesserarr register a client. Do one of
these:

- Ask the administrator of the mail server to register a client for the device sign-in (grant type
  `urn:ietf:params:oauth:grant-type:device_code`) and enter its **Client ID**, then choose **Sign in with mail account**,
  open the page it shows and confirm. The code is valid for a few minutes.
- Use a **token** or an **app password** of the sending account instead (below the sign-in options).

## Delivery and retries

Every mail is queued and tried up to three times, 30 s and 120 s apart (the worker of the image runs with `--tries=3`).
What a failed attempt leaves behind, and what you can rely on, depends on how the account sends.

### Where you see a mail that was stopped

A mail that failed for good is a **failed job**. The **Queue worker** line of the [self-test](/tesserarr/admin/status/#self-test)
warns when there are any from the **last 7 days**: it names their number and the reasons (`submission_unknown`,
`draft_not_removed`, `key_expired` or `key_revoked` for a key that stopped encrypting after the mail was queued,
`key_check` when the check of the recipient's key did not come to an end in any attempt, for example on an overloaded
host,
`smtp_timeout` for an SMTP delivery that was given up for time, `smtp_answer_too_large` for one whose server answered with far too much, `max_attempts` for a job the queue ended for having
been tried too often, `delivery`), never an address or a link.
The entry names the reason and nothing of the recipient. For an invitation the audit log also says that it was not
delivered (`invitation.mail_failed`), with the reason. On the console:

- `artisan queue:failed` lists them.
- `artisan queue:forget <id>` removes one after you looked at it (the warning goes with it), `artisan queue:flush` removes all.
- `artisan queue:retry <id>` queues one again with a fresh count of attempts. That is safe after an unknown outcome:
  Tesserarr remembers for 30 days that a send for this mail began (see below) and looks for the mail first. Failed jobs
  older than 29 days are removed every night, a day before the memory of the first attempt expires; a retry of a job that
  was kept is therefore always looked at first. **Before you retry a mail whose outcome was unknown, look in the Sent and
  the Drafts folder of the sending account yourself**: the memory may be gone (see the next section).

### JMAP: no double delivery, no draft left behind

- **One Message-ID for all attempts.** Each mail gets its Message-ID when it is queued, and every attempt carries it. It holds
  the time of queueing and random bits, never the recipient or anything of the content.
- **The memory needs a cache that keeps its data.** The note lives in the cache of the application (`CACHE_STORE`). `database`
  (the default) and `redis` without eviction keep it for the 30 days. With `array`, with `file` in a container of its own,
  after `artisan cache:clear` or when Redis evicts keys it is gone. Then the count of the queue still says "second attempt"
  after a worker was stopped, but **a `queue:retry` is not recognised**: look in Sent and Drafts first. When the cache cannot
  be written or read, nothing is sent and the failed job says `ledger_unavailable` (nothing was sent).
- **The first attempt sends at once.** Nothing can be there twice yet, and a busy or failing account must not keep a normal
  mail from going out. Before it sends, Tesserarr notes that a send for this Message-ID begins (a counter in the cache of
  the application, `CACHE_STORE`, with a hash of the Message-ID, no address, no link; it expires after 30 days).
- **Looking before sending, from the second attempt on.** An attempt looks first when the note says an earlier one began
  (this covers a worker that was stopped after the request went out, and `queue:retry`) or when the queue says it is
  the second attempt. It asks the sending account whether the mail is there already: by its Message-ID (the `header`
  filter of `Email/query`, RFC 8621 §4.4.1), and when that finds nothing, in the **Sent and Drafts folders without the
  search index** (`Email/query` with `inMailbox` and `after`, newest first, from five minutes before the mail was queued, at
  most 150 messages). The empty answer of the search is no proof: the index may lag behind or be switched off on the
  server. Only when both are empty is the mail new.
  - Found, and no longer a draft: it went out. It is **not sent again**.
  - Found as a draft: it is submitted, no second copy is imported.
- **When the look cannot be finished** (the server answers an error, an answer is incomplete, the connection fails, or there
  are more messages in the window than are read; a page the server cuts short is read on from where it ended, and a
  change of the account while the pages are read, or two folders that report different states of the account, or a state that differs from the one asked before the folders, starts the read once more), nothing was sent in this attempt, so the
  next attempt looks again. **Only the last attempt** says `submission_unknown` and stops: the earlier ones may have sent the mail.
- **A refused submission** destroys the draft Tesserarr had imported (`Email/set` destroy, RFC 8621 §4.6). The job fails with the
  type of the refusal (for example `forbiddenToSend`). Nothing of the mail stays in Drafts.
- **A connection that never stood** (the host does not resolve, the connection is refused, the TLS handshake fails) sent
  nothing and is tried again like any other failure. A timeout or a dropped connection after the request went out is not
  one of them: see `submission_unknown`.
- **Time.** All requests for one mail, **including a token refresh and the wait for its lock** (at most 10 s), take at most 45 s
  together. The worker stops a job after 60 s, and the queue hands it to a second worker after `retry_after` (90 s by
  default, `DB_QUEUE_RETRY_AFTER`). Keep `retry_after` above 60 s.
- **The emergency mailer** (`MAIL_MAILER=jmap`) uses the same note and the same rules: the first send goes out at once,
  a send for a Message-ID that was noted before looks first, with the time of queueing from the Message-ID. It differs where
  there is no queue: it has no count of attempts to add (only the note), it makes no token refresh (a fixed token or app
  password), and its 45 s begin with its first request.

| Reason in the failed job | What happened | What Tesserarr does | What you do |
|---|---|---|---|
| `submission_unknown` | The request that submits the mail went out and its answer never came (timeout, dropped connection, 5xx of a gateway), or the look into the folders could not be finished. The server may have sent the mail, and may hold a draft of it. | Tries again after the backoff, and the next attempt looks for the mail first. When the look cannot be finished in the last attempt it **stops** (and after a `queue:retry` the first attempt looks again). | Look in the **Sent and the Drafts** folder of the sending account. Delete a draft of it there (it may hold the link in plain text). If the mail went out, or you cannot tell, **revoke the invitation and issue a new one**: the old link may be in a mailbox. |
| `draft_not_removed:<refusal>` | The server refused the mail (`<refusal>`, for example `forbiddenToSend`) and the draft could not be destroyed. | Tries again, and the next attempt finds the draft, submits it again, and destroys it again if that is refused. | Delete the draft in the Drafts folder of the sending account when the retries are used up. |
| `max_attempts` | The worker was stopped in the last attempt, after a refusal and before the draft was destroyed. No attempt is left to clean up. | Nothing. | Look in the Drafts folder of the sending account and delete a draft of the mail. |

The test mail on the settings page shows `submission_unknown`, `draft_not_removed`, `key_check`, `smtp_timeout` and `smtp_answer_too_large` as well.

### SMTP: the mail can arrive twice

For an SMTP account the mail gets the same Message-ID and the same attempts, but **nothing is checked**: SMTP has no
way to ask the server. A timeout after the server took the message, or a worker that stops during the delivery, makes the
next attempt **send the mail a second time**. There is no draft, and the failed job names the class of the failure only:
`delivery`, or `smtp_timeout` when the delivery was given up for time. Where the account keeps a Sent folder, look there before you queue it again; the log of the mail server
tells the rest.

One delivery has 45 seconds in all, the test mail of the settings page 15, plus the lookup of the server's name, which
the resolver of the host limits. An SMTP delivery that takes longer is given up, however the server answers
(`smtp_timeout`), with the account of the settings page and with `MAIL_MAILER=smtp`. The mail of the queue is then tried
again like after any stopped delivery. The same holds for a server that answers with far too much
(`smtp_answer_too_large`): a line of more than 4 KiB, or more than 64 KiB of answers in one delivery. Encrypted connections need TLS 1.2 or newer.

## SMTP

For a mail server without JMAP or a relay in your network: server, port, encryption (STARTTLS on 587, TLS from the start
on 465, or STARTTLS only if offered), user name and password if the server wants them, and the sender. A stored password
is never shown again; leave the field empty to keep it. "If offered" sends a mail in plain text when the server offers no
STARTTLS, but only without a user name: with a sign-in, STARTTLS is required, so the password never travels unencrypted.

A stored password is kept only for the same server, port and user name over an encryption that is not weaker. Change
any of these and the form asks for the password again, so it is never sent to a server it was not entered for.

## Encryption with PGP

Invitation, recovery and confirmation mail is encrypted as **PGP/MIME** (RFC 3156) when the recipient has a key: the
subject stays readable, the text and the link exist only encrypted.

- People with an account add their own key under **My account** ([Encryption](/tesserarr/using/encryption/)).
- For an invitation to somebody new, paste their public key next to the address in the invitation dialog. The address and
  the key are used for this one mail and are not stored with the invitation.

**When a mail cannot be queued** (the queue lives in the database, which may fail at that moment), the invitation
stands: the dialog, the command line and the API (`mail`: `queue_failed`) still give you the link to pass on, and the
audit log records `invitation.mail_failed` with `queue_failed` where it can.

**Recipients without a PGP key:** choose whether mail to them goes out **unencrypted** (the default) or **not at all**.
With **Do not send**, the invitation is still made, the dialog and the command line show the link to pass on, and the
audit log records `mail.withheld_no_key`. **Do not send** holds for every mail, without exception: an account without a
key cannot ask for the mail that confirms an address (the request is refused with a hint to add a key first, which needs
a passkey or an authenticator app), the notices to an account (a recovery link was issued, the address changes) are not
sent, and the test mail is refused.

**Security mails** (the notice about a recovery link, the confirmation link and the notice to the old address) go into
the queue together with the change they are about, so they are not lost when the web process ends right afterwards.
Every mail to an account ends with one entry in the audit log, with its kind: `mail.account_sent`,
`mail.withheld_no_key` (no key and **Do not send**, a held account, or a key that cannot encrypt, with the reason) or
`mail.account_failed` (no confirmed address, no mail account, or the queue gave it up, with the reason). A waiting
mail that is taken out of the queue (the account is removed, or a recovery link ends with an address change) gets
`mail.account_withdrawn`. A mail to an account that the worker is already working on is left to it: right before it hands the mail to
the mail server it checks that the account still exists and, for a recovery link, that the link was not revoked, and
writes that one entry instead of sending. A waiting invitation without an account is not sent either once the invitation is
revoked; the audit log then says `invitation.mail_failed` with `revoked`. A mail it has handed over cannot be called back. When the confirmation link does not go out, the account page says so with the reason, and so
does the user page for an operator who may manage the account; send it again from the account page. Where it is not
certain whether the mail went out, the page says that.

What applies when a mail is **sent** counts, not only what applied when it was queued. A waiting mail to an account is
encrypted to the key the account has at that moment, also when another key or none was stored when it was queued, and it
is dropped when that key cannot encrypt. A mail that would go out without encryption, because there is no key (any
more), is not sent once **Do not send** is chosen. A key you paste into the invitation dialog stays the one of that
mail. A dropped mail is in the log and in the audit log (`mail.withheld_no_key`, for an invitation also
`invitation.mail_failed`); for an invitation or recovery link, issue a new one.

An account that a restore holds back ([Backups and upgrades](/tesserarr/admin/backups-and-upgrades/)) is treated the
same way, whatever the setting says: nothing is mailed to it unencrypted until it stores a key or, where mail without a
key is sent at all, its owner goes on without one.

Keys are refused when they cannot encrypt: no encryption subkey, expired, revoked, a private key, or more than one key in
the block. A block is also refused when it holds anything but the packets of a public key (compressed data, for
example). The check and each encryption run in a process of their own, with a limit of time and memory and without
the environment of the application. At most three run at once for web requests; when they are all busy, the page asks
to try again. A key that is handed in and does not get through the check, such as one with unusually large parameters,
is refused. The usual kinds pass. A key that expires after an invitation was queued makes that mail fail instead of
going out unencrypted. When a check does not come to an end while a mail is sent, the mail is tried again (up to three
attempts) and is never sent unencrypted; the setting for recipients without a key does not change that.

What **My account** shows of a key is noted when it is stored. For keys that have nothing noted yet (stored before this
was introduced), the scheduler notes it a few at a time, every five minutes (`artisan tesserarr:pgp:check-keys` does
the same at once); until then the page calls the key not checked yet. A stored key that cannot be decrypted stays
unchecked and is named in the log by its account number.

A stored key that has expired or was revoked since is noticed before anything is sent: **My account** marks it, a
confirmation link for the account is refused with a hint to replace or remove the key (the audit log records
`email.request` as denied), a recovery invitation shows its link instead of mailing it, and the test mail names the
reason.

## Command line

```shell
php artisan tesserarr:invite --mail=sam@example.org --pgp-key=/tmp/sam.asc
php artisan tesserarr:invite:recovery alice --mail
```

`--mail` sends the link as well; `--pgp-key` names a file with the recipient's public key. A recovery invitation with
`--mail` goes to the confirmed address of the account, encrypted to its key when it has one. The address is never
printed.

## Without the interface

`MAIL_MAILER` chooses another mailer in an emergency, see [Configuration](/tesserarr/install/configuration/): `smtp` with
Laravel's `MAIL_*` variables or `jmap` with `TESSERARR_JMAP_SESSION_URL` and a token or an app password. While it is
set, the mail settings page says so: mail then goes out over that mailer, and the test mail on the page checks the
account set up there, not the mailer that sends.

## Check it

```bash
docker compose exec web php artisan tesserarr:setup:status
```

```text
...
mail           done            optional
...
```

`open` means that the mail account is not set up and ready yet. To see a delivery that failed, read
`docker compose logs worker`.
