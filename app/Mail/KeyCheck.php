<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lets the library work on a key (KeyWork) in a process of its own, with an end in time and
 * memory. A key can name parameters and signatures that take the library
 * arbitrarily long or all the memory there is; inside a request that cannot be
 * stopped. A process of its own, not a fork: the web server runs PHP in
 * threads. A check that does not end properly refuses the key.
 */
final class KeyCheck
{
    /**
     * Judging and encrypting take a few tenths of a second for the common keys and about 2 s for brainpool 512, which
     * PHP computes itself; the rest is room for a busy host. Well inside the time a mail job has beside its sending.
     */
    public const SECONDS = 8.0;

    public const MEMORY = '128M';

    public function __construct(private readonly float $seconds = self::SECONDS, private readonly ?string $script = null) {}

    /**
     * What the key says of itself, after a probe was encrypted to it.
     *
     * @throws InvalidRecipientKey `too_costly` when the work did not end
     */
    public function facts(#[SensitiveParameter] string $armored): KeyFacts
    {
        return $this->work($armored, 'probe')[0];
    }

    /**
     * $message encrypted to the key, as an armored OpenPGP message. Judging and encrypting run in the one process.
     *
     * @throws InvalidRecipientKey
     */
    public function seal(#[SensitiveParameter] string $armored, #[SensitiveParameter] string $message): string
    {
        [$facts, $sealed] = $this->work($armored, $message);
        if ($sealed === null) {
            throw new InvalidRecipientKey($facts->reason ?? 'unreadable');
        }

        return $sealed;
    }

    /**
     * @return array{KeyFacts, ?string}
     *
     * @throws InvalidRecipientKey
     */
    private function work(#[SensitiveParameter] string $armored, #[SensitiveParameter] string $message): array
    {
        $php = (new PhpExecutableFinder)->find(false);
        $process = new Process(
            [$php === false ? 'php' : $php, '-d', 'memory_limit='.self::MEMORY, '-d', 'display_errors=0', '-d', 'log_errors=0', $this->script ?? base_path('scripts/judge-pgp-key.php')],
            input: json_encode(['key' => $armored, 'message' => base64_encode($message)], JSON_THROW_ON_ERROR),
            timeout: $this->seconds,
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException|ProcessSignaledException) {
            // Also a child that a signal ended, a segfault for one.
            throw new InvalidRecipientKey('too_costly');
        }

        $answer = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;
        $facts = is_array($answer) ? KeyFacts::fromArray($answer['facts'] ?? null) : null;
        if ($facts === null) {
            Log::warning('A public key check ended without an answer.', ['exit' => $process->getExitCode()]);

            throw new InvalidRecipientKey('too_costly');
        }
        $sealed = $answer['sealed'] ?? null;

        return [$facts, is_string($sealed) ? $sealed : null];
    }
}
