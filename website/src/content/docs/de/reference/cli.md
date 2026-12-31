---
title: Befehlszeile
description: Jeder tesserarr-Befehl von artisan, mit seinen Argumenten und Optionen.
---

<!-- Diese Seite wird von `scripts/cli_reference.py` aus `php artisan list --format=json` erzeugt; ändere die Beschreibungen in `app/Console/Commands/`, nicht hier. -->

Führe einen Befehl über den Einstiegspunkt `artisan` des Images aus, zum Beispiel `docker compose run --rm --no-deps web artisan list tesserarr`. Die Beschreibungen stammen aus dem Code und sind englisch.

## `tesserarr:audit:prune`

Delete audit log entries older than the retention period (audit.retention_days)

### Aufruf

```text
tesserarr:audit:prune [--dry-run]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--dry-run` | count what would be deleted, delete nothing |  |

## `tesserarr:connection:test`

Test one connection by its slug, all of a kind, or all of them; exit 0 only when every one is ok

### Aufruf

```text
tesserarr:connection:test [--kind [KIND]] [--all] [--] [<slug>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `slug` | nein | the slug of one connection |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--kind` | test every connection of this kind (plex, sonarr, radarr, prowlarr, syncthing) |  |
| `--all` | test every connection |  |

## `tesserarr:email:release-expired`

Free account addresses whose 24-hour reservation ran out without confirmation

### Aufruf

```text
tesserarr:email:release-expired
```

## `tesserarr:grant:list`

List the grant rules: share, folder and who they are for

### Aufruf

```text
tesserarr:grant:list [--user [USER]]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--user` | only the rules of this account, by username |  |

## `tesserarr:grant:set`

Give or take away the grant on one folder of a media share, for one account or for everybody

### Aufruf

```text
tesserarr:grant:set [--share [SHARE]] [--share-id [SHARE-ID]] [--whole-share] [--user [USER]] [--remove] [--rule [RULE]] [--] [<path>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `path` | nein | the folder, relative to the share |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--share` | the name of the media share |  |
| `--share-id` | the id of the media share (instead of --share) |  |
| `--whole-share` | the rule is for the whole share, not for a folder (an empty path is refused) |  |
| `--user` | the account, by username; leave it out for the default grant (everybody) |  |
| `--remove` | take the rule away instead of giving it |  |
| `--rule` | with --remove, the number of the rule, instead of folder, share and account |  |

## `tesserarr:health`

Health check for a container of the given role; prints ok or the failed checks, exit 0 only when healthy

### Aufruf

```text
tesserarr:health [--role [ROLE]]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--role` | the process of this container: web, worker, scheduler or reverb | `web` |

## `tesserarr:index:rebuild`

Read the folder index of one media share, or of all, again; the scheduler runs this every 6 hours (incremental) and weekly (--full)

### Aufruf

```text
tesserarr:index:rebuild [--full] [--path [PATH]] [--] [<share>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `share` | nein | the name or the id of a media share; leave it out to read all of them |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--full` | read every folder, not only the ones that changed |  |
| `--path` | read only this folder and the ones below it (with a share) |  |

## `tesserarr:invite`

Invite somebody: prints a link that makes one new account

### Aufruf

```text
tesserarr:invite [--days [DAYS]] [--note [NOTE]] [--mail [MAIL]] [--pgp-key [PGP-KEY]]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--days` | how many days the link stays valid (default: the general setting, 7) |  |
| `--note` | a label to recognise the invitation by, such as a name (at most 100 characters) |  |
| `--mail` | also send the link to this address (it is not stored with the invitation) |  |
| `--pgp-key` | a file with the recipient's armored OpenPGP public key, to encrypt the mail |  |

## `tesserarr:invite:recovery`

Issue a recovery invitation: a link that adds a sign-in method to an existing account

### Aufruf

```text
tesserarr:invite:recovery [--id [ID]] [--enable-password] [--enable-passkey] [--days [DAYS]] [--mail] [--] [<username>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `username` | nein | the account that gets a new way in |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--id` | the account by its number, instead of the username |  |
| `--enable-password` | switch the sign-in with a password on with the invitation, when a link could not be used without it |  |
| `--enable-passkey` | switch the sign-in with a passkey on with the invitation, for an account whose second factor is lost |  |
| `--days` | how many days the link stays valid, 1 to 3 (default: one day) |  |
| `--mail` | also send the link to the confirmed address of the account, encrypted to its PGP key when it has one |  |

## `tesserarr:invite:revoke`

Revoke an invitation that nobody has redeemed yet

### Aufruf

