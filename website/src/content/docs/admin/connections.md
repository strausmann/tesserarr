---
title: Connections
description: Connect Sonarr, Radarr, Prowlarr, Syncthing and Plex, test them and see their status.
---

Connections are under **Connections** in the menu. Seeing them needs the permission `connections.view`, adding, changing,
testing and removing them `connections.manage`. Every kind can be added any number of times; there is no default instance.

## Add a connection

Pick a kind and choose **Add**. Each connection has:

| Field | Meaning |
| --- | --- |
| Display name | Unique within its kind. |
| Short name (slug) | Letters, digits and single hyphens, for example `sonarr-4k`; unique over all kinds. It is part of the address of the page and is suggested from the name. |
| Address | Scheme, host and port, without `/api`. Only `http` and `https`; no user name, query or path. Redirects are never followed. |
| API key | Stored encrypted, never shown again. For Plex you sign in with Plex or paste a token. |
| Runs at | Syncthing only: the central instance, or a [satellite](/tesserarr/install/satellite/). |

**The key goes only where it was saved for.** When you change the scheme, host or port of a connection, you type the key
again; a stored key is never sent to a new address. Changing the address, the key or the place resets the last test result. Pointing a connection that holds a key or token at another scheme, host or port also needs a fresh second factor.

## External address and the link "Open"

A connection can hold a second, optional address: the one where **you** open the service in the browser (for example
`https://sonarr.example.org/`). Tesserarr shows it as an **Open** link in the list of connections, on the page of the
connection and on the status page. It opens in a new tab.

- Tesserarr **never asks this address**. Tests, status and indexing use the address of the connection only.
- Only `http` and `https`, no user name or password, no fragment (`#`). A path and a query are allowed (a Plex Web link
  keeps its `#` in the part Tesserarr builds itself).
- Only accounts with `connections.view` get the link, and only on those three pages. A friend never sees it, in no page,
  prop or API answer.
- Empty means no link; the page then says "No external address stored".

## Plex: open a library

For a Plex connection the first successful test reads the **server identifier** (`machineIdentifier`) with the stored
token. With it, the catalogue (for accounts that see every share) shows **Open in Plex** beside each library, and a friend
whose share was made from a Plex library gets **Open in Plex** on the share (**Open Plex**, the opening page, until the identifier is read). Both go through `app.plex.tv`, never through
the address of your server; what a friend sees there is Plex's decision. Changing the address of a Plex connection
clears the identifier; the next test reads it again. Until then the catalogue says "Server identifier not read yet" and
points to the test.

## Saving tests first

**Save** tests the values you typed before anything is stored, with the same limits as the test below. A good answer is
stored with the connection, so the page shows **OK, version …** at once. A failed test stops the save and shows the
reason; **Save anyway** stores the connection with that failure as its status (for a service that is only switched off
right now). A Plex without a token yet is saved untested: it gets its token by signing in, which needs the saved
connection. **Test connection** does the same for the values in the form without saving; it needs `connections.manage`
like saving. Without a typed key it uses the stored key, but only for the address that key was stored for.

## Test and status

**Test connection** asks the service for its version (5 s to connect, 10 s in total) and shows one of four states:

| State | Meaning |
| --- | --- |
| OK | The service answered with a version. |
| Key refused | `401` (the key is wrong, or a sign-in in front of the service blocks the request); for Syncthing also `403`. A `403` from anything else is shown as **blocked** under *Unexpected answer*. For Plex it says **Sign in again**. |
| Not reachable | A real failure of the connection, with its cause: the name does not resolve, nothing listens on the port, the network cannot be reached, the certificate or handshake failed, the connection was cut, or no answer in time. |
| Unexpected answer | `404` (is this really the service of this kind?), `502`/`503`/`504` (the server in front of the service answers, the service does not), another status, a redirect or an answer that is not what this kind sends. |

