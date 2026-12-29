---
title: Media shares and grants
description: Media shares, grant rules at any folder depth, bulk actions, and how a path is checked.
---

A **media share** is a root folder at one place of execution: a satellite, or the central instance itself when it sees
the files. You grant folders of a share at any depth, to everyone (the default grant) or to one account.

- Every catalogue access goes through **one** grant check: browsing, the folder search, the account list of shares and
  the Plex libraries. Nothing else in the application decides who sees which folder.
- The check works on **clean paths** of the folder index: no `..`, no `.`, no empty part. An unclean path matches
  nothing, and the answer to a folder that is not open and to one that does not exist is the same.
- Hardlinks only work inside one file system, so each media share gets its own outgoing area (decision record 0003).

## How a rule works

A rule is **a folder of a share, and who it is for**. The folder is a path below the root of the share; the empty path
is the whole share. A rule covers the folder and everything below it, compared by whole path parts: a rule for
`Series` does not cover `Series2`.

| Rule for | Meaning |
|----------|---------|
| One account | That account sees the folder and everything below it |
| Everybody (default grant) | Every account that may browse the catalogue sees it |

- A folder **on the way** to a granted folder is shown by name only, so the account can walk there. Its size and the
  number of its entries are not shown: they would tell about folders the account may not see.
- An account with the permission `catalog.view_all`, and one with `grants.manage` (to keep the rules), sees every folder.
- A **locked** account sees nothing.
- A rule is written once: giving the same grant twice is not an error and changes nothing.

## The rules page

**Media shares**, then **Rules** at a share opens the page **Grant rules in "Series"** (needs `grants.manage`).

- **Rules** lists every rule of the share by folder, with who it is for and who created it. **Remove** takes it away at
  once; that is logged. If the folder stays visible after that (a rule on a parent folder or the default grant still
  covers it), the page names that rule.
- A rule marked **Account locked** is for a locked account: that account sees nothing, so the rule does nothing until
  the account is unlocked.
- A rule marked **Folder is gone** belongs to a folder that the index lost (removed, or the disk was not there during a
  scan). It does nothing: a new folder of the same name does not inherit it, and a folder that was only away for one scan
  does not cost you the rule. **Reactivate** takes it up again once the folder is in the index; **Remove** deletes it.
- **Browse folders** shows one level of the share, 50 folders to a page, with the state of the rules on each folder:
  open to everybody, open to named accounts, partly open, not shared. **Filter this level** narrows it by name, **Sort**
  orders it by name, size or date. **Search all of "Series"** finds a folder anywhere in the share (two letters at least).
- **Bulk action:** tick folders (**Select all visible** ticks the page), choose **For account** (everybody, or one
  account) and press **Give** or **Take away**. Up to **500 folders** at once; the action is done for all of them or
  for none. If one folder is not in the index any more (the page is stale), nothing is changed and the page says so.
  After **Take away** the page says which folders had no rule to take away (a typo looks like "already so") and which
  folders stay visible through another rule.
- **Read now** has the folder you are looking at, and everything below it, read again in the background. The button
  answers at once; a scan of the share that runs already is said so, and a second request waits for it. The same
  folder is not read twice at the same time. The job runs in its own queue (`rescans`) with its own worker process, so
  that a long scan does not hold back mail; the `worker` container starts both.

## On the command line

```bash
php artisan tesserarr:grant:set "Serien/Alpha" --share=Series --user=bob     # give Bob one folder
php artisan tesserarr:grant:set "Serien/Alpha" --share=Series                # open it to everybody
php artisan tesserarr:grant:set "Serien/Alpha" --share=Series --user=bob --remove
php artisan tesserarr:grant:set --whole-share --share-id=2 --user=bob        # the whole share
php artisan tesserarr:grant:list --user=bob
```

The share is named with `--share` (its name) or `--share-id` (its number), never with one argument that could be either:
a share named "2024" is not the share with the id 2024. The command prints the name and the id of the share it used.
The account is named by username. The folder must be one the index knows (read the share first with
`tesserarr:index:rebuild`). An empty path is refused: the whole share is `--whole-share`. `--remove` fails (exit code 1)
when there is no such rule, and warns when the folder stays visible through another rule. The audit log shows these
entries as written by the command line.

## Removing a share

A media share that still has grant rules **cannot be removed**: its rules would disappear unseen. Remove them first
(the rules page, or `tesserarr:grant:set … --remove`), then the share.

## The audit log

Every rule that is written, removed or taken up again writes **its own entry** (`grant.create`, `grant.delete`,
`grant.reactivate`) that names the share, the folder and who it was for. A bulk action over 120 folders writes 120
entries, in the same transaction as the change: if an entry cannot be written, no rule changes. Only rules that really
changed are logged (a folder that had no rule to remove writes nothing). A reread of a folder writes the entry of the
share.

## Check it

```bash
docker compose exec web php artisan tesserarr:grant:list
```

```text
+--------+--------+-----------+
| Share  | Folder | For       |
+--------+--------+-----------+
| Movies | Alpha  | everybody |
+--------+--------+-----------+
```
