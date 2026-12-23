<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

use Symfony\Component\Finder\Finder;

/**
 * Searches everything the application wrote as a log for a piece of text:
 * every file below storage/logs, the files of the channels a test pointed at
 * a file of its own (the stderr and the access channel), and the standard
 * output and error of every child process a test captured (the queue worker).
 */
final class LogSweeper
{
    /** @var array<string, string> label => path of a log file outside storage/logs */
    private static array $files = [];

    /** @var array<string, string> label => output captured from a process */
    private static array $captured = [];

    /** A file the application writes a channel to, besides storage/logs. */
    public static function watchFile(string $label, string $path): void
    {
        self::$files[$label] = $path;
    }

    /** The output of a child process, for the next searches. */
    public static function capture(string $label, string $output): void
    {
        self::$captured[$label] = (self::$captured[$label] ?? '').$output;
    }

    public static function reset(): void
    {
        self::$files = [];
        self::$captured = [];
    }

    /**
     * How many bytes are searched: a search that looked at nothing proves
     * nothing, and the test says so.
     */
    public static function bytes(): int
    {
        $bytes = array_sum(array_map('strlen', self::$captured));
        foreach (self::sources() as $path) {
            $bytes += (int) filesize($path);
        }

        return $bytes;
    }

    /**
     * Where $needle sits, as "label (form)". Empty when nowhere.
     *
     * @return list<string>
     */
    public static function find(string $needle): array
    {
        $hits = [];
        foreach (self::sources() as $label => $path) {
            foreach (Forms::foundIn((string) file_get_contents($path), $needle) as $form) {
                $hits[] = "{$label} ({$form})";
            }
        }
        foreach (self::$captured as $label => $output) {
            foreach (Forms::foundIn($output, $needle) as $form) {
                $hits[] = "{$label} ({$form})";
            }
        }

        return $hits;
    }

    /** @return array<string, string> label => path of every log file that exists */
    private static function sources(): array
    {
        $sources = [];
        if (is_dir(storage_path('logs'))) {
            foreach ((new Finder)->files()->in(storage_path('logs')) as $file) {
                $sources['storage/logs/'.$file->getRelativePathname()] = $file->getPathname();
            }
        }
        foreach (self::$files as $label => $path) {
            if (is_file($path)) {
                $sources[$label] = $path;
            }
        }

        return $sources;
    }
}
