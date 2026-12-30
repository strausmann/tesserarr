<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Strausmann\JmapClient\Exceptions\ResponseRefused;
use Throwable;

/**
 * The limits of one outgoing request, the same for every request of this
 * client and usable by the application that embeds it:
 *
 * - no proxy from the environment (HTTPS_PROXY and its relatives): a request
 *   goes to the address that was checked and nowhere else;
 * - nothing is decoded: `identity` is asked for and an encoded answer is
 *   refused, because a small compressed answer can unpack to far more than
 *   the bytes that were counted;
 * - an answer larger than the limit is refused, whether it says its size or
 *   not (chunked).
 *
 * One instance for one request: refusal() says why it was stopped.
 */
final class ResponseGuard
{
    /** Room for the mailbox list of a large account; a session or a token answer is a few kilobytes. */
    public const MAX_BYTES = 4_194_304;

    private ?string $refusal = null;

    public function __construct(private readonly int $maxBytes = self::MAX_BYTES) {}

    /**
     * Options of the request (Guzzle). Send `Accept-Encoding: identity` with it.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'proxy' => '',
            'decode_content' => false,
            'on_headers' => function (ResponseInterface $response): void {
                $encoding = strtolower(trim($response->getHeaderLine('Content-Encoding')));
                if ($encoding !== '' && $encoding !== 'identity') {
                    $this->refuse('encoded_answer');
                }
                if ((int) $response->getHeaderLine('Content-Length') > $this->maxBytes) {
                    $this->refuse('answer_too_large');
                }
            },
            'progress' => function (int|float $total, int|float $received): void {
                if ($received > $this->maxBytes) {
                    $this->refuse('answer_too_large');
                }
            },
        ];
    }

    /** Why the answer was stopped, or null. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * Sends a request of the HTTP client under these limits.
     *
     * @param  Closure(PendingRequest): Response  $send
     *
     * @throws ResponseRefused
     */
    public static function send(PendingRequest $request, Closure $send, int $maxBytes = self::MAX_BYTES): Response
    {
        $guard = new self($maxBytes);

        try {
            $response = $send($request->withHeaders(['Accept-Encoding' => 'identity'])->withOptions($guard->options()));
        } catch (Throwable $failed) {
            // The HTTP client turns what a callback throws into its own exception: the guard remembers the reason.
            throw $guard->refusal === null ? $failed : new ResponseRefused($guard->refusal);
        }

        return $response;
    }

    private function refuse(string $reason): never
    {
        $this->refusal = $reason;

        throw new RuntimeException($reason);
    }
}
