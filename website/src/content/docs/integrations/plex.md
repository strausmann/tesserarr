---
title: Plex
description: Connect a Plex Media Server to read its libraries.
---

A Plex connection reads the libraries of a Plex Media Server; you can add several servers. Plex is optional: Tesserarr
works on the folders of your media shares, with or without Plex. Signing in with a Plex account is a separate
[sign-in method](/tesserarr/admin/login-methods/).

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Signing in:** the PIN sign-in gives Tesserarr a token for your whole Plex account. Tesserarr does not keep it. It asks the
server at the address who it is (`/identity`, no token goes along), asks plex.tv, with the account token, for the servers of
your account, and stores only the access token of the server with that identity, encrypted, and only if plex.tv itself lists the
address you entered for that server. The account token is used for that
one request to plex.tv, then dropped: it is in no answer, log, audit entry or session. If the server at the address is not one
of your account's servers (a wrong or foreign address), nothing is stored and the sign-in says so. The sign-in only runs
against an `https` address; you can paste a token instead.

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

**Which addresses work:** the address must be one that plex.tv lists for your server (its local or remote address, a custom server access URL, or its `plex.direct` name). An address that plex.tv does not list for the server is refused, even if a host there passes the server's public identity through, so a mirror at an address of someone else's choosing receives no token. The list is kept by the owner of the Plex account, not by whoever edits the connection in Tesserarr. A relay address of plex.tv is not accepted. Only a host that is on the network path to a listed address (for example for a plain `http` local address) could still see the token; prefer the `https` address.
