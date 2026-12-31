---
title: Media shares
description: Create the media shares of this server, how a folder is checked, and what the page does not do yet.
---

A **media share** names a root folder. This page creates the shares; who may see which folder inside them comes with the
grants ([Media shares and grants](/tesserarr/admin/media-shares-and-grants/)). The page is **Media shares** in the
navigation (`/media-shares`) and needs the permission `shares.manage`.

## Create media shares from Plex

**Create media share** opens a page of its own (`/media-shares/new`). With a Plex connection the page opens on **From
Plex**: for every Plex server that answers, its libraries and their folders are proposed. **By hand** is the other
choice, and the first one when there is no Plex connection.

For each folder, Plex gives the path as Plex sees it. Tesserarr needs the path as **Tesserarr** sees it, and works it out:
a folder that is readable under the same path is taken as it is, otherwise a remembered **path pair** (a prefix in Plex
and the prefix here) is applied, the longest matching one first. Otherwise the field stays empty and you type the path.
The path is checked while you type, and the row says in a word what it found: readable, not readable, already a share,
overlapping a share, forbidden, outside the allowed folders, or twice in the list.

- **Nothing is ticked on its own.** Tick the folders that become shares, correct a name or the kind (movies, series,
  music, mixed) and choose **Create shares**. At most 50 folders at a time; all are created together or none.
- **Remember path pairs for the next import** (on by default) stores the pair of a row you corrected, so the next import
  needs no typing. Up to 32 pairs per connection; each can be removed under **Remembered path pairs**. A pair is applied
  on the server only; a path of Plex is never shown to anyone who cannot manage shares.
- A server that does not answer shows its own error and a retry; the other servers stay usable, and **Create by hand**
  is always one click away.
- One folder is the root of **one** share. A second share on the same real folder is refused; a share inside or above
  another one is allowed and marked. It then holds the folders of the other share as well, so a grant on the outer share
  reaches them too. The import marks such a row as **Overlaps**; the form by hand says it under the folder field and
  again after creating. Under the field only the typed text is compared: a path through a symbolic link is named after
  creating only.
- System folders (`/etc`, `/usr`, `/proc` and others) and the folders of Tesserarr itself (application, storage,
  database, backups) are closed for shares, including everything above or below them, in the import and in the form by
  hand. `TESSERARR_SHARE_ROOTS` limits shares to the folders you list ([Configuration](/tesserarr/install/configuration/)).
  A share that already lies on a path closed today stays and is marked **Forbidden path**.
- **A mount straight on `/data` or `/config` cannot be shared.** The web server keeps its data in `/data/caddy` and
  `/config/caddy`, so both folders count as above a closed one. Mount your media on a folder below, for example
  `/data/media`, and share that. A share that already lies on `/data` or `/config` stays and is marked
  **Forbidden path** until you move it.

## Create a media share by hand

1. Choose **Create media share**, then **By hand**.
2. Give the share a **name**. It is unique without regard to case ("Series" and "series" are one name) and at most 80
   characters long.
3. Enter the **folder on this server** as a full path, starting with a slash, for example `/srv/media/series`.
4. Choose **Contains**: movies, series, music or mixed. It labels the row of the share in the list your friends see
   ([Your shares](/tesserarr/using/shares/)). It stays **mixed** until you set it.

Tesserarr checks the folder when you save. It must exist and Tesserarr must be able to read it. If it cannot, the page
says so in one sentence and does not repeat what the operating system answered. Check the path and the permissions of
the user the container runs as. A relative path, one with `.` or `..` parts and one with a NUL byte are refused as
not being a full path.

The path is stored in its clean form: one slash between the parts, none at the end. If the path leads through a symbolic link, the folder the link points to is stored, so retargeting the link later does not move the share.

A share on a **satellite** (a folder on another machine) is made once satellites exist. Until then the page offers only
folders of this server.

## What you can change later

- **Rename** a share at any time, and change what it **contains**. Its folder stays.
- **Remove** a share after a confirmation. The files in the folder are not touched. Removing is not an action of a row
  in the list: open the share (the row, or the arrow at its end), and **Remove** is in the danger zone at the bottom of
  its rules page. A role that may manage shares but not grants has no rules page to open; there the danger zone is in
  the edit dialog (the pencil). A share that still has rules cannot be removed; take its rules away first.
- On a **phone** the list is a stack of cards: the name opens the rules, the pencil renames. On a wide screen it is a
  table.
- You cannot change the **folder** of a share. Grants name paths below the root, and a moved root would silently give
  them another meaning. To point at another folder, create a new share.

A share whose folder has become unreadable (the disk is gone, the permissions changed) stays in the list, marked
**Not readable**.

## How a path is checked

Every access to a folder of a share goes through one function. It follows the path on the real file system and answers
yes only if the result lies inside the root:

- an absolute path, a NUL byte, or a `..` that would climb above the root is refused before the file system is asked;
- symbolic links are followed: a link inside the share that points outside is refused, one that stays inside is fine;
- a folder next to the root whose name starts the same (`/media/tv2` beside `/media/tv`) is not inside it;
- a path that does not exist is refused, as is a root that is not a readable folder.

