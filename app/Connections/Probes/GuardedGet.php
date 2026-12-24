<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LengthException;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * The one way Tesserarr sends a key to a service (task 19): a GET with the key
 * in a header, 5 seconds to connect and 10 in all, no redirect (the key must
 * not follow one to another host), no proxy from the environment, an answer of
 * at most 1 MiB when it says how large it is. It throws what the HTTP client
 * throws; the callers turn that into a class and never quote its message, which
 * carries the address.
 */
final class GuardedGet
{
    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 10;

    public const MAX_BODY = 1_048_576;

    /** The time one request may take: what the caller has left, at least half a second and at most TIMEOUT. */
    public static function boundedTimeout(float $left): float
    {
        return min((float) self::TIMEOUT, max(0.5, $left));
    }

    /**
     * @param  array<string, string>  $headers  the key header (the Accept header is added)
     * @param  float  $timeout  seconds for the whole request; never more than TIMEOUT
     */
    public static function send(string $url, #[SensitiveParameter] array $headers, float $timeout = self::TIMEOUT): Response
    {
        return Http::withHeaders($headers + ['Accept' => 'application/json'])
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::boundedTimeout($timeout))
            ->withOptions([
                // An empty proxy switches off HTTP_PROXY and friends: the key goes to the address and nowhere else.
                'proxy' => '',
                'on_headers' => static function (ResponseInterface $response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BODY) {
                        throw new LengthException('answer too large');
                    }
                },
            ])
            ->get($url);
    }
}
