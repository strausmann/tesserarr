<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Decision records

The decisions that shape Tesserarr, with their context and consequences, so that later contributors can see **why**
something is built the way it is.

ADR-0001 to ADR-0011 were first recorded for the Go version of Tesserarr (tag `archive/go-0.0.2`, in German). With the
move to Laravel they were carried over in English; each says in its section "History" what changed. The German
originals stay in the tag as the historic record.

## Rules

- **What:** every significant decision about architecture, technology or operation, with context and consequences. Not
  for trivia or obvious details of an implementation.
- **Numbering:** `NNNN-kebab-slug.md`, four digits, in sequence. A number is **never reused**, also not for a superseded
  record.
- **Status:** `proposed`, then `accepted`, then `superseded` or `deprecated`.
- **A merged record is never changed, it is replaced.** This holds for every status, `proposed` too: only the status
  lines of its header change (see below). When a decision changes, also only in part, a new and complete record
  supersedes the old one. There are no amendments and no partial revisions. A record may be edited freely only while it
  is new in an open pull request.
- **A replacement that waits for acceptance** is `proposed`, has `Supersedes: none` and names the record it will replace
  in `Supersedes on acceptance`. The old record stays as it is until then.
- **Lineage, on both records:** `Supersedes` and `Superseded by` for a replacement (the old record becomes
  `superseded`); `Related` for a reference without replacement. When a record is superseded, only its `Status` and
  `Superseded by` lines change. `Revises`, `Revised by` and "revised" dates in older records stay as they are and are
  not used again.
- **Who:** the maintainer writes the records. A contributor describes the decision in the pull request (section
  "Decision" of its template).
- **Check:** `tests/Unit/Docs/DecisionRecordsTest.php` holds the records and this registry to these rules. It keeps a
  checksum of every record in `tests/Unit/Docs/decision-record-checksums.php`. The checksum leaves out `Status`,
  `Superseded by` and whether a replacement still waits, so accepting or superseding a record changes no checksum. A
  pull request that adds a record adds its line; while the record is new there, the line may change with it.
- **Registry:** every new record, and every change of status, is entered in the table below in the same pull request.
- **Language:** English. Code, commands and identifiers as in the code.
- **No real data:** no names, addresses, host names or other details of a real installation, not even in examples.

New record: use the template, take the next free number, add it to the table and add its checksum (the failing test
prints the line).

## Accepting a proposed record

All steps go into one pull request. The checksum file is not touched, and the `Date` line stays.

1. In the record, set `Status` to `accepted`.
2. Only for a record with `Supersedes on acceptance`: delete its line `- **Supersedes:** none` and rename
   `Supersedes on acceptance` to `Supersedes`.
3. In each record it replaces, set `Status` to `superseded` and `Superseded by` to a link to the new record.
4. In the registry, set the status of the new record to `accepted` and of each replaced one to `superseded by NNNN`.

## Template

```markdown
# ADR-NNNN: <the decision as a short statement>

- **Status:** proposed
- **Date:** YYYY-MM-DD
- **Deciders:** maintainer
- **Applies to:** <modules, paths, API or infrastructure>
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-NNNN](file.md)

## Decision               (numbered, testable rules)
## Context                (two to four sentences)
## Rejected alternatives  (one line each)
## Consequences
## Enforced by            (test or check, or "not enforced")
## Revisit when
## References             (issues and pull requests, details live there)
```

`Related` is left out when there is nothing to name. The licence comment of the other records stands above the title.

## Registry

