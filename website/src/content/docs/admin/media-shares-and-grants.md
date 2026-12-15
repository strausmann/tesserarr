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
  once; that is logged.
- **Browse folders** shows one level of the share, 50 folders to a page, with the state of the rules on each folder:
  open to everybody, open to named accounts, partly open, not shared. **Filter this level** narrows it by name, **Sort**
  orders it by name, size or date. **Search all of "Series"** finds a folder anywhere in the share (two letters at least).
- **Bulk action:** tick folders (**Select all visible** ticks the page), choose **For account** (everybody, or one
  account) and press **Give** or **Take away**. Up to **500 folders** at once; the action is done for all of them or
  for none. If one folder is not in the index any more (the page is stale), nothing is changed and the page says so.
- **Read now** has the folder you are looking at, and everything below it, read again in the background. The button
  answers at once; a scan of the share that runs already is said so, and a second request waits for it. The same
  folder is not read twice at the same time.

## On the command line

```bash
php artisan tesserarr:grant:set Series "Serien/Alpha" --user=bob     # give Bob one folder
php artisan tesserarr:grant:set Series "Serien/Alpha"                # open it to everybody
php artisan tesserarr:grant:set Series "Serien/Alpha" --user=bob --remove
php artisan tesserarr:grant:list --user=bob
```

The share is named by name or id, the account by username. The folder must be one the index knows (read the share
first with `tesserarr:index:rebuild`). The audit log shows these entries as written by the command line.

## Removing a share

A media share that still has grant rules **cannot be removed**: its rules would disappear unseen. Remove them first
(the rules page, or `tesserarr:grant:set … --remove`), then the share.

## The audit log

Giving and taking rules away write **one entry per action** (`grant.create`, `grant.delete`) that names the share, the
number of folders asked for and changed, and who it was for. The folder is part of the entry only when the action
concerned exactly one. A reread of a folder writes the entry of the share.
