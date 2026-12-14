---
title: Backups and upgrades
description: The backup before every migration, and how an upgrade runs.
---

An upgrade is a new image tag. On start, the one-off `migrate` container runs `artisan tesserarr:migrate`:

1. When migrations are pending, it writes a `pg_dump` backup to `TESSERARR_BACKUP_DIR` first and keeps the newest
   the number set under [general settings](/tesserarr/admin/settings/) (five by default; `TESSERARR_BACKUP_KEEP` overrides it).
2. When the backup fails or is empty, it stops without migrating.
3. Only then it migrates. With nothing pending there is no backup.

`web`, `worker` and `scheduler` start after `migrate` has finished successfully. Migrations only go forward; to go back,
restore the backup with the image of the version that wrote it. See [configuration](/tesserarr/install/configuration/) for
the variables.

Keep the backup directory on a volume that your own backup covers: the dumps contain the whole database.

## Backups on the status page

The **Status** page lists the backups taken before migrations: date, app version and size, the total, how many are kept and
how much room is left in the folder. It warns when the folder cannot be written (the next migration would not run) or when
less than twice the size of the newest backup is free. The files are listed, never offered for download: a dump holds every table.

## Open tabs

A tab that is open during an upgrade keeps the interface of the old version. It notices the new version from the next
answer of the server and shows **New version available**, without reloading by itself, so nothing that is being typed is
lost. The next page a user opens loads the new version anyway. See [version and updates](/tesserarr/using/updates/).
