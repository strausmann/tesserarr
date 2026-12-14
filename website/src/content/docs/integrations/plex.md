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
your account, and stores only the access token of the server with that identity, encrypted. The account token is used for that
one request to plex.tv, then dropped: it is in no answer, log, audit entry or session. If the server at the address is not one
of your account's servers (a wrong or foreign address), nothing is stored and the sign-in says so. The sign-in only runs
against an `https` address; you can paste a token instead.

**Addresses:** the address may be private on purpose (your services run in your own network). Whoever may manage connections can therefore have Tesserarr probe any host it can reach; see [Connections](/tesserarr/admin/connections/#who-can-scan-your-network).

**Known limitation:** the `/identity` match tells Tesserarr which server answers, not that the host is the real one: the identity is public, and a mirror in front of a server can pass it through. Someone who may manage connections, has a fresh second factor and can put such a host at the address could receive that one server token after you approve the PIN; the account token is never affected. Enter only addresses you control. Tracked in [#241](https://github.com/strausmann/tesserarr/issues/241).
