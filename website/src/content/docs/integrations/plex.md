---
title: Plex
description: Connect a Plex Media Server to read its libraries.
---

A Plex connection reads the libraries of a Plex Media Server; you can add several servers. Plex is optional: Tesserarr
works on the folders of your media shares, with or without Plex. Signing in with a Plex account is a separate
[sign-in method](/tesserarr/admin/login-methods/).

**Status:** available since 0.1.0; see [Connections](/tesserarr/admin/connections/).

**Signing in:** the PIN sign-in gives Tesserarr a token for your Plex account, for a single request to plex.tv. Tesserarr asks the
server at the address who it is (`/identity`, no token goes along), asks plex.tv, with the account token, for the servers of
your account, and stores only the access token that plex.tv lists for the server with that identity, encrypted. It does so only
if the server is one of your own (not one that another account shares with you) and plex.tv itself lists the address you
entered for it. The account token is then dropped: it is in no answer, log, audit entry or session. What kind of token plex.tv
lists for a server (limited to that server or not) is decided by plex.tv; this page does not promise more than that. If the
server at the address is not one of your account's servers (a wrong or foreign address), nothing is stored and the sign-in says
so; a shared server is refused with its own message (`server_not_owned`). The sign-in only runs against an `https` address;
you can paste a token instead.

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

**Which addresses work:** only servers your signed-in Plex account owns. The address must be one that plex.tv lists for that server (its local or remote address, a custom server access URL, or its `plex.direct` name); an address of an IPv6 host is compared with or without brackets. An address that plex.tv does not list for the server is refused, even if a host there passes the server's public identity through, so a mirror at an address of someone else's choosing receives no token. For your own server the list is kept by the owner of the Plex account, not by whoever edits the connection in Tesserarr. A server that another account shares with you is refused: the owner of that other account keeps its list of addresses. A relay address of plex.tv is not accepted.

**Certificate:** the connection to the server is checked against its TLS certificate. A raw IP address therefore does not work: a Plex server presents a certificate for its `*.plex.direct` name. Use the `plex.direct` name (local or remote) or your own hostname with a valid certificate (a custom server access URL).

## Media shares from your libraries

The libraries of a Plex connection that answers can be taken over as media shares, with the folders as Plex sees them translated to the folders Tesserarr sees ([Media shares](/tesserarr/admin/media-shares/#create-media-shares-from-plex)). Tesserarr only reads the libraries; it writes nothing to Plex. A share made this way remembers the connection and the library it came from.

## Check it

```bash
docker compose exec web php artisan tesserarr:connection:test --kind plex
```

```text
Plex [plex] plex: ok, version 1.42.2, 42 ms
```

`unauthorized` means that the token is not valid any more: sign in to Plex again.