The refusal is the same sentence for every reason. The answer is always the resolved path; a caller opens that path and
never joins the root and the relative path again.

## Index

Each share has a **folder index**: one row per folder, never per file. It is the base of the search and of the level
browser. A row holds the folder's path inside the share, how many direct entries it has (files, folders and links), how
many of them are folders, the total size of all files below it, and when it last changed. **No file name and no file
content is ever read into the index.** Symbolic links are not followed; a link counts as an entry of its folder and adds
no size.

The index is kept up to date by the scheduler, in a process of its own for each run:

| When | What |
| --- | --- |
| Every 6 hours | **Incremental** scan: every known folder is checked with one `stat`; only folders whose modification time changed, and new ones, are read. |
| Weekly, Sunday 03:30 | **Full** scan: every folder is read. |
| On demand | `tesserarr:index:rebuild` (see below); the level browser offers *Read this folder again* for one subtree later. |

What each scan finds:

- A new, removed or renamed **folder** shows within 6 hours, at any depth: the scan goes down through unchanged folders
  by `stat` and reads only the ones that changed.
- **Sizes** follow the same way: when a folder changes, the sizes of all folders above it are added up again.
- A file **overwritten in place** (same name, new size) does not change the modification time of its folder, so an
  incremental scan cannot see it. Only the weekly full scan does: **sizes can be up to 7 days old.**
- A folder changed in the same second as it was read is read again by the next scan (the modification time is only
  trusted when it is at least two seconds older than the read).

At most one scan runs per share. A second one is skipped; a scan that died is taken over after two hours. After a
scan of the whole share the status of the share is **ready**, or **failed** if it did not complete (the index of the
earlier scan stays); a scan of one subtree leaves the status as it was. A scan removes the folders it did not find, but
only after it has been read to the end: a scan that stops half-way removes nothing.

Before every scan of a share on this server the folder rules are asked again, at the resolved path. A share whose root
now leads to a forbidden folder, or lies outside `TESSERARR_SHARE_ROOTS`, is not read (`forbidden_root`,
`outside_allowed_roots`).

Limits to know:

- The index of a share takes at most **500,000 folders**. A scan of a share with more fails with `too_many_entries`:
  check that its root is not set higher than you meant, or split it into several shares.
- A folder whose path below the share root is longer than **2,048 bytes**, deeper than 64 levels, or whose name is not
  valid UTF-8 or longer than 255 bytes, is left out of the index (and what is below it); the scan counts it as skipped.
- A **bind mount or another file system** inside a share is read like any folder: the scan does not compare device
  numbers. A bind mount of the share's root into itself would multiply the tree down to the depth limit of 64, so do
  not do that.
- A **new subtree** read on its own (`--path`) adds its folders but leaves the counts and sizes of the folders above
  it as they were; the next scan of the whole share corrects them.
- The index of a share lives in the database, and a scan holds the known tree of the whole share in memory. That is
  fine for hundreds of thousands of folders; check the memory of the container before you point it at millions.

### On the command line

```
php artisan tesserarr:index:rebuild [share] [--full] [--path=<folder>]
```

Without `share` all shares are read, as the scheduler does. `share` is a name or an id. `--full` reads every folder.
`--path` reads only that folder and the ones below it (a clean relative path: no `.`, `..`, empty part or slash at either end); the sizes of the folders above it are corrected by the change.
Reading a named share is written to the audit log (the share and the mode, never a path); the routine run of all shares
is not.

### Shares on a satellite

For a share behind a satellite the satellite does the reading, with the same code as the central instance, and sends
the folders in batches of at most 500 (`POST /api/v1/satellite/jobs/{id}/index-batch`, a body of up to 1 MiB; every
other API route keeps 64 KiB). The same ceiling of folders holds; while a scan runs, the index may hold twice as
many, because renamed folders are removed only at its end. A root whose name holds a control or direction character
is not listed. A satellite remembers the tree of its last scan of a whole root in memory, so its
incremental scans read only what changed; after a restart the first scan reads everything. Each batch counts as a sign
of life, and a long directory listing sends an empty batch at least once a minute, so a scan that takes longer than the
5 minutes a quiet job may last is not given up. A throttled batch (429) is sent again after the time the central
instance names.

## The audit log

Creating, renaming and removing a share each write an entry that names the share, never its folder. Reading a share's
index on the command line writes an entry too.

## Not yet

Path mappings (how Plex and the Arr services see a folder) are part of the data model, but nothing in this version
shows or sets them. They arrive with 0.2.0.

## Check it

Read one share again and see that the folders were found:

```bash
docker compose exec web php artisan tesserarr:index:rebuild Movies
```

```text
"Movies": incremental scan done, 2 folders written, 0 removed.
```

For a share on this host, `web` and `worker` need the folder mounted, see
[Getting started](/tesserarr/install/getting-started/#media-on-this-host).
