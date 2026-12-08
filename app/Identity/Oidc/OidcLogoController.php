<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the logo of an OIDC provider (operator ruling 08.12.2026) to
 * anybody: the sign-in and invitation pages show it before anyone signed
 * in. Public by design, the address is the SHA-256 of the image
 * (OidcProviderLogos).
 *
 * - The stored type (PNG, JPEG or WebP, checked on upload), never sniffed:
 *   `X-Content-Type-Options: nosniff`.
 * - A sandbox without any source (`Content-Security-Policy`), in case a
 *   browser ever renders the answer as a document.
 * - Cached for a year and immutable: a new logo has a new address.
 * - A file name made by the server (`logo.<ext>`), shown inline.
 */
final class OidcLogoController extends Controller
{
    public function __invoke(string $hash, OidcProviderLogos $logos): Response
    {
        $logo = $logos->find($hash) ?? abort(404);

        return response($logo['bytes'], 200, [
            'Content-Type' => $logo['type'],
            'Content-Length' => (string) strlen($logo['bytes']),
            'Content-Disposition' => 'inline; filename=logo.'.$logo['extension'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'ETag' => '"'.$hash.'"',
        ]);
    }
}
