<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http;

use App\Http\Middleware\LimitRequestBody;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * The request as public/index.php captures it. The framework decodes a JSON body while it captures the request, before
 * any middleware: a body of some hundred thousand entries costs seconds and can exceed the memory limit, whoever sent
 * it and wherever to. A JSON body above the default limit therefore stays undecoded, and reads as empty, until
 * admit(). Only the limit of a route that declares a larger one admits it (LimitRequestBody), and that runs after the
 * sign-in check of the route (ADR-0044).
 */
final class IncomingRequest extends Request
{
    private bool $admitted = false;

    /**
     * @param  string|null  $key
     * @param  mixed  $default
     * @return ($key is null ? InputBag<bool|float|int|string|null> : mixed)
     */
    #[\Override]
    public function json($key = null, $default = null)
    {
        if ($this->isHeld()) {
            return $key === null ? new InputBag : $default;
        }

        return parent::json($key, $default);
    }

    public function isHeld(): bool
    {
        if ($this->admitted) {
            return false;
        }

        // A declared length above the limit decides without reading: the capture asks before any middleware, and a
        // body that is refused for its size is never read. Without a length (chunked) the body itself is measured.
        $declared = $this->headers->get('Content-Length');

        return (is_numeric($declared) && (int) $declared > LimitRequestBody::DEFAULT_LIMIT)
            || strlen((string) $this->getContent()) > LimitRequestBody::DEFAULT_LIMIT;
    }

    /** Decodes a held body; the caller has checked it against the limit of the route. */
    public function admit(): void
    {
        if (! $this->isHeld()) {
            return;
        }

        $this->admitted = true;

        if ($this->isJson()) {
            // The capture left the (empty) parameter bag as the decoded body; decode for real now.
            $this->json = null;
            $this->request->replace($this->json()->all());
            $this->setJson($this->request);
        }
    }
}
