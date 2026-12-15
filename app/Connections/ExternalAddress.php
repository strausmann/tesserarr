<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * The external address of a connection (task 22c): where a person opens the service in the browser. Tesserarr never
 * asks it and never sends a key to it; it only becomes the target of a link. So the rules are narrower than the ones
 * of the address Tesserarr asks (ConnectionAddress), in one place and wider in another:
 *
 *  - Narrower where a link is dangerous: no scheme but http and https (`javascript:`, `data:`, `ftp:`), no user name
 *    or password, no backslash (a browser reads `https://good.example\@evil.example` as the host `good.example`
 *    followed by a path, a parser as the host `evil.example`), no blank or control character, no fragment.
 *  - Wider where a link is useful: a query is allowed, the characters of a query are limited to
 *    `[A-Za-z0-9._~%!$&'()*+,;=:@/?-]`.
 *
 * The stored text is the cleaned form: scheme and host in lower case, a bare trailing slash removed
 * (`https://h/` is `https://h`), everything else as typed (`https://h/?q` and `https://h/app/` keep their slash).
 */
final class ExternalAddress
{
    public const MAX_LENGTH = 2048;

    private const QUERY_PATTERN = '/\A[A-Za-z0-9._~%!$&\'()*+,;=:@\/?-]*\z/';

    /**
     * @throws InvalidExternalAddress
     */
    public static function parse(mixed $given): string
    {
        $url = is_string($given) ? trim($given) : '';
        if (strlen($url) > self::MAX_LENGTH) {
            throw new InvalidExternalAddress('length');
        }
        try {
            $parts = AddressParts::read($url, allowQuery: true);
        } catch (InvalidAddressParts $e) {
            throw new InvalidExternalAddress($e->reason);
        }
        if ($parts->query !== null && preg_match(self::QUERY_PATTERN, $parts->query) !== 1) {
            throw new InvalidExternalAddress('query');
        }

        $path = $parts->path === '/' && $parts->query === null ? '' : $parts->path;

        return $parts->origin().$path.($parts->query !== null ? '?'.$parts->query : '');
    }
}
