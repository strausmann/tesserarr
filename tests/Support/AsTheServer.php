<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\IncomingRequest;
use Illuminate\Contracts\Http\Kernel;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/** The request as public/index.php builds it: the test client would build the framework's own class. */
function asTheServerBuildsIt(string $method, string $uri, string $content, array $server = []): Response
{
    $symfony = SymfonyRequest::create($uri, $method, server: $server + [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($content),
    ], content: $content);

    return app(Kernel::class)->handle(IncomingRequest::createFromBase($symfony));
}