Only a fixed class of error is shown, never what the service said. The same states are on the
[status page](/tesserarr/admin/status/) and from the command line:
`tesserarr:connection:test <slug>`, `--kind=<kind>` or `--all` (exit code 0 only when every connection tested is OK).

## Plex

The key of a Plex connection is a **Plex token**, and the sign-in creates it: the page shows *Signed in since …* and
never the token. **Sign in again** replaces it, **Replace the token by hand** is the second way. Choose **Sign in with Plex**: plex.tv asks you to approve a PIN in another window and Tesserarr stores the access token of
that server, encrypted, and nothing of your account. You can also paste a token instead. The sign-in only runs against an **https** address, because the token
is the key to your Plex account; with an http address the button is disabled and pasting stays possible. Changing the address
of a Plex connection drops the stored token: sign in again or paste a new one.

When Plex refuses the token (`401`), the connection shows **Sign in again**. It stays so through tests that say nothing
about the token (a timeout, no connection, a server error) until a test succeeds or you sign in again.

## Syncthing through a satellite

A Syncthing next to a satellite is checked by the satellite, with the key of the satellite (`TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE`);
no key is stored centrally. The satellite only sends that key to **its own** Syncthing, set by `TESSERARR_SATELLITE_SYNCTHING_URL`;
a job naming another address is refused. The address counts
with its path: if a reverse proxy serves Syncthing below `/syncthing`, name that path in the variable and in the
connection. Creating such a connection, sending one through a satellite or changing its
address needs a fresh second factor.

## Syncthing: the folders of the instance

The page of a Syncthing connection lists its folders under **Folders on this instance**, read-only: name, folder type
and the state of each (up to date, scanning, syncing, waiting, paused, error, unknown). The switch **Only with problems**
keeps the folders in an error state or with items that failed to sync.

- The instance is asked in a request of its own when you open the page, so a slow or unreachable instance never holds
  the page. Each request waits 5 s to connect and 10 s for an answer; all status calls together get 15 s, and a folder
  that is not answered in time shows **Unknown** with a note that the list is partial. Behind a satellite the
  satellite asks on its next fetch (every 5 s): the first look queues one job (a row in the satellite's jobs, and the
  audit entry `satellite_job.finish` with the type and status, as for every job), the page asks again every 4 s, and
  nothing waits for it. The answer is kept in the cache for 30 s and dropped from the job when the page reads it (a job no page reads loses it in the same way). Expired entries are deleted by a scheduled run every minute, so folder names leave the database within about 90 s;
  looking again within those 30 s makes no new job. A satellite too old for the job is told so ("too old, please update it");
  the job `syncthing_folders` needs the satellite from this version. Whoever may see connections can start the query.
- An instance that does not answer is said as such in the fixed words of the failures (not reachable, key refused, ...),
  never in the words of the instance. Nothing on the instance is changed.
- A folder ID listed twice appears once. A folder whose ID is longer than 200 characters is left out, and the page says
  how many.
- At most 200 folders are listed. The path of a folder on the instance and the key are never in the answer.
- Only accounts with `connections.view` can ask (`GET /api/v1/app/connections/{slug}/folders`, 20 requests a minute).

Only accounts that may see connections see the link **Open**: the section **Who sees the link?** on the page says so.

## Who can scan your network

Addresses are set by whoever holds `connections.manage`, and private addresses are allowed on purpose: your services run there.
So that person can make the central instance (or a satellite) send a `GET` of a fixed path to any host it can reach and see
whether it answered. Nothing the service says is shown, redirects are not followed, and the key stays with its address. Give
`connections.manage` only to people you would trust with your network.

## Remove

**Remove connection** forgets address and key. Nothing changes at the service.

## Check it

```bash
docker compose exec web php artisan tesserarr:connection:test --all
```

```text
Plex [plex] plex: ok, version 1.42.2, 42 ms
Sonarr [sonarr] sonarr: ok, version 4.0.15, 6 ms
Syncthing [syncthing] syncthing: ok, version v2.2.0, 6 ms
```

The command ends with exit code 0 only when every connection is `ok`.