| No. | Title | Status | Date |
| --- | --- | --- | --- |
| [0001](0001-provider-side-service-receiver-instance-optional.md) | Provider-side service; a receiver instance is optional | accepted | 2026-08-13, revised 2026-11-24 |
| [0002](0002-usenet-emulation-instead-of-torrent.md) | Usenet emulation instead of torrent | accepted | 2026-08-13 |
| [0003](0003-hardlink-first-copy-only-with-space.md) | Hardlink first, a copy only when there is space | accepted | 2026-08-13, revised 2026-11-24 |
| [0004](0004-invitation-required-sign-in-delivers-identity.md) | Invitation required; a sign-in method delivers only the identity | superseded by 0067 | 2026-08-13, revised 2026-11-24 |
| [0005](0005-go-core-separate-interface-one-image.md) | Go core, separate interface, one image | superseded by 0012 | 2026-08-13 |
| [0006](0006-ui-gate-as-a-hard-gate.md) | The interface check as a hard gate | accepted | 2026-08-13 |
| [0007](0007-session-for-the-interface-tokens-for-other-systems.md) | Session for the interface, tokens for other systems, separate paths | accepted | 2026-08-13, revised 2026-11-24 |
| [0008](0008-revocation-acts-on-both-paths.md) | Revocation acts on both paths; the Syncthing link belongs to the user | accepted | 2026-08-13, reviewed 2026-11-24 |
| [0009](0009-two-separate-log-streams.md) | Two separate log streams | accepted | 2026-08-13, reviewed 2026-11-24 |
| [0010](0010-forward-auth-as-a-second-entry-path.md) | Forward-auth as a second entry path | accepted | 2026-08-14, revised 2026-11-24 |
| [0011](0011-design-system-werkstatt.md) | Design system "Werkstatt" | superseded by 0012 | 2026-08-14 |
| [0012](0012-laravel-app-one-image-central-and-satellite-roles.md) | Laravel app, one image, central and satellite roles | accepted | 2026-11-24 |
| [0013](0013-satellite-pull-model.md) | Satellite pull model | accepted | 2026-11-24 |
| [0014](0014-reachability-through-tunnels-no-own-relay.md) | Reachability through tunnels, no own relay | accepted | 2026-11-24 |
| [0015](0015-login-methods-and-upstream-mfa-trust.md) | Sign-in methods and trust in an upstream second factor | superseded by 0068 | 2026-11-24 |
| [0016](0016-single-authorization-function.md) | Single authorization function | accepted | 2026-11-24 |
| [0017](0017-satellite-connection-details-and-address-lock.md) | Satellite connection details and the per-address lock | accepted | 2026-12-12 |
| [0018](0018-external-address-and-plex-web-links.md) | External address of a connection and Plex Web links | superseded by 0019 | 2026-12-15 |
| [0019](0019-friend-plex-link-opens-the-library.md) | A friend's Plex link opens the library | accepted | 2026-12-15 |
| [0020](0020-media-shares-from-plex-closed-roots-and-path-pairs.md) | Media shares from Plex libraries, closed roots and path pairs | accepted | 2026-12-15 |
| [0021](0021-audit-retention-prune-as-the-one-exception-to-append-only.md) | The audit retention prune, the one exception to the append-only log | accepted | 2026-12-23 |
| [0022](0022-operator-changes-never-lock-an-account-out.md) | Operator changes never lock an account out of its last way to sign in | superseded by 0025 | 2026-12-23 |
| [0023](0023-security-headers-and-an-enforced-content-security-policy.md) | Security headers and an enforced Content Security Policy | accepted | 2026-12-23 |
| [0024](0024-every-limited-route-names-its-counter.md) | Every limited route names its counter; shared counters are named on purpose | accepted | 2026-12-23 |
| [0025](0025-removing-an-account-and-operator-changes.md) | Removing an account, and operator changes never lock an account out | accepted | 2026-12-25 |
| [0026](0026-restore-into-a-new-database.md) | A restore swaps in a new database; the database records its complete state | proposed | 2026-12-30 |
| [0027](0027-no-start-with-placeholder-secrets.md) | Production does not start with an empty or placeholder secret | superseded | 2026-12-30 |
| [0028](0028-migrate-waits-and-starts-over-before-the-first-migration.md) | `migrate` waits for the database and starts over only before the first migration | proposed | 2026-12-30 |
| [0029](0029-an-own-second-factor-is-asked-for-at-every-sign-in.md) | An account's own second factor is asked for at every sign-in | proposed | 2026-12-30 |
| [0030](0030-containing-an-account.md) | What ends when an account is contained, and what needs a fresh confirmation | proposed | 2026-12-30 |
| [0031](0031-stored-secrets-stay-with-their-target.md) | A stored secret stays with its target, and every answer from outside is limited | proposed | 2026-12-30 |
| [0032](0032-what-the-browser-keeps-and-what-an-answer-tells.md) | What the browser keeps follows APP_URL, and an answer tells no more than the permission allows | proposed | 2026-12-30 |
| [0033](0033-each-process-gets-only-the-secrets-it-needs.md) | Each process gets only the secrets it needs, and production does not start without them | proposed | 2026-12-30 |
| [0034](0034-a-restore-does-not-bring-access-back.md) | A restore does not bring revoked access back | proposed | 2026-12-30 |
| [0035](0035-every-signed-in-write-checks-the-sign-in-under-its-row.md) | Every signed-in write checks the sign-in under its row | proposed | 2026-12-31 |
| [0036](0036-pages-are-isolated-from-other-origins-and-the-entry-asks.md) | Pages are isolated from other origins, and the header entry asks before it changes an account | proposed | 2026-12-31 |
| [0037](0037-a-recovery-switches-off-the-other-ways-to-sign-in.md) | A recovery switches off the other ways to sign in | proposed | 2026-12-31 |
| [0038](0038-without-users-view-no-answer-says-whether-an-account-exists.md) | Without `users.view`, no answer says whether an account id exists | proposed | 2026-12-31 |
| [0039](0039-key-checks-and-security-mails.md) | One key check per account, and no security mail lost to it | proposed | 2026-12-31 |
| [0040](0040-only-the-tesserarr-jmap-and-smtp-mailers.md) | Only the tesserarr, JMAP and SMTP mailers are supported | proposed | 2026-12-31 |
| [0041](0041-one-time-budget-per-smtp-delivery.md) | One time budget and a bounded answer for each SMTP delivery | proposed | 2026-12-31 |
| [0042](0042-one-stored-form-for-each-username.md) | One stored form for each username | proposed | 2027-01-01 |
| [0043](0043-a-request-saves-only-what-it-changed.md) | A request saves only what it changed in its session | proposed | 2027-01-01 |
| [0044](0044-a-body-is-read-only-within-its-limit.md) | A request body is read only within its limit, and no input is kept for a refused form | proposed | 2027-01-01 |
| [0045](0045-a-statement-of-a-web-request-has-a-time-limit.md) | A database statement of a web request has a time limit | proposed | 2027-01-01 |
| [0046](0046-php-gets-only-complete-requests.md) | PHP gets only complete requests and does not wait for slow readers | proposed | 2027-01-01 |
| [0047](0047-what-one-visitor-or-account-makes-the-server-keep.md) | What one visitor or account can make the server keep is bounded | proposed | 2027-01-01 |
| [0048](0048-sign-in-providers-hold-only-a-part-of-the-threads.md) | Requests to sign-in providers hold only a part of the PHP threads | proposed | 2027-01-01 |
| [0049](0049-agpl-with-a-cla-and-an-mit-jmap-package.md) | AGPL-3.0-or-later with a CLA; the JMAP client package stays MIT | accepted | 2026-11-24 |
| [0050](0050-the-repository-is-public.md) | The repository is public before the first release | accepted | 2026-11-27 |
| [0051](0051-postgresql-18-is-the-only-database.md) | PostgreSQL 18 is the only supported database | accepted | 2026-11-25 |
| [0052](0052-migrations-run-in-their-own-step-after-a-backup.md) | Migrations run in their own step, after a backup, and only go forward | accepted | 2026-11-24 |
| [0053](0053-e-mail-addresses-are-encrypted-and-kept-out-of-logs.md) | E-mail addresses are stored encrypted and kept out of the logs | accepted | 2026-11-24 |
| [0054](0054-mail-over-smtp-or-jmap-with-optional-pgp.md) | Mail goes over SMTP or JMAP, and PGP is optional for each recipient | accepted | 2026-11-24 |
| [0055](0055-grants-by-folder-checked-in-one-place.md) | Grants name a folder at any depth and are checked in one place | proposed | 2026-11-24 |
| [0056](0056-the-catalogue-reads-a-folder-index.md) | The catalogue reads a folder index, never the whole tree | accepted | 2026-11-24 |
| [0057](0057-live-updates-over-private-channels-with-polling.md) | The interface updates live over private channels and falls back to polling | accepted | 2026-11-24 |
| [0058](0058-auto-link-by-verified-address-is-limited.md) | Linking a provider identity by verified address is off by default and limited | accepted | 2026-11-24 |
| [0059](0059-private-provider-hosts-only-from-the-environment.md) | Private provider hosts come from the environment, and a used provider keeps its identity fields | accepted | 2026-12-08 |
| [0060](0060-a-sign-in-limit-per-account-that-stays-invisible.md) | The password limit of an account stays invisible, and its holder is told | accepted | 2026-12-01 |
| [0061](0061-the-release-check-is-opt-in.md) | Asking GitHub for a newer release is off until the operator turns it on | accepted | 2026-11-26 |
| [0062](0062-settings-live-in-the-interface-the-environment-overrides.md) | Settings are kept in the interface; the environment overrides only in an emergency | accepted | 2026-11-24 |
| [0063](0063-releases-come-from-main-as-signed-images.md) | Releases come from main as signed images; milestones give previews | accepted | 2026-11-26 |
| [0064](0064-renovate-keeps-dependencies-current.md) | Renovate keeps dependencies current, and the image is rebuilt weekly | accepted | 2026-11-25 |
| [0065](0065-code-is-written-for-worker-mode-from-the-start.md) | Code is written for worker mode before worker mode arrives | accepted | 2026-11-25 |
| [0066](0066-semgrep-is-the-security-analysis-of-php.md) | Semgrep is the security analysis of the PHP code | proposed | 2026-11-24 |
| [0067](0067-invitation-required-with-a-one-time-code-for-the-first-run.md) | Invitation required; the first run takes a one-time code | accepted | 2026-11-26 |
| [0068](0068-sign-in-methods-second-factors-and-fresh-proofs.md) | Sign-in methods, second factors and fresh proofs | accepted | 2026-12-09 |
| [0069](0069-session-and-tokens-and-the-satellites-own-syncthing-key.md) | Session for the interface, tokens for other systems; a satellite keeps its own Syncthing key | proposed | 2027-01-02 |
| [0070](0070-satellite-pull-model-with-registration-in-the-interface.md) | Satellites dial out, and are registered in the interface or on the command line | proposed | 2027-01-02 |
| [0071](0071-removing-an-account-with-recovery-and-restore.md) | Removing an account and operator changes, with switched-off ways and restores | proposed | 2027-01-02 |
