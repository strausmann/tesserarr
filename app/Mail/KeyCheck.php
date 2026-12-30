<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Asks KeyFacts::judge() in a process of its own, with an end in time and
 * memory. A key can name parameters and signatures that take the library
 * arbitrarily long or all the memory there is; inside a request that cannot be
 * stopped. A process of its own, not a fork: the web server runs PHP in
 * threads. A check that does not end properly refuses the key.
 */
final class KeyCheck
{
    /** An RSA 4096 key with many signatures takes a few tenths of a second; the rest is room for a busy host. */
    public const SECONDS = 2.0;

    public const MEMORY = '128M';

    public function __construct(private readonly float $seconds = self::SECONDS, private readonly ?string $script = null) {}

    /** @throws InvalidRecipientKey `too_costly` when the check did not end */
    public function facts(#[SensitiveParameter] string $armored): KeyFacts
    {
        $php = (new PhpExecutableFinder)->find(false);
        $process = new Process(
            [$php === false ? 'php' : $php, '-d', 'memory_limit='.self::MEMORY, '-d', 'display_errors=0', '-d', 'log_errors=0', $this->script ?? base_path('scripts/judge-pgp-key.php')],
            input: $armored,
            timeout: $this->seconds,
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new InvalidRecipientKey('too_costly');
        }

        $facts = $process->isSuccessful() ? KeyFacts::fromArray(json_decode($process->getOutput(), true)) : null;
        if ($facts === null) {
            Log::warning('A public key check ended without an answer.', ['exit' => $process->getExitCode()]);

            throw new InvalidRecipientKey('too_costly');
        }

        return $facts;
    }
}
