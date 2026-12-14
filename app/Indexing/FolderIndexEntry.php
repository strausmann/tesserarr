<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

/**
 * One folder of the index (task 18a): what a scan reports and what the
 * satellite sends. Only folders are entries; files are counted in
 * `entryCount` and summed in `sizeBytes`, and neither their names nor their
 * contents are ever read into an entry.
 *
 * `path` is relative to the share root, '/'-separated, '' is the root. The
 * parent, the name and the depth are derived from it (parentPath(), name(),
 * depth()): a satellite sends the path and the numbers, nothing it could get
 * wrong or lie about twice.
 */
final readonly class FolderIndexEntry
{
    /** A B-tree entry of PostgreSQL holds about 2.7 KiB: the path, and with its parent and name the composite key, must fit. */
    public const MAX_PATH_BYTES = 2048;

    public const MAX_NAME_BYTES = 255;

    public const MAX_DEPTH = 64;

    private const MAX_COUNT = 2_147_483_647;

    private const MAX_SIZE = PHP_INT_MAX;

    /** Far in the future, far in the past: a timestamp outside this is not a file system's. */
    private const MAX_MTIME = 17_179_869_183;

    public function __construct(
        public string $path,
        public int $entryCount,
        public int $childFolderCount,
        public int $sizeBytes,
        public int $mtime,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data  the wire form (toArray())
     *
     * @throws InvalidIndexEntry
     */
    public static function fromArray(array $data): self
    {
        $path = $data['path'] ?? null;
        if (! is_string($path)) {
            throw new InvalidIndexEntry('The path must be a string.');
        }
        self::assertCleanPath($path);

        return new self(
            $path,
            self::number($data['entry_count'] ?? null, self::MAX_COUNT, 'entry_count'),
            self::number($data['child_folder_count'] ?? null, self::MAX_COUNT, 'child_folder_count'),
            self::number($data['size_bytes'] ?? null, self::MAX_SIZE, 'size_bytes'),
            self::number($data['mtime'] ?? null, self::MAX_MTIME, 'mtime'),
        );
    }

    /** @return array{path: string, entry_count: int, child_folder_count: int, size_bytes: int, mtime: int} */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'entry_count' => $this->entryCount,
            'child_folder_count' => $this->childFolderCount,
            'size_bytes' => $this->sizeBytes,
            'mtime' => $this->mtime,
        ];
    }

    /** The folder above this one; null for the root. */
    public function parentPath(): ?string
    {
        if ($this->path === '') {
            return null;
        }
        $slash = strrpos($this->path, '/');

        return $slash === false ? '' : substr($this->path, 0, $slash);
    }

    public function name(): string
    {
        $slash = strrpos($this->path, '/');

        return $slash === false ? $this->path : substr($this->path, $slash + 1);
    }

    /** 0 for the root, 1 for a folder directly below it. */
    public function depth(): int
    {
        return self::depthOf($this->path);
    }

    public static function depthOf(string $path): int
    {
        return $path === '' ? 0 : substr_count($path, '/') + 1;
    }

    /**
     * Whether a folder name may be indexed at all: UTF-8 (JSON and the database
     * need it), no control character, not '.' or '..', not empty, at most 255 bytes.
     */
    public static function isIndexableName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..'
            && strlen($name) <= self::MAX_NAME_BYTES
            && mb_check_encoding($name, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F\/]/', $name) !== 1;
    }

    /**
     * A clean path is relative, '/'-separated and has no empty, '.' or '..'
     * segment, no leading or trailing slash. Two spellings of one folder
     * would be two rows of the index.
     *
     * @throws InvalidIndexEntry
     */
    public static function assertCleanPath(string $path): void
    {
        if ($path === '') {
            return;
        }
        if (strlen($path) > self::MAX_PATH_BYTES) {
            throw new InvalidIndexEntry('The path is too long.');
        }
        $segments = explode('/', $path);
        if (count($segments) > self::MAX_DEPTH) {
            throw new InvalidIndexEntry('The path is too deep.');
        }
        foreach ($segments as $segment) {
            if (! self::isIndexableName($segment)) {
                throw new InvalidIndexEntry('The path is not a clean path: it holds an empty, dot or unusable segment.');
            }
        }
    }

    /** @throws InvalidIndexEntry */
    private static function number(mixed $value, int $max, string $field): int
    {
        if (! is_int($value) || $value < 0 || $value > $max) {
            throw new InvalidIndexEntry("The field {$field} must be a whole number in range.");
        }

        return $value;
    }
}
