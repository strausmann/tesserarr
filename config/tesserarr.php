<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Security\HstsMaxAge;
use Illuminate\Support\Env;

return [

    /*
    | Reverse proxies whose X-Forwarded-* headers are trusted, as a
    | comma-separated list of addresses or CIDR ranges (ADR-0009). Empty means
    | no proxy is trusted and the peer address is the client address.
    */

    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TESSERARR_TRUSTED_PROXIES', '')),
    ))),

    /*
    | HSTS (Strict-Transport-Security, ADR-0023) is off: nothing is sent unless the operator sets
    | TESSERARR_HSTS_MAX_AGE, the max-age in seconds, and then only on a connection the application recognises as
    | https (behind a proxy that proxy must be in TESSERARR_TRUSTED_PROXIES). 0 sends `max-age=0`, which a browser
    | takes as the withdrawal of what it remembers; empty or not set sends nothing, and so does anything that is not a
    | whole number of seconds (HstsMaxAge: "300s", "-5", "abc"), which the self-test and the log report.
    | Never includeSubDomains, never
    | preload: HSTS holds for the host name on every port and service, and those flags decide for the whole domain.
    */

    'hsts_max_age' => HstsMaxAge::parse(env('TESSERARR_HSTS_MAX_AGE')),

    // What was written, for the warning about a value that is none (self-test check "hsts", the log at boot).
    'hsts_max_age_setting' => env('TESSERARR_HSTS_MAX_AGE'),

    /*
    | Host names the instance answers to besides the host of APP_URL (and
    | localhost / 127.0.0.1 / [::1] for the health check inside the container),
    | comma-separated. A request with any other Host header is refused
    | (TrustHosts, App\Http\TrustedHosts): links in mails are built from
    | APP_URL anyway, never from the request.
    */

    'trusted_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TESSERARR_TRUSTED_HOSTS', '')),
    ))),

    /*
    | The self-test (task 23, `artisan tesserarr:selftest`).
    */

    'selftest' => [
        // Directories `tesserarr:selftest` expects to be writable (logs, cache, sessions, compiled views).
        // bootstrap/cache is not one: the image builds it and keeps it read-only.
        'writable_paths' => [
            storage_path('app'),
            storage_path('framework'),
            storage_path('logs'),
        ],
    ],

    /*
    | Backups written by `artisan tesserarr:migrate` before it migrates
    | (pg_dump, custom format, mode 0600; see backups.keep below). In the
    | container this is a bind mount; see CONTRIBUTING.md.
    */

    'backup' => [
        'dir' => env('TESSERARR_BACKUP_DIR', '/var/lib/tesserarr/backups'),
        'pg_dump' => env('TESSERARR_PG_DUMP', 'pg_dump'),
    ],

    /*
    | The emergency override of the general settings (task 8b): one environment
    | variable per setting, named in App\Settings\SettingKey::env(). A variable
    | that is set wins over what the operator stored and locks the field in the
    | interface; empty means not set. Read here, once, so cached configuration
    | keeps the values (the variable names must match SettingKey::env(); a test
    | checks it). The raw text is read, not env(): env() turns the words
    | true, false and null into booleans and null, which would let an invalid
    | override look like no override. backups.keep is the number of backups tesserarr:migrate keeps
    | (1 to 50).
    */

    'setting_env' => [
        'TESSERARR_DISPLAY_NAME' => Env::getRepository()->get('TESSERARR_DISPLAY_NAME'),
        'TESSERARR_DEFAULT_LOCALE' => Env::getRepository()->get('TESSERARR_DEFAULT_LOCALE'),
        'TZ' => Env::getRepository()->get('TZ'),
        'TESSERARR_PAGE_SIZE' => Env::getRepository()->get('TESSERARR_PAGE_SIZE'),
        'TESSERARR_THEME_DEFAULT' => Env::getRepository()->get('TESSERARR_THEME_DEFAULT'),
        'TESSERARR_INVITATION_DAYS' => Env::getRepository()->get('TESSERARR_INVITATION_DAYS'),
        'TESSERARR_AUDIT_RETENTION_DAYS' => Env::getRepository()->get('TESSERARR_AUDIT_RETENTION_DAYS'),
        'TESSERARR_BACKUP_KEEP' => Env::getRepository()->get('TESSERARR_BACKUP_KEEP'),
    ],

    /*
    | The keys for personal data (task 8a, App\Privacy\PiiKeys): the e-mail
    | addresses of accounts and identities and the PGP keys are encrypted with
    | TESSERARR_PII_KEY (32 bytes, raw or "base64:…", never APP_KEY) and found
    | through an HMAC keyed with TESSERARR_BLIND_INDEX_KEY. The previous keys
    | serve `tesserarr:pii:rotate`. From the environment only (Infisical in
    | production), never from the database; the central instance does not
    | start without them.
    */

    'pii' => [
        'key' => Env::getRepository()->get('TESSERARR_PII_KEY'),
        'previous_keys' => Env::getRepository()->get('TESSERARR_PII_PREVIOUS_KEYS'),
        'blind_index_key' => Env::getRepository()->get('TESSERARR_BLIND_INDEX_KEY'),
        'blind_index_previous_key' => Env::getRepository()->get('TESSERARR_BLIND_INDEX_PREVIOUS_KEY'),
    ],

    /*
    | The most folders the index of one media share takes (App\Indexing\IndexRunner::MAX_ENTRIES). A scan past it
    | fails with `too_many_entries`.
    */
    'index' => [
        'max_entries' => 500_000,
    ],

    /*
    | Whether a newer release of Tesserarr has been published. Off unless
    | TESSERARR_RELEASE_CHECK=true: then the scheduler of the central instance
    | asks GitHub every six hours (artisan tesserarr:release-check) with
    | nothing but the User-Agent "Tesserarr", and keeps the last answer; pages
    | only read it, and the operator sees it under "About". Off, nothing is
    | sent. The timeout is in seconds.
    */

    /*
    | OIDC (task 13). Tesserarr fetches the discovery document, the keys and
    | the tokens of every configured provider itself, so a provider address is
    | a request from the server. Only https, and only to public addresses: a
    | provider on the own network (a host name that resolves to a private,
    | loopback, link-local or CGNAT address) must be named here, comma-
    | separated, by its host name (TESSERARR_OIDC_PRIVATE_HOSTS). The setting
    | belongs to whoever runs the container, not to an account in the app, so
    | a taken-over operator account cannot point the server at the internal
    | network. Timeouts in seconds.
    */

    'oidc' => [
        'private_hosts' => array_values(array_filter(array_map(
            fn (string $host) => strtolower(rtrim(trim($host), '.')),
            explode(',', (string) env('TESSERARR_OIDC_PRIVATE_HOSTS', '')),
        ))),
        'connect_timeout' => 5,
        'timeout' => 10,
        // The largest answer read from a provider (discovery, keys, tokens).
        'max_response_bytes' => 1048576,
    ],

    // Plex sign-in (task 14). The API base is fixed, not an environment
    // variable: nobody who runs the container can point the server elsewhere.
    // Only tests/Feature/Identity/PlexTransportTest moves it, to a local server.
    'plex' => [
        'api_base' => 'https://plex.tv/api/v2',
    ],

    /*
    | Sign-in through the headers of a forward-auth proxy (task 15, Spec 9.2).
    | Everything here comes from the environment of whoever runs the
    | container, never from the database: an account of the app must not be
    | able to widen who may speak for the portal.
    |
    | - secret: TESSERARR_HEADER_AUTH_SECRET, at least 32 bytes. The proxy adds
    |   it as the header named by secret_header; without it, or with the wrong
    |   one, no identity header is read. Empty means the method is not set up.
    | - proxies: TESSERARR_HEADER_AUTH_PROXIES, comma-separated addresses or
    |   CIDR ranges of the proxies. Only the direct peer of the connection
    |   (REMOTE_ADDR) counts, never X-Forwarded-For.
    | - preset: TESSERARR_HEADER_AUTH_PRESET names the portal (see
    |   App\Identity\Header\HeaderPresets); the header names can be set one by
    |   one and win over the preset. A role header is never read (Spec 9.4).
    */

    'header_auth' => [
        'secret' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_SECRET'),
        'secret_header' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_SECRET_HEADER'),
        'proxies' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) Env::getRepository()->get('TESSERARR_HEADER_AUTH_PROXIES')),
        ))),
        'preset' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_PRESET'),
        'headers' => [
            'subject' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_HEADER_SUBJECT'),
            'name' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_HEADER_NAME'),
            'email' => Env::getRepository()->get('TESSERARR_HEADER_AUTH_HEADER_EMAIL'),
        ],
    ],

    /*
    | The satellite role (task 18, TESSERARR_ROLE=satellite): where it dials
    | out to and how it signs in. From the environment of whoever runs the
    | container, raw text (see App\Satellites\Agent\AgentSettings, which checks
    | it and never repeats a value in a message).
    |
    | - central_url: TESSERARR_CENTRAL_URL, https only (plain http for a
    |   loopback address, for development and tests).
    | - token / token_file: TESSERARR_SATELLITE_TOKEN or, recommended,
    |   TESSERARR_SATELLITE_TOKEN_FILE (a Docker secret: environment variables
    |   show in container listings). Not both. Only ever sent as
    |   `Authorization: Bearer`, never in a URL.
    | - ca_file: TESSERARR_CENTRAL_CA_FILE, a CA bundle for a central instance
    |   with its own CA. Certificate checking itself cannot be switched off.
    | - syncthing_url: TESSERARR_SATELLITE_SYNCTHING_URL, the only address its Syncthing key may go to.
    | - syncthing_api_key / syncthing_api_key_file: the key of the Syncthing next to
    |   the satellite (task 19), TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE
    |   (recommended) or TESSERARR_SATELLITE_SYNCTHING_API_KEY. Used by the
    |   `syncthing_check` and `syncthing_folders` jobs and never sent anywhere else.
    | - roots: TESSERARR_SATELLITE_ROOTS, `name=/path,name=/path`: the folders
    |   this satellite may read, the second barrier next to the central check.
    | - health_file: written after each answered heartbeat and removed when one
    |   fails; the container HEALTHCHECK reads it (the satellite has no port).
    */

    'satellite' => [
        'central_url' => Env::getRepository()->get('TESSERARR_CENTRAL_URL'),
        'token' => Env::getRepository()->get('TESSERARR_SATELLITE_TOKEN'),
        'token_file' => Env::getRepository()->get('TESSERARR_SATELLITE_TOKEN_FILE'),
        'ca_file' => Env::getRepository()->get('TESSERARR_CENTRAL_CA_FILE'),
        'roots' => Env::getRepository()->get('TESSERARR_SATELLITE_ROOTS'),
        'syncthing_url' => Env::getRepository()->get('TESSERARR_SATELLITE_SYNCTHING_URL'),
        'syncthing_api_key' => Env::getRepository()->get('TESSERARR_SATELLITE_SYNCTHING_API_KEY'),
        'syncthing_api_key_file' => Env::getRepository()->get('TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE'),
        'health_file' => '/tmp/tesserarr-satellite-ok',
    ],

    /*
    | The folders a media share may be created in (task 22b). TESSERARR_SHARE_ROOTS,
    | `/path,/path`: when set, the real path of every share made from a Plex library
    | and of every share made by hand has to be equal to or below one of them.
    | Empty (the default) puts no limit; the forbidden system folders always apply.
    */

    'share_roots' => Env::getRepository()->get('TESSERARR_SHARE_ROOTS'),

    /*
    | A new password is checked against known data breaches: the first five characters
    | of its SHA-1 hash go to api.pwnedpasswords.com, never the password itself. A
    | service that does not answer in `timeout` seconds stops no password.
    | TESSERARR_PASSWORD_BREACH_CHECK=false sends nothing.
    */

    'password_breach_check' => [
        'enabled' => (bool) env('TESSERARR_PASSWORD_BREACH_CHECK', true),
        'timeout' => 5,
    ],

    'release_check' => [
        'enabled' => (bool) env('TESSERARR_RELEASE_CHECK', false),
        'url' => env('TESSERARR_RELEASE_CHECK_URL', 'https://api.github.com/repos/strausmann/tesserarr/releases/latest'),
        'timeout' => (int) env('TESSERARR_RELEASE_CHECK_TIMEOUT', 5),
        'releases' => 'https://github.com/strausmann/tesserarr/releases/tag/',
    ],

];
