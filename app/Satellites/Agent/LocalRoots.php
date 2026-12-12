<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

/**
 * The folders this satellite may read (TESSERARR_SATELLITE_ROOTS,
 * `name=/path,name=/path`): its own, second barrier next to the central check.
 * A job names a root by its name; a name that is not listed here is refused,
 * whatever the central instance believes (`unknown_root`). The path of a root
 * never travels: the central instance only knows the names.
 */
final class LocalRoots
{
    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._ -]{0,79}$/';

    /** @param array<string, string> $roots name to absolute path */
    private function __construct(private readonly array $roots) {}

    /**
     * @param  array<string, string>  $roots
     */
    public static function of(array $roots): self
    {
        return new self($roots);
    }

    /**
     * @throws SatelliteMisconfigured on a malformed entry, a doubled name or a path that is not absolute
     */
    public static function parse(?string $spec): self
    {
        $roots = [];
        $seen = [];

        foreach (explode(',', (string) $spec) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $parts = explode('=', $entry, 2);
            $name = trim($parts[0]);
            $path = trim($parts[1] ?? '');

            if (preg_match(self::NAME_PATTERN, $name) !== 1 || $path === '' || ! str_starts_with($path, '/') || str_contains($path, "\0")) {
                throw new SatelliteMisconfigured('TESSERARR_SATELLITE_ROOTS: each entry must be name=/absolute/path with a plain name.');
            }
            if (isset($seen[mb_strtolower($name)])) {
                throw new SatelliteMisconfigured('TESSERARR_SATELLITE_ROOTS: a root name is used twice.');
            }

            $seen[mb_strtolower($name)] = true;
            $roots[$name] = rtrim($path, '/') === '' ? '/' : rtrim($path, '/');
        }

        return new self($roots);
    }

    /** @return list<string> */
    public function names(): array
    {
        // PHP turns a numeric key such as "123" into an integer; the wire carries strings.
        return array_map(strval(...), array_keys($this->roots));
    }

    public function has(string $name): bool
    {
        return isset($this->roots[$name]);
    }

    /** @throws UnknownRoot */
    public function path(string $name): string
    {
        return $this->roots[$name] ?? throw new UnknownRoot;
    }
}
