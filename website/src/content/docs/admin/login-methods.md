---
title: Sign-in methods
description: Which sign-in methods exist, how they bind to accounts and how far an upstream second factor is trusted.
---

You switch OpenID Connect (several providers in parallel), Plex and the header sign-in of a forward-auth proxy (Authelia,
oauth2-proxy and similar, decision record 0010) on or off; passkey and user name with password are always on, this
version has no switch for them. Every method signs in an existing account; none creates one (decision record 0004).

**Second factor of an upstream provider.** Per method you choose (decision record 0015):

| Setting | For |
| --- | --- |
| Ask for Tesserarr's own second factor | every method |
| Trust the upstream sign-in | every method |
| Trust it when proven (`amr` in the ID token of this sign-in) | OpenID Connect |

"When proven" reads only the `amr` claim of the current ID token and checks `auth_time` against `max_age`; a missing
claim counts as not proven.

## Taking a method away from accounts

Some of your changes take a way to sign in from accounts that hold it: **removing an OIDC provider**, **switching an
OIDC provider off** and **switching Plex or the header sign-in off** (decision record 0025). Each is **refused while an
account would be left without any way to sign in that works now**, and the refusal says how many accounts: "Accounts
that would be left without a way to sign in: 3". Nothing is changed and the refusal is logged as denied with that
number (never the accounts).

- **What counts as a way in** is what the account's own page counts when its holder removes a passkey or unlinks an
  identity: a set password, a passkey, an identity at an enabled provider, Plex or the header sign-in (an identity
  only while its method is on). A way that a recovery switched off counts for nothing until its holder allows it again
  (decision record 0037), and the new way of a recovery that still waits for the second factor counts only when the
  account has no other. An account that has no working way
  in already is not counted: the change takes nothing from it.
- **Locked accounts are not counted.** A locked account cannot sign in whatever you do, and unlocking it is your own
  act: after unlocking an account that has no way left, issue it a [recovery invitation](/tesserarr/admin/invitations/).
- **What to do when it is refused:** let the accounts connect another way (a passkey, a password, another provider),
  or issue each a recovery invitation (on its detail page under *Users*, section "Sign-in methods", or with
  `tesserarr:invite:recovery`), then try again. Switching things on is never refused.
- Two administrators acting at the same moment cannot undo this between them: of two changes that together would leave
  an account without a way in, one is applied and the other refused.
- **What is not checked,** because Tesserarr cannot see it from the settings: a wrong client secret, scopes or issuer of a
  provider (the issuer and client ID are locked while identities exist), the environment variables of the header
  sign-in (secret, proxy addresses, the subject header: a new one starts a new namespace, nobody signed in before is known
  any more), `TESSERARR_PASSKEY_RP_ID` and a changed `APP_URL` (passkeys are bound to the host). Check them against the
  [configuration](/tesserarr/install/configuration/) before you change them, and keep a second way in for your own account.
