---
title: The catalogue
description: Browse the folders that are shared with you, page by page, and jump to a letter.
---

The catalogue shows the folders of the operator's media shares that are open to you, level by level. Folders open to
everybody and folders open only to you look the same.

- **Pick a share** (when there is more than one) and open a folder to go into it. The path above the list takes you back
  up.
- **Search titles** narrows the level you are on by name.
- **On a phone** the magnifier in the top bar, next to the live sign, opens a search over all the shares you can see.
  Type at least three letters; the hits show the title, the share and the path, and a tap opens that folder. A
  first press of Escape closes the list of hits, a second closes the search. You only ever find what the catalogue shows you.
  The search shows at most 50 hits; when more folders match, it says so and you narrow it by typing more.
- **View** switches between a list and tiles; the page remembers your choice in this browser.
- The **initial letters** above the list jump to the first title with that letter, however long the level is. The page
  loads the letters next to the one you are on in the background while the browser is idle, unless you save data or
  the tab is hidden.
- The list loads **50 titles** at a time: **Load 50 more** adds the next page.
- A folder shown with **Name only** leads to something open to you, but is not open itself.

If the catalogue says **Nothing in the catalogue yet**, nothing is shared with you. Ask the person who runs this server.
The person who runs the server sees more there: the **Plex libraries**, grouped by server, and an empty state that says what is true. *Plex is connected (name). Add a media share so that folders appear.* means Plex answered and a share is missing; *Plex cannot be read* names the cause and links the connection.

For tools there is the same view through the API: [`catalog.shares` and `catalog.level`](/tesserarr/reference/api/) with
a token that has `catalog.browse`. A token never sees more than its owner.

**Status:** requests from the catalogue follow with 0.3.0.

**Open in Plex:** beside each Plex library there is a link to it on `app.plex.tv` once the server identifier is read (the
first successful test of the connection reads it). Before that the page says so and, with `connections.view`, links the
test. The token API gives the same link as `web_url` on each library.
