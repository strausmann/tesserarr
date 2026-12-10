---
title: Media shares
description: Create the media shares of this server, how a folder is checked, and what the page does not do yet.
---

A **media share** names a root folder. This page creates the shares; who may see which folder inside them comes with the
grants ([Media shares and grants](/tesserarr/admin/media-shares-and-grants/)). The page is **Media shares** in the
navigation (`/media-shares`) and needs the permission `shares.manage`.

## Create a media share

1. Choose **Create media share**.
2. Give the share a **name**. It is unique without regard to case ("Series" and "series" are one name) and at most 80
   characters long.
3. Enter the **folder on this server** as a full path, starting with a slash, for example `/srv/media/series`.

Tesserarr checks the folder when you save. It must exist and Tesserarr must be able to read it. If it cannot, the page
says so in one sentence and does not repeat what the operating system answered. Check the path and the permissions of
the user the container runs as. A relative path, one with `.` or `..` parts and one with a NUL byte are refused as
not being a full path.

The path is stored in its clean form: one slash between the parts, none at the end. If the path leads through a symbolic link, the folder the link points to is stored, so retargeting the link later does not move the share.

A share on a **satellite** (a folder on another machine) is made once satellites exist. Until then the page offers only
folders of this server.

## What you can change later

- **Rename** a share at any time. Its folder stays.
- **Remove** a share after a confirmation. The files in the folder are not touched.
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

## The audit log

Creating, renaming and removing a share each write an entry that names the share, never its folder.

## Not yet

Path mappings (how Plex and the Arr services see a folder) are part of the data model, but nothing in this version
shows or sets them. They arrive with 0.2.0.
