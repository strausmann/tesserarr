{{-- SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}
{{--
    The layout of the framework's status pages (404, 403, 419, 429, 500, 503 ...), replaced so that they paint under
    the Content Security Policy (ADR-0023): the framework's own page carries two inline style elements without a
    nonce, which the policy refuses, and would show as bare text. This one has a single small style element with the
    nonce of the request, and no other asset.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light dark">

        <title>@yield('title')</title>

        <style nonce="{{ App\Http\Security\SecurityHeaders::nonce(request()) }}">
            html { color-scheme: light dark; }
            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
                line-height: 1.5;
            }
            main { display: flex; align-items: center; padding: 0 1rem; }
            h1 { margin: 0; padding-right: 1rem; font-size: 1.125rem; font-weight: 600; border-right: 1px solid currentColor; }
            p { margin: 0; padding-left: 1rem; font-size: 1.125rem; }
        </style>
    </head>
    <body>
        <main role="main">
            <h1>@yield('code')</h1>
            <p>@yield('message')</p>
        </main>
    </body>
</html>
