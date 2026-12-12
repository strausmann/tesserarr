<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Credentials;

use Illuminate\Http\Client\PendingRequest;

/** How a request signs in at the JMAP server. */
interface Credentials
{
    public function apply(PendingRequest $request): PendingRequest;
}
