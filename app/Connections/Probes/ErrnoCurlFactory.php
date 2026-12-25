<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use CurlHandle;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle's cURL factory, keeping one thing of a transfer before the handle is cleared: the error number of the
 * operating system (CURLINFO_OS_ERRNO), which neither the exception nor the transfer statistics carry. For one
 * request only.
 */
final class ErrnoCurlFactory implements CurlFactoryInterface
{
    // worker-safe: one object per request, made in GuardedGet::send and dropped with it.
    public int $osError = 0;

    private readonly CurlFactory $inner;

    public function __construct()
    {
        $this->inner = new CurlFactory(0);
    }

    /** @param  array<mixed>  $options */
    public function create(RequestInterface $request, array $options): EasyHandle
    {
        return $this->inner->create($request, $options);
    }

    public function release(EasyHandle $easy): void
    {
        if ($easy->handle instanceof CurlHandle) {
            $this->osError = (int) curl_getinfo($easy->handle, CURLINFO_OS_ERRNO);
        }
        $this->inner->release($easy);
    }
}
