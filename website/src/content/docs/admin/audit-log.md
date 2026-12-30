---
title: Audit log
description: Every administrative action, from the web interface, the API and the command line.
---

Tesserarr records every administrative action: invitations, sign-in methods, roles, tokens, grants and recoveries,
whoever triggered them and however (web interface, API or `artisan`). The log is append-only (apart from the retention prune below) and names people by their
user ID, not by their e-mail address. One exception: the entry for removing an account keeps its username, so that the
log can still name it. An entry for a rule on a share keeps the account's ID and shows its current name; an entry for a
rename says that the username changed, not from what. Entries that a preview version wrote for these two still hold
usernames, because the log is never rewritten. Satellites write no log of their own: they report results, and the central
instance records them (decision record 0009).

## What an entry holds

| Field | Content |
| --- | --- |
| Time | When it happened |
| Who and origin | The account (shown by its current name; a removed one as `bob (removed)`), or the console with the operating-system user that ran `artisan`; the origin is *web interface*, *CLI* or *API* |
| Action | What was done, with its key, for example `role.update` |
| Result | *Done*, or *Refused* when a guard rule stopped it (a permission the actor lacks, the last operator) |

An entry never holds a secret: the log refuses any detail whose name looks like one (a token, a password, a key), and
the entry is not written at all. Settings are logged by their name, never by their value.

## What the console writes

Every `artisan` command that changes something writes an entry with the origin *CLI* and the operating-system user: the
invitation commands, `user:lock` and `user:unlock`, `role:assign`, `grant:set`, `token:issue` and `token:revoke`,
`satellite:register` and `satellite:revoke`, `connection:test`, `settings:set`, `index:rebuild` for a named share,
`setup-code`, `email:release-expired` (one entry per released reservation), `audit:prune` (without `--dry-run`, and only
when it deleted something; see below), `pii:rotate` (without `--dry-run`; counts only) and `migrate` (`database.migrate`, written once the migrations ran, with the number and the name of the backup
file) and `restore` (`database.restore`, written into the restored database, with the name of the backup). Commands that
only read (`grant:list`, `settings:get`, `selftest`, `health`) write nothing. A test in the
repository (`CliAuditTest`) fails when a new command is in none of these groups.

## Append-only

The database itself refuses to change or delete an entry: a trigger on the table rejects every `UPDATE`, every
`TRUNCATE` and every `DELETE`, with one exception: the retention prune below.

## Retention

Entries older than the setting *Audit log retention* (`audit.retention_days`, 30 to 3650 days, default 365; see
[general settings](/tesserarr/admin/settings/)) are deleted once a day, at 03:17 server time, by the scheduler of the
central instance. You can run it yourself:

```bash
php artisan tesserarr:audit:prune --dry-run   # how many entries would go; deletes nothing
php artisan tesserarr:audit:prune
```

- **What counts as old.** An entry is deleted when it is older than the period, counted back from now. An entry exactly
  at the edge stays.
- **The period.** The environment variable `TESSERARR_AUDIT_RETENTION_DAYS` wins over the stored value; an empty one counts as not
  set. There is no value for "keep forever" and none for "delete all": the longest period is 3650 days, and `0` is not a
  valid value. When the variable or the stored value is set but invalid, the run deletes **nothing**, says why, and ends
  with an error. Fix the value; the next run works again.
- **The exception is in the database.** The trigger lets a `DELETE` through only while the prune names a cutoff, only for
  entries older than that cutoff, and only when the cutoff is at least 29 days in the past (the smallest retention, 30 days, less a day of tolerance for clocks). `UPDATE` and `TRUNCATE`
  stay refused, and so does an ordinary `DELETE` (decision record 0021).
- **The run is logged.** Each block that deleted something writes one entry, *Old audit entries deleted*
  (`audit.prune`), with the number deleted in that block, the edge and the period, never the content of an entry. The
  entry is written in the same database transaction as the deletion: nothing is deleted without its entry. A normal
  night is one entry; a large backlog writes up to 500. A block that deleted nothing writes nothing.
- **Clocks.** The period is counted with the clock of the server running Tesserarr, the database checks it against its
  own with a day of tolerance. When the two clocks are further apart, the run fails with a message about the clocks
  and deletes nothing more.
- **Large amounts** are deleted in blocks of 1000 entries, at most 500 blocks per run; what is left waits for the next
  night.
- **Limit.** Whoever holds the database connection of Tesserarr can run the same function and delete entries older
  than the cutoff it names (never younger than 29 days, never an `UPDATE`). The table's owner can remove the trigger
  altogether. Keep the database login as secret as the other keys.

## Reading the log

*Audit log* in the navigation (permission `audit.view`) shows ten entries per page, newest first, with *Newer* and
*Older*. Filter by period (24 hours, 7 days, 30 days), by person or the console (removed accounts included), by action
and by origin. *Filter in the log* on the page of an account shows everything that account did and everything done to
it.

## Check it

See what the retention would delete, without deleting:

```bash
docker compose exec web php artisan tesserarr:audit:prune --dry-run
```

```text
0 audit entries older than 365 days would be deleted
```
