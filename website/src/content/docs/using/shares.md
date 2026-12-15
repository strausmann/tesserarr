---
title: Your shares
description: The list of what is shared with you, with folders, size and what is new since your last visit.
---

The home page of a friend lists **Your shares**: one row for each media share that has something open to you.

| Column      | What it says                                                                                              |
| ----------- | --------------------------------------------------------------------------------------------------------- |
| **Name**    | The share, with what it holds (movies, series, music or mixed) and when something in it last changed.      |
| **Folders** | The folders directly inside what is shared with you. It counts **folders**, not titles: titles need the Plex assignment (0.2.0). |
| **Size**    | The size of everything shared with you in that share.                                                      |
| **Quality** | Empty in 0.1.0, it says **From the Plex assignment**. There is no reliable source before then.            |
| **Shared**  | **for everyone** when the operator opened part of the share to every friend, **only for you** when only you can see it. |
| **New**     | The folders that appeared since you last opened this list.                                                 |

Above the list, one line adds the rows you see: folders, size and what is new.

- **Search in the shares** looks at the names of the shares and of the shared folders at their top level. The figures
  of a row do not change with the search.
- **Sort by** Name, Size, Count, New or Changed. A second press on the same button turns the order around. Names start
  at A, the figures at the biggest.
- **View** switches between a list and tiles; the page remembers your choice in this browser.
- A click on the name opens that share in [the catalogue](/tesserarr/using/catalog/).

**New since your last visit** is counted from the last time you opened the list. Opening it again starts from zero.
The first time you open it, nothing counts as new. A tool that reads the list through the API does not count as a
visit.

Every figure counts only what is open to you. A folder you only see by name, because it leads to something shared with
you, has no size and is not counted. Nothing in the list tells you about folders you may not see.

If the list says **Nothing shared with you yet**, nobody has opened a folder to you. Ask the person who runs this
server.

For tools the same list is `catalog.share_summary` in the [API](/tesserarr/reference/api/), with a token that has
`catalog.browse`. It takes the optional search `q`.

## Open in Plex

If a share was made from a Plex library, its row has **Open in Plex**, a link to the whole Plex library on `app.plex.tv`, never to the
address of the server; it opens in a new tab. Until the server identifier is read, the row says **Open Plex** and leads to
the opening page of Plex Web. Whether you see the library there is Plex's decision, not
Tesserarr's. Tools get the same link as `plex_url` in `catalog.share_summary`; it is `null` for a share without a Plex
library.
