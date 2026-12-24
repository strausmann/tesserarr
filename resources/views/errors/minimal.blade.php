{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    The layout of the framework's status pages (404, 403, 419, 429, 500, 503 ...), replaced so that they paint under
    the Content Security Policy (ADR-0023): the framework's own page carries two inline style elements without a
    nonce, which the policy refuses. This one styles itself with a file of this origin (public/error-page.css), which
    also works where Inertia shows an error answer in an iframe that inherits the policy of the page.
    The address is root-relative on purpose: asset() builds it from the host of the request, and for the answer to an
    untrusted host (the 400 of TrustedHosts) that root is empty and the link becomes "http:/error-page.css", which a
    browser reads as another host on an https page.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light dark">

        <title>@yield('title')</title>

        <link rel="stylesheet" href="/error-page.css">
    </head>
    <body>
        <main role="main">
            <h1>@yield('code')</h1>
            <p>@yield('message')</p>
        </main>
    </body>
</html>
