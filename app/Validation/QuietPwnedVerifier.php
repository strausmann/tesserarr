<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Validation;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Stringable;
use Illuminate\Validation\NotPwnedVerifier;
use Throwable;

/**
 * The framework's breach check, without its report() of a failed request:
 * the message of that exception holds the address that was asked, and with it
 * the start of the new password's hash, next to the id of the user. A service
 * that cannot be reached leaves one warning with the class of the error, and
 * the password is accepted.
 */
final class QuietPwnedVerifier extends NotPwnedVerifier
{
    /**
     * @param  string  $hashPrefix
     * @return Collection<int, mixed>
     */
    protected function search($hashPrefix)
    {
        try {
            $response = $this->factory->withHeaders(['Add-Padding' => 'true'])
                ->timeout($this->timeout)
                ->get('https://api.pwnedpasswords.com/range/'.$hashPrefix);
        } catch (Throwable $e) {
            Log::warning('The password breach check did not answer; the password is accepted.', ['error' => $e::class]);

            return new Collection;
        }

        $body = $response->successful() ? $response->body() : '';

        return (new Stringable($body))->trim()->explode("\n")->filter(fn (string $line): bool => str_contains($line, ':'));
    }
}
