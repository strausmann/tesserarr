<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Mockups for 0.1.0

The interface of 0.1.0 is built against a mockup canvas: one artboard per view, drawn at 1440 px for the desktop and at
390 × 844 px for a phone. A view counts as done when it shows the headings, controls and states of its artboard. The UI
gate in `e2e/` checks that ([ADR-0006](../../decisions/0006-ui-gate-as-a-hard-gate.md)); it does not compare pixels.

- **Canvas:** <https://claude.ai/artifact/BnkgLrD51eyesMWreULXPs> (private; the maintainer grants access)
- **Previews in this repository:** the screenshots under [`docs/images/mockups/`](../../images/mockups/) and in the
  [README](../../../README.md#preview-mockups)

The artboards and their example data are in German, the language the mockups were drawn in. The interface is
bilingual; the expectations below hold the German labels.

## Approval

| What | Approved by the maintainer |
| --- | --- |
| All artboards for 0.1.0 | 24 November 2026 |
| `Catalog.dc.html` and `Catalog-Phone.dc.html` after the change to a list view with an A–Z jump bar and no posters | 26 November 2026 |
| Raising three colours to WCAG AA (see "Contrast") | 26 November 2026 |

With the catalogue approved, no artboard of 0.1.0 has a reservation left; the catalogue part of task 21 may start.

## Additions to the approved artboards

The pages hold a few controls the approved artboards do not draw. Each is a deliberate addition decided by the
maintainer; the artboards stay as approved. The expectation file of the artboard lists it under `additions`
(`e2e/support/artboards/spec.ts`), and the view checks that the control is on the page.

| Artboard | Added control (German label of the page) | Setting | Decided | Issue |
| --- | --- | --- | --- | --- |
| `Settings-General.dc.html` (the phone artboard of the settings shows the same page, so it has the field too) | `Sicherungen vor einer Migration behalten` (English: "Backups to keep before a migration"), a number field in the section `Darstellung und Vorgaben`, styled like the other number fields | `backups.keep`: how many database backups `tesserarr:migrate` keeps, 1 to 50, default 5 | 23 December 2026 | [#174](https://github.com/strausmann/tesserarr/issues/174) |

Two more additions of the connection pages (24 December 2026, [#284](https://github.com/strausmann/tesserarr/issues/284)):
the button `Erneut abfragen` ("Ask again") and the lead text `Nur lesend: ...` in `Ordner auf dieser Instanz` of
`Connection-Edit-Syncthing.dc.html`, and the section `Wer sieht den Link?` ("Who sees the link?") on every connection
page. They are not controls of a spec's `additions`: the views of the connection pages
(`e2e/support/detail-views.ts`) name them.

## Drawn, but left out of 0.1.0 on purpose

Parts of the approved artboards the pages do not build, each with the reason and the version it moves to. A part
without a version is not planned: the data model does not allow it, and building it would need a decision first.

| Artboard | Part the canvas draws | Why it is not on the page | Moves to |
| --- | --- | --- | --- |
| `Connection-Edit-Syncthing.dc.html` | `Instanz im Überblick` (counts, devices, version of the instance) | The canvas marks it for 0.2.0; 0.1.0 shows state, version and latency of the test | 0.2.0 |
| `Connection-Edit-Syncthing.dc.html` | `Bereitstellung`, `Gekoppelte Geräte`, `Global`, `Je Ordner`, `Je Gerät`, `Ignorieren` | Previews in the canvas (`Vorschau 0.2.0`) | 0.2.0 |
| `Connection-Edit-Syncthing.dc.html` | In `Ordner auf dieser Instanz`: the filters by user and state, the sorting, the detail dialog of a folder | The list is read-only and has the one filter `Nur mit Problemen`; the data of a folder per user and the detail belong to the previews above. A filter by state and a sorting would need no new data; they are kept for 0.2.0 on purpose, so that 0.1.0 has one filter and the state of a folder is never told by sorting alone | 0.2.0 |
| `Connection-Edit-Phone.dc.html` | The field `Neuer API-Schlüssel`, open from the start | A stored key shows as stored with `Ersetzen`, at every width as on the desktop artboard; the field opens on demand | none |
| `Connection-Edit.dc.html` (Sonarr, Radarr, Prowlarr) | `Ausführungsort` | A satellite runs a Syncthing check only (`ConnectionKind::viaSatellite()`); a Sonarr is always asked by the central instance | none |
| `Friend-Share-OpenInPlex.dc.html` | The headings `Startseite` and `Meine Freigaben` | Out of date (decided by the maintainer on 25 December 2026): the page says `Was mit dir geteilt wird` and `Deine Freigaben`, as `Friend-Home.dc.html` does (two artboards, one page) | none |
| `Connection-Edit.dc.html`, `Connection-Edit-Phone.dc.html` | Under the test result: what the instance reports (`Stammordner`, `Qualitätsprofile`, `Tags`) | The test asks for state, version and latency; nothing else is read or kept | none |
| `Connection-Edit-Syncthing.dc.html` | Under the test result: `Geräte`, `Ordner`, `Relay` | The test asks for state, version and latency; the folders have their own section, devices and relays belong to the Syncthing work | 0.2.0 |
| `Connection-Edit.dc.html`, `Connection-Edit-Phone.dc.html`, `Connection-Edit-Syncthing.dc.html` | `Version v… · aktuell v… · geprüft vor …` | Nothing compares a version with the latest release yet (`README.md`, roadmap: version check for all connections) | 0.2.0 |
| `Connection-Edit.dc.html`, `Connection-Edit-Syncthing.dc.html` | The sentence `Tesserarr liest aus … nur …` and the state beside the title | The line under the title names the kind and the short name; the state is shown by the test section, and the sentence would name reads that do not happen | none |
| `Settings-Auth.dc.html` | Switches for `Passkey` and `Benutzername und Passwort` | ADR-0025 point 9: neither has a switch in this version; the page shows them as always on | none |
| `Settings-Auth.dc.html` | `Plex` and the header sign-in as rows inside `Anmeldewege`, and a description of its own under `Passkey` and `Benutzername und Passwort` | Each of the two holds fields and switches of its own, so each is a card below `Anmeldewege`; the two fixed methods have one line that says why there is no switch, which is what a person on this page needs to know | none |
| `Settings-Auth.dc.html` | The choice `Einladungen gelten` in `Konten und Einladungen` | The setting `invitations.default_days` has one place already, the general settings; the page shows its value and names that place | none |
| `User-Detail.dc.html` | The sentence `Der letzte Betreiber kann weder gesperrt noch entfernt werden` on every account | It shows on the account it applies to, the last operator, and names them; on any other page it would explain nothing | none |
| `User-Detail.dc.html` | In the line under the name, `zuletzt da` | The data model keeps no time of the last visit of an account | 0.2.0 |
| `User-Detail.dc.html` | `Gruppen` | There are no groups yet | 0.2.0 |
| `User-Detail.dc.html` | `Verbindungswege` | The ways a user gets media belong to the Syncthing work | 0.2.0 |
| `User-Detail.dc.html` | `Syncthing-Geräte`, `Übertragungsverlauf`, `Bereitstellungsdauer` | No device, transfer or provisioning is recorded yet | 0.2.0 |
| `User-Detail.dc.html` | `Verknüpfte Instanz` and `Verknüpfung widerrufen` in `Gefahrenbereich` | Linking instances is the work of 0.4.0 | 0.4.0 |

## Deliberate deviations from the issues

| Where | What the issue asks | What the page does | Why | Decided | Issue |
| --- | --- | --- | --- | --- | --- |
| The rules page of a share (`/media-shares/{id}/grants`), the menu of a rule | A detail view for each entry of a list, reached from the row | The menu of a rule keeps `Regel entfernen` ("Remove rule"); a rule has no page of its own to remove it from | A rule is one line (who, what, which level). There is nothing to show on a page of its own, and the removal asks for a confirmation before it acts | 24 December 2026 | [#15](https://github.com/strausmann/tesserarr/issues/15) |
| The friend's page on a phone (`Friend-Home-Phone.dc.html`) | `Katalog` as the title of the top bar | The page is named after what it shows (`Was mit dir geteilt wird`) | A friend's page lists shares; the catalogue is a page of its own | 25 December 2026 | [#285](https://github.com/strausmann/tesserarr/issues/285) |

Where a page calls an element of an artboard differently on purpose, the expectation of that artboard says so
(`pageNames` in `e2e/support/artboards/`): the friend's page names no operator (`Was mit dir geteilt wird`), a link out
of Tesserarr says that it opens a new tab, making a media share is a link to a page of its own and reading a folder
again is a button, the source of a new share is a choice of two, and the import button counts what is ticked.

## Style, logo and tokens

The artboard `Main.dc.html` ("Stil & Logo") sets the type, colours, radii and spacing. They are the Labelyard tokens,
unchanged: one design line across Labelyard, BambuBridge and Tesserarr, with amber as the accent.

| Canvas | Repository |
| --- | --- |
| Colours light and dark, type scale, 4 px grid, radii 6/10/14, focus ring | [`resources/css/tokens.css`](../../../resources/css/tokens.css), pinned by `resources/js/lib/tokens.test.ts` |
| Type: Atkinson Hyperlegible and Atkinson Hyperlegible Mono | loaded at build time through `vite.config.ts` (Bunny Fonts, served from the app); licence SIL OFL 1.1, the licence files of both fonts are in [`public/licenses/`](../../../public/licenses/) and served under `/licenses/` |
| The mark: four tiles in ink, amber and stamp blue | [`public/logo.svg`](../../../public/logo.svg), [`public/logo-dark.svg`](../../../public/logo-dark.svg) |
| The app symbol: the mark on an amber tile | [`public/logo-app.svg`](../../../public/logo-app.svg), [`public/apple-touch-icon.png`](../../../public/apple-touch-icon.png) |
| The 16 px favicon with narrower joints | [`public/favicon.svg`](../../../public/favicon.svg) (switches to the dark colours with the system theme) |

Where the repository departs from the canvas, and why:

- **The switch that is on has a dark knob and a line around its track** (`--tr-accent-ink`), so that it reaches 3:1
  in both themes (WCAG 1.4.11); the light amber alone has 2.6:1 on the light surface.
- **Token names carry the prefix `--tr-`.** The canvas names the roles `--bg`, `--accent` and so on. In the app, the
  starter-kit components still read variables of the same names with another meaning (`--accent` is their hover fill),
  so the roles are `--tr-bg`, `--tr-accent` and so on, as on the documentation website. `app.css` points the starter-kit
  variables at the roles. The Tesserarr components read the roles directly; in Tailwind the brand accent is `brand`
  (`bg-brand`, `text-brand-ink`), while `accent` stays the hover fill of the starter-kit components that remain.
- **`favicon.ico` shows the app symbol, not the bare mark.** The ICO file has no dark variant, and the ink tiles of the
  bare mark disappear on a dark tab bar. Browsers that read `favicon.svg` get the mark of the canvas.
- **`apple-touch-icon.png` has square corners.** iOS rounds the icon itself and fills transparent corners with black.
- **Three colours are darker than in the canvas (lighter in dark mode)**, so that the interface reaches WCAG AA. See
  "Contrast" below.

## Contrast

The maintainer decided on 26 November 2026 that the interface meets WCAG AA. Three colours of the canvas (and of
Labelyard) fall short of it, so they change in lightness only; the hue stays.

| Token | Use | Canvas | Repository | Contrast canvas → repository (on bg / surface / sunken) |
| --- | --- | --- | --- | --- |
| `--tr-warn`, light | state text, 13 px | `#b5651b` | `#9f5918` | 3.95 / 4.23 / 3.65 → 4.88 / 5.23 / 4.51 (needs 4.5) |
| `--tr-ok`, light | state text, 13 px | `#2e7a4e` | `#2d784d` | 4.76 / 5.10 / 4.40 → 4.89 / 5.24 / 4.52 (needs 4.5) |
| `--tr-line-strong`, light | border of fields and buttons | `#cfc8ba` | `#8d8678` | 1.51 / 1.62 / 1.40 → 3.29 / 3.52 / 3.04 (needs 3, WCAG 1.4.11) |
| `--tr-line-strong`, dark | border of fields and buttons | `#4a443a` | `#756f65` | 1.88 / 1.73 / 1.57 → 3.63 / 3.34 / 3.03 (needs 3, WCAG 1.4.11) |

Every other text role already reaches 4.5:1 on all three grounds in both themes (the smallest is `--tr-ink-3` on
`--tr-sunken` in dark mode, 4.65:1). `resources/js/lib/tokens.test.ts` computes these ratios for every text role and
the control border on every ground and fails below 4.5:1 or 3:1. The darker border also makes dividers drawn with
`--tr-line-strong` stronger; plain dividers use `--tr-line`, which is unchanged. Labelyard still has the canvas values;
the documentation website (task 5) too.

## Artboards of 0.1.0

Each artboard has its expectation (headings, controls and states) in `e2e/support/artboards/`. The UI task that builds a
view takes it into `gatedViews` (`e2e/support/views.ts`). An expectation lists only what the artboard shows in its
default state. It leaves out the app frame and every section that the canvas marks as a preview of 0.2.0 or later. The
details are in [`spec.ts`](../../../e2e/support/artboards/spec.ts).

| Artboard | Title in the canvas | Drawn for | Expectation |
| --- | --- | --- | --- |
| `Main.dc.html` | `Stil & Logo` | 1440 px | none, this is the style sheet (see above) |
| `Login.dc.html` | `Anmeldung (Desktop)` | 1440 px | [`login.ts`](../../../e2e/support/artboards/login.ts) |
| `Login-Phone.dc.html` | `Anmeldung (Handy)` | 390 × 844 | [`login-phone.ts`](../../../e2e/support/artboards/login-phone.ts) |
| `Invite-Phone.dc.html` | `Einladung einlösen (Handy, 5 Schritte)` | 390 × 844 | [`invite-phone.ts`](../../../e2e/support/artboards/invite-phone.ts) |
| `Dashboard.dc.html` | `Startseite Betreiber` | 1440 px | [`dashboard.ts`](../../../e2e/support/artboards/dashboard.ts) |
| `Dashboard-Phone.dc.html` | `Startseite (Handy)` | 390 × 844 | [`dashboard-phone.ts`](../../../e2e/support/artboards/dashboard-phone.ts) |
| `Menu-Phone.dc.html` | `Menü (Handy)` | 390 × 844 | [`menu-phone.ts`](../../../e2e/support/artboards/menu-phone.ts) |
| `Status.dc.html` | `Status & Verbindungen (live)` | 1440 px | [`status.ts`](../../../e2e/support/artboards/status.ts) |
| `Status-Phone.dc.html` | `Status (Handy)` | 390 × 844 | [`status-phone.ts`](../../../e2e/support/artboards/status-phone.ts) |
| `Connections.dc.html` | `Verbindungen (Übersicht)` | 1440 px | [`connections.ts`](../../../e2e/support/artboards/connections.ts) |
| `Connections-Phone.dc.html` | `Verbindungen (Handy)` | 390 × 844 | [`connections-phone.ts`](../../../e2e/support/artboards/connections-phone.ts) |
| `Connection-Edit.dc.html` | `Verbindung bearbeiten (Sonarr HD)` | 1440 px | [`connection-edit.ts`](../../../e2e/support/artboards/connection-edit.ts) |
| `Connection-Edit-Phone.dc.html` | `Verbindung bearbeiten (Handy)` | 390 × 844 | [`connection-edit-phone.ts`](../../../e2e/support/artboards/connection-edit-phone.ts) |
| `Connection-Edit-Syncthing.dc.html` | `Verbindung bearbeiten (Syncthing Keller)` | 1440 px | [`connection-edit-syncthing.ts`](../../../e2e/support/artboards/connection-edit-syncthing.ts) |
| `Satellites.dc.html` | `Satelliten` | 1440 px | [`satellites.ts`](../../../e2e/support/artboards/satellites.ts) |
| `Setup.dc.html` | `Einrichtung (Assistent)` | 1440 px | [`setup.ts`](../../../e2e/support/artboards/setup.ts) |
| `Setup-Phone.dc.html` | `Einrichtung (Handy)` | 390 × 844 | [`setup-phone.ts`](../../../e2e/support/artboards/setup-phone.ts) |
| `Shares.dc.html` | `Medienfreigaben & Freigaben` | 1440 px | [`shares.ts`](../../../e2e/support/artboards/shares.ts) |
| `Catalog.dc.html` | `Katalog (lesend)` | 1440 px | [`catalog.ts`](../../../e2e/support/artboards/catalog.ts) |
| `Catalog-Phone.dc.html` | `Katalog (Handy)` | 390 × 844 | [`catalog-phone.ts`](../../../e2e/support/artboards/catalog-phone.ts) |
| `Friend-Home.dc.html` | `Sicht eines Freundes (Rolle Nutzer)` | 1440 px | [`friend-home.ts`](../../../e2e/support/artboards/friend-home.ts) |
| `Friend-Home-Phone.dc.html` | `Sicht eines Freundes (Handy)` | 390 × 844 | [`friend-home-phone.ts`](../../../e2e/support/artboards/friend-home-phone.ts) |
| `Users.dc.html` | `Nutzer` | 1440 px | [`users.ts`](../../../e2e/support/artboards/users.ts) |
| `Users-Phone.dc.html` | `Nutzer (Handy)` | 390 × 844 | [`users-phone.ts`](../../../e2e/support/artboards/users-phone.ts) |
| `User-Detail.dc.html` | `Nutzer: Sam` | 1440 px | [`user-detail.ts`](../../../e2e/support/artboards/user-detail.ts) |
| `Roles.dc.html` | `Rollen & Rechte` | 1440 px | [`roles.ts`](../../../e2e/support/artboards/roles.ts) |
| `Tokens.dc.html` | `API-Token` | 1440 px | [`tokens.ts`](../../../e2e/support/artboards/tokens.ts) |
| `Account.dc.html` | `Mein Konto` | 1440 px | [`account.ts`](../../../e2e/support/artboards/account.ts) |
| `Account-Phone.dc.html` | `Mein Konto (Handy)` | 390 × 844 | [`account-phone.ts`](../../../e2e/support/artboards/account-phone.ts) |
| `Settings-Auth.dc.html` | `Einstellungen: Anmeldung` | 1440 px | [`settings-auth.ts`](../../../e2e/support/artboards/settings-auth.ts) |
| `Settings-General.dc.html` | `Einstellungen: Allgemein` | 1440 px | [`settings-general.ts`](../../../e2e/support/artboards/settings-general.ts) |
| `Settings-General-Phone.dc.html` | `Einstellungen: Allgemein (Handy)` | 390 × 844 | [`settings-general-phone.ts`](../../../e2e/support/artboards/settings-general-phone.ts) |
| `Audit.dc.html` | `Protokoll` | 1440 px | [`audit.ts`](../../../e2e/support/artboards/audit.ts) |
| `Connections-Open.dc.html` | `Verbindungen mit Öffnen` | 1440 px | [`connections-open.ts`](../../../e2e/support/artboards/connections-open.ts) |
| `Status-Open.dc.html` | `Status mit Öffnen` | 1440 px | [`status-open.ts`](../../../e2e/support/artboards/status-open.ts) |
| `Connection-Edit-External.dc.html` | `Verbindung bearbeiten: Externe Adresse` | 1440 px | [`connection-edit-external.ts`](../../../e2e/support/artboards/connection-edit-external.ts) |
| `Catalog-PlexLibrary-Open.dc.html` | `Katalog: Plex-Bibliothek öffnen` | 1440 px | [`catalog-plex-open.ts`](../../../e2e/support/artboards/catalog-plex-open.ts) |
| `Friend-Share-OpenInPlex.dc.html` | `Freundesicht: In Plex öffnen` | 1440 px | [`friend-share-open.ts`](../../../e2e/support/artboards/friend-share-open.ts) |
| `Open-Links-Phone.dc.html` | `Öffnen-Links, Handy` | 390 × 844 | [`open-links-phone.ts`](../../../e2e/support/artboards/open-links-phone.ts) |

`Connection-Edit-Syncthing.dc.html` has no preview mark in its title, so it belongs to 0.1.0, but several of its
sections carry the badge `Vorschau 0.2.0`: provisioning, coupled devices, the tabs `Geräte`, `Einstellungen` and
`Ignorieren` and the device and folder dialogs. Those sections are not part of 0.1.0; the expectation leaves them out,
and the task that builds the view does not build them either.

When an artboard shows something only in one state (the list when there is content, the hint when there is none), the
expectation keeps it out of `expect` and lists it under `inState`, because the gate checks `expect` again in every
state.

**Every artboard is bound to a page.** `e2e/support/bindings.ts` has one entry for each artboard above: the view that is
held against it (at 390 × 844 with touch for a phone artboard), a spec file that imports it, or a deferral with the
version and the place where it is recorded. What a view leaves out of an expectation is named there too, with its
version and reference. `e2e/artboard-binding.spec.ts` turns red for an artboard without an entry, an unnamed gap, a
stale omission and an expired deferral, so the table above cannot drift from what the gate checks. The magnifier
`Suche öffnen` of the phone top bar (`Catalog-Phone`, `Status-Phone`) is built (issue #285).

The top bar of the phone puts the logo and the title in the middle, as the artboards draw it (menu left, logo and title
centred, magnifier and live sign right); a width of 1fr on both sides keeps the middle in the middle whatever the right
group holds.

The plan used working names for some artboards; the canvas names are the ones above.

| Working name in the plan | Artboard |
| --- | --- |
| `Friend-View.dc.html` | `Friend-Home.dc.html` |
| `Invite-Mobile.dc.html` | `Invite-Phone.dc.html` |
| `MediaShares-Grants.dc.html` | `Shares.dc.html` |
| `Settings-SignIn.dc.html` | `Settings-Auth.dc.html` |
| `Status-Mobile.dc.html` | `Status-Phone.dc.html` |
| `Style.dc.html` | `Main.dc.html` |

## Artboards of later versions

The canvas also holds previews of later versions. They have no expectation for 0.1.0 and are not part of its
approval.

| Artboard | Title in the canvas | Version |
| --- | --- | --- |
| `Syncthing-Instances.dc.html` | `Syncthing-Instanzen` | 0.2.0 |
| `Syncthing-Instances-Phone.dc.html` | `Syncthing-Instanzen (Handy)` | 0.2.0 |
| `Syncthing-Transfers.dc.html` | `Syncthing-Übertragungen` | 0.2.0 |
| `Syncthing-Transfers-Phone.dc.html` | `Übertragungen (Handy)` | 0.2.0 |
| `Syncthing-Setup.dc.html` | `Syncthing einrichten` | 0.2.0 |
| `Syncthing-Setup-Phone.dc.html` | `Syncthing einrichten (Handy)` | 0.2.0 |
| `Connection-Edit-Transfer.dc.html` | `Verbindung bearbeiten (Syncthing Transfer)` | 0.2.0 |
| `Connection-Edit-Relay.dc.html` | `Verbindung bearbeiten (Syncthing-Relay)` | 0.2.0 |
| `Groups.dc.html` | `Nutzergruppen` | 0.2.0 |
| `Groups-Phone.dc.html` | `Nutzergruppen (Handy)` | 0.2.0 |
| `Group-Detail.dc.html` | `Nutzergruppe bearbeiten` | 0.2.0 |
| `Arr-Setup.dc.html` | `Sonarr, Radarr und Prowlarr anbinden` | 0.3.0 |
| `Arr-Setup-Phone.dc.html` | `Sonarr und Radarr anbinden (Handy)` | 0.3.0 |
| `Linked-Instances.dc.html` | `Verknüpfte Tesserarr-Instanzen` | 0.4.0 |
| `Linked-Instances-Phone.dc.html` | `Verknüpfte Instanzen (Handy)` | 0.4.0 |
| `Linked-Instance-Detail.dc.html` | `Verknüpfte Instanz` | 0.4.0 |
| `Linked-Instance-Detail-Phone.dc.html` | `Verknüpfte Instanz (Handy)` | 0.4.0 |
| `Instance-Link.dc.html` | `Tesserarr eines Freundes verknüpfen` | 0.4.0 |
| `Instance-Link-Phone.dc.html` | `Tesserarr verknüpfen (Handy)` | 0.4.0 |
| `Instance-Consent.dc.html` | `Freigabe bei der anderen Instanz` | 0.4.0 |
| `Instance-Consent-Phone.dc.html` | `Freigabe bei der anderen Instanz (Handy)` | 0.4.0 |

## Left out of the start page and the status page

The artboards `Dashboard`, `Dashboard-Phone`, `Status` and `Status-Phone` show parts that belong to a later version.
The pages of 0.1.0 do not draw them; each is named here with the version that adds it and where that version is set.

| Part | Artboard | Version | Source of the version, why not earlier |
| --- | --- | --- | --- |
| `Braucht Aufmerksamkeit` (a list of what needs a decision, with a collapsible) | Dashboard, Dashboard-Phone | 0.4.0 | The artboard itself is marked `Vorschau 0.4.0`. It lists version warnings (0.2.0) and linked instances (0.4.0), so it needs the later of the two. |
| The banner `N Dienste veraltet` and the version column against the latest release | Dashboard, Status | 0.2.0 | `README.md`, roadmap: "Version check for all connections, with a notice when one is outdated (0.2.0)". |
| `Verknüpfte Instanzen` and its entries in `Braucht Aufmerksamkeit` | Dashboard | 0.4.0 | The artboard is marked `Vorschau 0.4.0`; linking instances is the work of 0.4.0 (list of artboards above). |

## Deliberately different on the start page and the status page

These differ from the artboards on purpose and no later version is planned for them.

| Part | Artboard | What the page does instead, and why |
| --- | --- | --- |
| The summary of the last self-test | Status | The page shows the command and the link to the self-test. A run is not stored, so there is no last result to summarise; storing it is a change of the self-test, not of this page. |
| The role of an invitation in its row | Dashboard, Dashboard-Phone | The row names the maker, the time left and the origin. An invitation carries no role in the data model (it grants access or recovery). |
| The address of a service and the column `Aktion` with a button per row | Status | The page lists the link `Öffnen` and no address: the address stays on the page of the connection, where it is edited. A button per row would test one service, which that page does. |