```text
tesserarr:invite:revoke <id>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `id` | ja | the id of the invitation (printed when it was issued) |

## `tesserarr:migrate`

Back up the database, then run the pending migrations

### Aufruf

```text
tesserarr:migrate [--lock-timeout [LOCK-TIMEOUT]] [--database-timeout [DATABASE-TIMEOUT]]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--lock-timeout` | seconds to wait for another tesserarr:migrate or tesserarr:restore | `300` |
| `--database-timeout` | seconds to wait for the database server to answer | `60` |

## `tesserarr:pgp:check-keys`

Check stored PGP public keys of which nothing is noted yet

### Aufruf

```text
tesserarr:pgp:check-keys
```

## `tesserarr:pii:rotate`

Re-encrypt personal data with TESSERARR_PII_KEY and recompute the blind index after a key change

### Aufruf

```text
tesserarr:pii:rotate [--dry-run]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--dry-run` | count what would change, write nothing |  |

## `tesserarr:release-check`

Look up the newest release of Tesserarr on GitHub and remember it

### Aufruf

```text
tesserarr:release-check
```

## `tesserarr:restore`

Restore a backup into the database; the current database is kept under another name

### Aufruf

```text
tesserarr:restore [--remove-leftovers] [--dry-run] [--without-comparison] [--after-manual-restore] [--database-timeout [DATABASE-TIMEOUT]] [--] [<file>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `file` | nein | name of a backup in the backup folder; without it the backups are listed |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--remove-leftovers` | drop the databases an interrupted restore left behind |  |
| `--dry-run` | show what a restore of the file would end and take over, without changing anything |  |
| `--without-comparison` | restore although the current database cannot be compared (empty, unreadable or of another installation) |  |
| `--after-manual-restore` | after a restore with pg_restore, end sessions, open invitations and links in the database |  |
| `--database-timeout` | seconds to wait for the database server to answer | `60` |

## `tesserarr:role:assign`

Give an account a role (replaces its current role); keeps at least one active operator

### Aufruf

```text
tesserarr:role:assign <username> <role>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `username` | ja | the account, by username (never an e-mail address) |
| `role` | ja | operator, user or the name of an own role |

## `tesserarr:satellite:register`

Register a satellite and print its token once

### Aufruf

```text
tesserarr:satellite:register <name>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `name` | ja | what to call the satellite, e.g. the machine it runs on (1 to 80 characters) |

## `tesserarr:satellite:revoke`

Revoke a satellite: its token stops working at once; its media shares stay

### Aufruf

```text
tesserarr:satellite:revoke <name>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `name` | ja | the name of the satellite |

## `tesserarr:satellite:run`

Run the satellite: heartbeat, fetch jobs, send results (needs TESSERARR_ROLE=satellite)

### Aufruf

```text
tesserarr:satellite:run [--once]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--once` | send one heartbeat, fetch one job, then exit (0 when the central instance answered both) |  |

## `tesserarr:selftest`

Check the instance (database, migrations, worker, scheduler, Reverb, storage, app key, stored secrets, personal data keys, passkey host, sign-in timebox); exit 0 unless one failed

### Aufruf

```text
tesserarr:selftest [--json]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--json` | print the result as JSON |  |

## `tesserarr:settings:get`

Show a general setting, its value in force and where the value comes from

### Aufruf

```text
tesserarr:settings:get [<key>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `key` | nein | a general setting such as ui.page_size; without it, all of them |

## `tesserarr:settings:set`

Change a general setting without the interface; logged with the console as origin

### Aufruf

```text
tesserarr:settings:set <key> <value>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `key` | ja | a general setting such as ui.page_size |
| `value` | ja | the new value |

## `tesserarr:setup-code`

First run: print a new one-time setup code (only while no operator exists)

### Aufruf

```text
tesserarr:setup-code
```

## `tesserarr:setup:status`

Show what the first run still lacks: each step with its state, and the progress

### Aufruf

```text
tesserarr:setup:status [--user [USER]] [--json]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--user` | judge the second factor of this account, by username |  |
| `--json` | print the result as JSON |  |

## `tesserarr:start`

Start of the web process: warm the sign-in, write the setup code of the first run to the log

### Aufruf

```text
tesserarr:start [--check]
```

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--check` | Only check the configuration, for the worker and the default command of the image |  |

## `tesserarr:token:issue`

Issue an API token for an account, capped at what the account holds; the token is printed once

### Aufruf

```text
tesserarr:token:issue [--name [NAME]] [--permission [PERMISSION]] [--preset [PRESET]] [--expires [EXPIRES]] [--] <username>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `username` | ja | the owner of the token, by username (never an e-mail address) |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--name` | what the token is for, shown in the token list (1 to 100 characters) |  |
| `--permission` | a permission of the catalogue the token carries; repeat for several |  |
| `--preset` | a ready-made selection instead of --permission: arr (catalog.browse) or invitations (invitations.create) |  |
| `--expires` | days until the token expires, or "never" | `90` |

## `tesserarr:token:revoke`

Revoke an API token: it stops working at once

### Aufruf

```text
tesserarr:token:revoke [--revoke-invitations] [--] <id>
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `id` | ja | the id of the token of an account (the number before the bar, shown in the token list); a satellite is revoked with tesserarr:satellite:revoke |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--revoke-invitations` | also revoke the open invitation links issued with it |  |

## `tesserarr:user:lock`

Lock an account: it is signed out and cannot sign in or use its tokens; keeps at least one active operator

### Aufruf

```text
tesserarr:user:lock [--id [ID]] [--] [<username>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `username` | nein | the account, by username (never an e-mail address) |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--id` | the account by its number, instead of the username |  |

## `tesserarr:user:unlock`

Unlock a locked account

### Aufruf

```text
tesserarr:user:unlock [--id [ID]] [--] [<username>]
```

### Argumente

| Argument | Pflicht | Beschreibung |
| --- | --- | --- |
| `username` | nein | the account, by username (never an e-mail address) |

### Optionen

| Option | Beschreibung | Standard |
| --- | --- | --- |
| `--id` | the account by its number, instead of the username |  |
