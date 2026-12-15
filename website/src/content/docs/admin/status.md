---
title: Status page
description: How the connections answered, how the page stays current, and what to do when it falls back to polling.
---

The status page (**Status** in the navigation, needs the permission `status.view`) lists every
[connection](/tesserarr/admin/connections/) with the answer of its last test, and the database backups taken before
migrations. The [satellites page](/tesserarr/install/satellite/) lists the satellites and their jobs.

## Live updates

Both pages follow changes without a reload. When a connection test changes a state, a satellite reports in after being
silent, goes silent, or finishes a job, the central instance announces it, and an open page asks the server for the rows
it shows.

Next to the title the page says how it stays current:

| Indicator | Meaning |
| --- | --- |
| **Live** | The page holds a connection to the WebSocket server (Reverb). A change shows within a second or two. A heartbeat that changes no state moves "last seen" and the version; the page asks for those once a minute. |
| **Connecting …** | The first connection is being made. |
| **Refreshing every 15 seconds** | There is no connection, or the instance has no Reverb set up. The page asks the server every 15 seconds. When the connection is back, the page fetches once what it missed. |

Only ids and states travel over the socket, never an address, a folder name, a path or a key. Each page reads its rows
from the server again, so what it shows is what the server lists for the signed-in account.

The channels are private. `private-status` needs `status.view`, `private-satellites` needs `satellites.manage`; the
instance checks the signed-in session on every subscription. A satellite never talks to the WebSocket server: it calls
the API, and the central instance announces the result.

## When the page says "Refreshing every 15 seconds"

| Check | Why |
| --- | --- |
| A `reverb` container runs and `REVERB_APP_KEY` and `REVERB_APP_SECRET` are set | Without the key the page gets no live configuration. See [configuration](/tesserarr/install/configuration/#live-updates-reverb). |
| The `web` container reaches `reverb:8081`, or `REVERB_UPSTREAM` names the address | The web server forwards `/app` there. |
| `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in the `web` and `worker` containers name the `reverb` container | The application announces to Reverb over the network of the stack. |
| A `worker` container runs | The announcements are queued; the worker sends them on. |
| `APP_URL` (or `REVERB_ALLOWED_ORIGINS`) names the address the page is opened at | Reverb accepts a socket only from these hosts. |

The page keeps working without the socket; only the delay grows.
