<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * The one way Tesserarr sends a key to a service (task 19): a GET with the key
 * in a header, 5 seconds to connect and 10 in all, no redirect (the key must
 * not follow one to another host), no proxy from the environment, an answer of
 * at most 1 MiB whether or not it says how large it is (ResponseTooLarge), and
 * the total time held while data arrives or not. It throws what the HTTP client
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
        $limit = self::boundedTimeout($timeout);
        $started = microtime(true);

        // What stopped the transfer. The HTTP client turns an exception thrown inside a callback into a failed
        // connection, which is wrong for both causes; the flag says which one it was.
        $tripped = null;
        $factory = new ErrnoCurlFactory;

        try {
            return Http::withHeaders($headers + ['Accept' => 'application/json', 'Accept-Encoding' => 'identity'])
                ->setHandler(new CurlHandler(['handle_factory' => $factory]))
                ->withoutRedirecting()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout($limit)
                ->withOptions([
                    // An empty proxy switches off HTTP_PROXY and friends: the key goes to the address and nowhere else.
                    'proxy' => '',
                    // The byte count below counts what is transferred; a small compressed answer could swell far past
                    // the limit in memory. So nothing is decoded, identity is asked for, and an answer that is
                    // encoded anyway is refused (as a bad answer: it cannot be counted).
                    'decode_content' => false,
                    'on_headers' => static function (ResponseInterface $response) use (&$tripped): void {
                        $encoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
                        if ($encoding !== '' && $encoding !== 'identity') {
                            $tripped = 'encoding';
                            throw new ResponseTooLarge;
                        }
                        if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BODY) {
                            $tripped = 'size';
                            throw new ResponseTooLarge;
                        }
                    },
                    // The hard limits, also for an answer that does not say how large it is (chunked) or that never
                    // ends: cURL calls this while data arrives and about once a second while it does not, and a
                    // throw stops the transfer. The total time is held here as well, so it does not depend on the
                    // timeout of the handler alone.
                    'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($limit, $started, &$tripped): void {
                        if ($downloaded > self::MAX_BODY) {
                            $tripped = 'size';
                            throw new ResponseTooLarge;
                        }
                        if (microtime(true) - $started > $limit) {
                            $tripped = 'time';
                            throw new ResponseTooLarge;
                        }
                    },
                ])
                ->get($url);
        } catch (ConnectionException $e) {
            // A timeout stays what the client says it is; a too large answer is a bad answer, not a failed connection.
            throw match ($tripped) {
                'size', 'encoding' => new ResponseTooLarge,
                'time' => new ConnectionException('cURL error 28: Operation timed out (the total time of the request)', 0, $e),
                default => new ConnectFailed($e->getMessage(), $factory->osError, $e),
            };
        }
    }
}
