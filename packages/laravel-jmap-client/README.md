<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: MIT
-->

# strausmann/laravel-jmap-client

A small JMAP client for **sending** mail from a Laravel application, written for
[Tesserarr](https://github.com/strausmann/tesserarr) and kept free of anything Tesserarr-specific. MIT licensed.

It covers three things:

- **Sending** ([RFC 8620](https://www.rfc-editor.org/rfc/rfc8620), [RFC 8621](https://www.rfc-editor.org/rfc/rfc8621)):
  read the session, upload the message as a blob, then `Email/import` into Drafts and `EmailSubmission/set` in one
  request, with `onSuccessUpdateEmail` moving the message to Sent. As a Laravel mail transport (`'transport' => 'jmap'`).
- **Discovery**: a PACC document (`ua-auto-config.<domain>`), the SRV record `_jmap._tcp.<domain>`, then
  `https://<domain>/.well-known/jmap`. At most three redirects, https only, no hosts in private networks unless allowed.
- **OAuth sign-in for the sending account**: protected resource metadata ([RFC 9728](https://www.rfc-editor.org/rfc/rfc9728)),
  server metadata ([RFC 8414](https://www.rfc-editor.org/rfc/rfc8414)), dynamic client registration
  ([RFC 7591](https://www.rfc-editor.org/rfc/rfc7591)), the device flow ([RFC 8628](https://www.rfc-editor.org/rfc/rfc8628)),
  the authorization code flow with PKCE ([RFC 7636](https://www.rfc-editor.org/rfc/rfc7636)) and a refresher for
  rotating refresh tokens. Storage is yours: implement `Auth\TokenStore`, with a lock per account.

## Mail transport

```php
// config/mail.php
'mailers' => [
    'jmap' => [
        'transport' => 'jmap',
        'session_url' => env('JMAP_SESSION_URL'),   // https://mail.example.org/.well-known/jmap
        'token' => env('JMAP_TOKEN'),               // a bearer token, or:
        'username' => env('JMAP_USERNAME'),         // HTTP Basic with an app password
        'password' => env('JMAP_PASSWORD'),
        'timeout' => 15,
    ],
],
```

The service provider is discovered automatically.

## What it never does

- It writes no log line. Failures are exceptions (`Exceptions\JmapException` and subclasses) that name a class of
  failure (`$reason`) and never repeat what a server sent: answers of a mail server may name recipients.
- It sends credentials only to the origin of the session; an `apiUrl` or `uploadUrl` on another origin is refused.
- It never reuses a refresh token that was replaced, and never retries after `invalid_grant`.
- It uses no proxy from the environment, decodes no compressed answer and reads at most 4 MiB of one
  (`Exceptions\ResponseRefused`). Discovery refuses the address ranges of `Discovery\AddressRanges`.

## Tests

The tests use recorded answers shaped like the examples of the RFCs and what Stalwart sends; they boot no Laravel
application. In Tesserarr they run as the `Package` test suite.