- There is **no command-line path** that removes a method, so nothing needs an exception there. The operator's
  last resort, [resetting a factor](/tesserarr/admin/mfa-and-recovery/#when-someone-lost-their-device), is exempt on
  purpose: it issues the account a recovery invitation in the same step, so the account always has a way back.

## Password and passkey

Both are always on: there is no switch for them in the interface or on the command line. A switched-off method (Plex,
the header sign-in, a provider) answers 403 for every name alike, so nobody learns which accounts exist; the sign-in page
and the invitation show only the methods that are on.

- **Password:** the sign-in name is the user name or a **confirmed** account address. Every attempt checks one password
  hash (a placeholder of the same cost when no account matches) and takes at least the sign-in timebox
  (`TESSERARR_SIGN_IN_TIMEBOX_MS`). Limits answered with "too many attempts": 5 a minute for one typed name from one address,
  20 an hour for one typed name, 30 a minute per address. Besides, an account allows 5 attempts a minute from one address
  (a successful sign-in starts that minute over) and 20 failed attempts an hour, across its user name and its address,
  counted before the password is checked; past that it fails like a wrong password, even with the right one, until the
  hour has passed. So the limit of one name never shows which address belongs to it. The first time an hour is used up,
  the audit log notes it and the holder gets a mail (encrypted with their PGP key, if any): password sign-in is paused
  until that time; an account with a passkey is told that it still works. Without a confirmed address there is only the audit entry.
  No limit key contains a name or an address: they are HMACs with the blind index key.
- **Passkey:** user verification is required (fingerprint, face, PIN), the credential is discoverable, so no name is
  typed. Passkeys are bound to `TESSERARR_PASSKEY_RP_ID` (default: the host of `APP_URL`).

## OpenID Connect

Under **Settings → Sign-in → OIDC providers** you add any number of providers in parallel. Each enabled provider gets
its own button on the sign-in page and on the invitation page, with its display name and, if you upload one, its logo,
in the order you set. A switched-off provider shows no button and its sign-ins are refused; the accounts keep their
identities, so switching it on again works at once. Removing a provider removes its identities too. Both are
[refused while an account would be left without a way to sign in](#taking-a-method-away-from-accounts).

**The logo** is uploaded on the provider's form once it is saved: a PNG, JPEG or WebP image of at most 256 KiB and
1024 × 1024 pixels. Tesserarr recognises the type by the content of the file, not by its name; SVG is not accepted (an
SVG can carry script). Tesserarr keeps the logo in its database and serves it itself, so the sign-in page asks no other
site, and the database backup includes it. A new logo replaces the old one; "Remove the logo" brings back the neutral
symbol.

**Register Tesserarr at the provider** as a confidential client with the authorization code flow and enter:

- the **issuer** exactly as the provider names itself in its discovery document (`issuer`), for example
  `https://auth.example.org/application/o/tesserarr/` (authentik), `https://auth.example.org` (Authelia),
  `https://sso.example.org/realms/home` (Keycloak), `https://login.microsoftonline.com/<tenant-id>/v2.0` (Entra ID, the
  tenant-specific address, never `common`), `https://zitadel.example.org` (Zitadel);
- the **redirect address** the form shows, `https://<APP_URL host>/auth/oidc/<short name>/callback`. It contains the
  short name: when you rename it, change it at the provider as well. The identities stay with the provider (they name
  its internal id, not the short name);
- client ID and client secret. The secret is stored encrypted and never shown again; leave the field empty to keep it. A stored secret belongs to its
  issuer: when the issuer changes, enter the secret again.

Adding or removing a provider, and changing its issuer, client ID, second-factor trust, `max_age` or automatic
assignment, needs a fresh second factor of your own; each such change is logged with its old and new value (never the secret). **Issuer and
client ID are fixed while accounts are connected through the provider:** an identity is the provider plus the `sub` it
issued, and another issuer could send the same `sub` for a different person. To move to another IdP, add it as a new
provider and switch the old one off.

If another operator changed a provider after your page showed it, your change is refused and nothing is saved: reload
the page and make it again.

Tesserarr uses the code flow with PKCE (S256), a nonce and a state per provider in the session, sends `max_age`, accepts
only ID tokens signed with an asymmetric algorithm the provider announces (never `none`, never the client secret) and
checks issuer, audience, expiry and nonce with 60 seconds of clock leeway. The provider has to return the `nonce` of
the request in the ID token, as OpenID Connect requires: a token without it is refused. A token for several audiences must name
Tesserarr's client ID as its authorised party (`azp`), and an `azp` that is present must be that client ID. It reads everything from the ID token of the
token endpoint, nothing from the callback address and nothing from the userinfo endpoint. 20 sign-in starts a minute per
address are allowed.

**A provider on your own network.** Tesserarr fetches the discovery document, the keys and the tokens itself, so it only
connects over https and only to public addresses. Name a provider whose host resolves to a private address (for example
an authentik next to Tesserarr) in `TESSERARR_OIDC_PRIVATE_HOSTS` by its host name
([configuration](/tesserarr/install/configuration/)). The setting belongs to whoever runs the container, so an account in
the app cannot point the server at the own network. The connection is pinned to the address that was checked, and
redirects are not followed.

**Second factor per provider.** Each provider has its own trust setting; the one of the provider that signed the
session in counts. "Trust if proven" works with authentik, Authelia and Keycloak (with the mapper "Authentication Method
Reference (AMR)"), Entra ID (add `amr` and `auth_time` as optional claims of the ID token in the app registration) and,
with a reservation, Zitadel. Authelia and oauth2-proxy can also sit in front as a header sign-in; that is a different
method ([below](#header-sign-in-behind-a-forward-auth-proxy)) and has no `amr`. Whatever the trust setting, an account with administrative rights always
needs a second factor of its own. "Ask for Tesserarr's own second factor" asks every account that has one, whether
or not it is mandatory; it does not make an account without a factor set one up
([who needs a second factor](/tesserarr/admin/mfa-and-recovery/#who-needs-a-second-factor)).

### Automatic assignment by the confirmed address

Off by default, per provider. When it is on, a sign-in with an identity Tesserarr does not know yet is bound to an
existing account if, and only if:

- the ID token says `email_verified: true` (a JSON boolean; the text "true" does not count) and names an address;
- exactly that address is the **confirmed** account address of one account (an address only entered, or the address a
  provider reported on another identity, does not count);
- the account holds no administrative permission, from any role (such accounts are only ever linked by hand);
- the account is not locked and has a second factor of its own (passkey or authenticator app);
- the account has no identity at this provider with another subject (then the sign-in is refused and logged as
  `identity.auto_link_conflict`: the address may have been given to someone else, or it is a takeover attempt).

Every such assignment is logged (`identity.auto_linked`, with the provider) and mailed to the confirmed address. Until
the account proves its own second factor in a session of that identity, every sign-in through it asks for that factor,
whatever the trust setting says. If the account loses that factor before (its holder removes it, or an operator resets
it after a lost device), the identity cannot set up a new one: sign-ins through it are refused and logged as
`identity.auto_link_refused`, and an open session of it is signed out. The account sets up a factor another way; after
that, the identity asks for it again. The account address is never changed by a sign-in.

Whoever controls an address at the provider can sign in to the account with that address. Only switch the option on
for providers that confirm addresses reliably. Entra ID sends no `email_verified`, so the option has no effect there.

### Accounts without a password

An account that signs in with OIDC only has no password to confirm setting up its first second factor. The sign-in
itself counts instead: within five minutes of a fresh sign-in (its `auth_time` within the provider's `max_age`), the
dialog offers "Confirm with this sign-in", once, and only to set up the first passkey or authenticator app, only in that
session. Afterwards the new factor confirms everything else.

Administrators do not get Tesserarr's trust in the provider: an administrator who signs in with OIDC only needs a
provider that sends `auth_time` for this one confirmation. Without it there is no "Confirm with this sign-in", and the
operator has to reset the account's second factor.

## Plex

People sign in with their Plex account: **Sign in with Plex** on the sign-in page and on the invitation page. Switch it
on under **Settings → Sign-in → Plex**. It is off until you do.

How it works: Tesserarr asks plex.tv for a one-time PIN, sends the browser to plex.tv to approve it, and asks once more
when the browser comes back. The PIN lives in the session of the browser that started it, works once, and runs out at
the time plex.tv reports (never later than an hour). Tesserarr knows a person by the **number of their Plex account**,
not by their name: a name can be changed and handed to somebody else. The Plex token is used for that one question and
dropped; it is not stored, not logged and not shown anywhere.

- Plex only signs in an account that exists, or redeems an invitation. It never creates an account without one, and it
  never links to an account by address: Plex's address is not one Tesserarr has confirmed.
- Starting a sign-in is limited to ten a minute per address.
- Requests to plex.tv go through the same guarded client as OIDC: https only, no redirects, no proxy from the
  environment, five seconds to connect and ten in all, at most 1 MiB of answer. A host name listed in
  `TESSERARR_OIDC_PRIVATE_HOSTS` is also allowed to resolve to a private address, for `plex.tv` too; do not list it.
- **Second factor.** Plex tells Tesserarr nothing about how the person signed in, so only two settings exist: **ask
  for Tesserarr's own second factor** (the default) and **trust the Plex sign-in**. "Trust if proven" is not offered.
  Accounts with administrative rights always need a second factor of their own, whatever you choose: the trust
  applies to ordinary accounts only, for every upstream method (OIDC, Plex, header).
- Switching Plex on and changing the trust ask for a fresh second factor; switching it off does not, but it is
  [refused while an account depends on it](#taking-a-method-away-from-accounts).
- **Accounts without a password.** An account that signs in with Plex only has no password to confirm setting up its
  first second factor. A fresh Plex approval counts instead, once ("Confirm with this sign-in"): the PIN was started
  in this session, the approval came at most ten minutes later, and the confirmation is made within five minutes of the
  moment Tesserarr saw the approval (its own clock; Plex sends no `auth_time`). It only sets up the first passkey or
  authenticator app, only for an account with no password and no factor, only through an identity that was invited or
  linked by hand (never one bound by auto-link), and never when linking. The holder gets an email, if the account has
  a confirmed address, and the log records `mfa.bootstrap.plex`. "Fresh" means "an approval was just completed in this
  browser", not "signed in at Plex again": the approval page uses the session plex.tv may already hold.
- **A foreign PIN.** Anyone who approves a code somebody else started signs that other browser in. For an account with
  a second factor of its own, where Tesserarr asks for it (the default, and always for administrators), that is not
  enough on its own. It is enough for an ordinary account under "trust the Plex sign-in", for an ordinary account that
  has no factor and needs none, and for the first factor of an account without a password and without a factor. Say
  so to the people who sign in with Plex: approve only a code you started yourself, and set up a second factor.

## Header sign-in behind a forward-auth proxy

If a guard already stands in front of Tesserarr (Pangolin, authentik, tinyauth, Authelia, oauth2-proxy,
traefik-forward-auth), people can come in with **its** sign-in instead of signing in a second time. Switch it on under
**Settings → Sign-in → Header sign-in**. It is off until you do, and it only switches on when the shared secret below is
set.

**How it works.** The guard signs the visitor in and forwards the request to `/auth/header` with identity headers. Tesserarr
reads those headers only when **both** hold:

1. the peer that opened the connection is one of `TESSERARR_HEADER_AUTH_PROXIES`. Tesserarr looks at the address of the
   connection itself (`REMOTE_ADDR`), never at `X-Forwarded-For` or any other header a client can write;
2. the request carries the shared secret in the header named by `TESSERARR_HEADER_AUTH_SECRET_HEADER` (default
   `X-Tesserarr-Header-Auth`).

A request that fails either test gets the generic "did not work" answer, and the identity headers are never looked at.
The log notes only a reason word (`header_untrusted_peer`, `header_missing_secret`, `header_bad_secret`, …), never the
address, the name or the secret.

| Variable | Meaning |
| --- | --- |
| `TESSERARR_HEADER_AUTH_SECRET` | The shared secret, **at least 32 bytes** (`openssl rand -hex 32` makes 64). Tesserarr does not start with a shorter one and names the variable and the minimum in the message. Not set: the method cannot be switched on. |
| `TESSERARR_HEADER_AUTH_SECRET_HEADER` | The header that carries the secret (default `X-Tesserarr-Header-Auth`). |
| `TESSERARR_HEADER_AUTH_PROXIES` | The addresses or networks of the guard, comma-separated (`192.0.2.5`, `192.0.2.0/24`). Empty trusts nobody. |
| `TESSERARR_HEADER_AUTH_PRESET` | The header names of your guard (table below). Default `pangolin`. |
| `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`, `_NAME`, `_EMAIL` | Override a single header name when your setup differs from the preset (the subject header: at most 57 characters). |

**Per guard.** The guard must **add the secret itself** and **drop every identity header a client sent** before it adds
its own. Otherwise anybody who reaches the guard's address could claim to be somebody else.

| Preset | Header for the person | Immutable? | Where the secret goes |
| --- | --- | --- | --- |
| `pangolin` | `Remote-User-Id` (name `Remote-Name`, address `Remote-Email`) | yes | the resource's custom request headers |
| `authentik` | `X-authentik-uid` | yes | the proxy provider's additional headers |
| `tinyauth` | `Remote-Sub` | yes | the reverse proxy's `headers` on the forwarded request |
| `authelia` | `Remote-User` | **no** | the reverse proxy's `headers` on the forwarded request |
| `oauth2-proxy` | `X-Auth-Request-Preferred-Username` | **no** | the reverse proxy's `headers` on the forwarded request |
| `traefik-forward-auth` | `X-Forwarded-User` | **no** | the reverse proxy's `headers` on the forwarded request |

**A guard without an immutable identifier has to be named on purpose.** With `authelia`, `oauth2-proxy` or
`traefik-forward-auth` and a shared secret set, Tesserarr does not start until `TESSERARR_HEADER_AUTH_HEADER_SUBJECT`
is set. `docker compose logs` names the variable and the header of the preset. Name a header that never changes if your
guard can send one; naming the preset's header (for Authelia `TESSERARR_HEADER_AUTH_HEADER_SUBJECT=Remote-User`)
accepts what the warning below describes. An installation that used such a preset has to add this line at the upgrade.
The header is the same, so accounts stay connected.

:::danger[A name that is used again]
Where the person is known by a user name, whoever is given that name later in the guard is signed in to the old account,
with its shares. Before you give a name to somebody else in the guard, lock the old account or remove it under
[Users](/tesserarr/admin/users/).
:::

:::caution[A header that can change]
Pangolin, authentik and tinyauth send an identifier that survives a rename at the guard. Authelia, oauth2-proxy and
traefik-forward-auth send only a user name or an address, and both can change. Tesserarr knows a person by this value:
if it changes, the person is a stranger, needs a new invitation, and the old account stays behind unused. The settings
page shows this warning when the preset has no immutable identifier. If your guard can send an immutable identifier
(an OIDC `sub`), set `TESSERARR_HEADER_AUTH_HEADER_SUBJECT` to it.

The same holds when **you** change the guard. A value means something only under the header it came from, so Tesserarr
stores every identity under that header (`header:<name of the subject header>`). After you switch the preset or the
subject header, nobody who signed in before is known any more and everyone needs a new invitation; this is on purpose.
Otherwise a value of the new source that happens to equal an old subject, say the number `7`, would sign somebody else
into the old account. Switching back brings the old identities back.
:::

:::caution[Underscores in header names]
PHP turns `Remote_User`, `Remote.User` and `Remote-User` into the same variable. A client that reaches the
proxy could therefore smuggle in a header with an underscore or a dot that the proxy does not know to drop. Configure
the proxy to **discard such headers**: nginx drops underscores by default (`underscores_in_headers off`) and, with
`ignore_invalid_headers on`, other invalid names; check what your own proxy does, and keep the secret out of its access
log. The FrankenPHP of the Tesserarr image does not pass an underscore or dot header on (the end-to-end suite checks it
against the built image on every run), but the image is the only supported runtime, and the proxy is the first line: it
also has to **remove every identity header a client sent** under its own spelling before it adds the real ones.

A header sent twice reaches PHP as one value joined with `, `. Tesserarr therefore refuses a subject (and an address)
with a comma in it, and does not start with a shared secret that contains one.

Tesserarr's own limit for the entry (30 requests a minute per address) is keyed on the client address Tesserarr sees:
set `TESSERARR_TRUSTED_PROXIES` to the address of the guard as well as `TESSERARR_HEADER_AUTH_PROXIES`, or every person
behind the guard shares one counter.
:::

**Who may come in.** Only an account that exists, or an invitation. The header sign-in never creates an account on its
own and never links to an account by address; the address the guard sends is kept on the identity for display and is
never written to the account. Display name and the identity's address follow the guard on every sign-in. A display name that arrives with a comma is kept as sent: it is shown, never used to find an account. **A role header
is never read.** Roles stay with Tesserarr.

**Redeeming an invitation.** On the invitation page the button "Continue with your portal sign-in" hands the token to
Tesserarr in the body of a request (never in an address) and sends the browser to `/auth/header`; the token is held in
the session for ten minutes and used once.

**Already signed in.** Any page can send a browser to `/auth/header`, so opening it never changes the account that is
signed in. When the guard names another account, or an invitation is waiting that would make one, Tesserarr asks first
("Switch account?"). "Switch account" ends the session of the first account and signs in the other one; "Stay with this
account" changes nothing. The answer counts for the account that was named: where the guard names another one by
then, the question comes again. For the account that is signed in already, `/auth/header` only leads on: it is not a new
sign-in, so for a fresh one (for example the first second factor below) sign out first. Without a signed-in account
nothing is asked.

**Second factor.** As with Plex there are two settings: ask for Tesserarr's own second factor (the default) or trust the
guard. "Trust if proven" is not offered, a header proves nothing. An account with administrative rights always needs its
own second factor, whatever you choose. With the default, an ordinary account that has a factor is asked for it too.

**First factor for an account that came in only through the guard.** An account without a password and without a
second factor, which comes in only through the guard, sets up its first passkey or authenticator app with a fresh header
sign-in as the proof, under the same rules as for Plex: only within five minutes of a header sign-in of this session,
once ("Confirm with this sign-in"), for the account and the session that signed in, never through an identity that
waits for its own factor, and never when linking. Nothing happens by itself: the proof is used only when the person
presses the button of the confirmation dialog on the "Set up a second factor" page. The holder gets an email, if the
account has a confirmed address (without one nobody is told, and only the log records it), and the log records `mfa.bootstrap.header`. This holds for accounts with
administrative rights too, because they have no other way to a first factor; they still need a factor of their own for
everything else, and the guard's trust never replaces it.

:::caution[Accepted risk]
A header sign-in needs no action by the person: any browser that has an open session at the guard can make the entry
and then press the button. Whoever does so can set up the **first** second factor of that account, and with "second
factor for everybody" switched on lock the real holder out until an operator issues a recovery invitation. The mail and
the log entry are the only warning. The operator accepted this (ruling of 9 December 2026); where it is not acceptable,
leave the guard's own session short and do not let accounts rely on the guard alone.
:::

## The page "Sign-in" in the settings

The page lists, from top to bottom: **Second factor** (the switch for everybody; operators always need one),
**Sign-in methods** (passkey and password, shown as always on and without a switch, see above; Plex and the header
sign-in with their switches), **OIDC providers**, and **Accounts and invitations**.

- **People may store an email address** is the setting `email.allowed`, off until set. Off: Tesserarr accepts no new account
  addresses and never asks for one; the address a provider reports stays stored with its sign-in method. It deletes nothing: addresses already confirmed stay stored and still count (for
  example when OIDC links a sign-in by the confirmed address), and confirmation links already sent (60 minutes) and
  reservations (24 hours) still work. On: an address counts once its link was opened. The switch alone does not make addresses work: while no mail can go
  out (no sending set up, or the mail account needs a new sign-in) the page says so under the switch.
  Changing it, on or off, needs what the mail settings need: the permission `settings.manage` on top of the one for
  this page, and a fresh second factor for the mail settings. Without the permission the switch is locked.
- **Invitations are valid for N days** only shows the setting `invitations.default_days`; you change it in the general
  settings (1 to 90 days, default 7), so that one value has one place.
- One **Save** button saves the second factor and the address switch together; the methods and providers keep their own
  buttons. Every change is in the audit log (`setting.update`, with the key and, for a switch, the value).

## Confirming security changes

Security changes need a fresh second factor of the signed-in account for exactly that change, valid five minutes and
once: adding, renaming or removing a passkey, setting or changing the password, setting up, replacing or removing TOTP,
new recovery codes, changing the confirmed account address, the own PGP key, issuing an API token, and every change of
the mail settings (the sending account, its credentials and the rule for recipients without a key, and whether people may store an email address), adding an OIDC provider and changing its security settings. The mail settings
page itself, the server lookup, the test mail and the steps that finish a sign-in already started need none.

A passkey or a TOTP code confirms; the password only for an account that has neither, and only to set up the first one
or, while it also has no confirmed address, to add the first PGP key.
There is no session-wide "confirm password" any more.

## First run

See [First run](/tesserarr/install/first-run/): while no operator exists, the setup code makes the first one.

## Check it

Before you add an OpenID Connect provider, check that the instance reaches its discovery document:

```bash
docker compose exec web curl -s -o /dev/null -w "%{http_code}\n" https://auth.example.org/.well-known/openid-configuration
```

```text
200
```

`000` means the container cannot reach the provider (name, route or certificate).
