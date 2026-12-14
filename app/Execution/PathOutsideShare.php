<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Execution;

use RuntimeException;

/**
 * A path that PathResolver refuses: it is not inside the share it was asked
 * for, or the share cannot be resolved at all. Fail closed: every doubt is
 * this exception.
 *
 * The message is the same for every reason and names no path, so nothing a
 * caller shows or logs tells a person more about the file system than "no".
 * `reason` is for tests and for the log of the execution site, never for a
 * response to a friend.
 *
 * Pure PHP: the satellite throws and catches the same class (Spec 16.1).
 */
final class PathOutsideShare extends RuntimeException
{
    /** The path is absolute: a share path is always relative to its root. */
    public const ABSOLUTE = 'absolute';

    /** The path or the root holds a NUL byte. */
    public const NUL_BYTE = 'nul_byte';

    /** The path leaves the root, by `..` or through a symlink. */
    public const ESCAPES = 'escapes';

    /** Nothing exists at the path (or a symlink on the way points at nothing). */
    public const MISSING = 'missing';

    /** The path leads through a symlink inside the share: one folder would get two spellings (the index refuses it). */
    public const SYMLINK = 'symlink';

    /** The root is not an absolute, existing, readable directory. */
    public const UNREADABLE_ROOT = 'unreadable_root';

    private function __construct(public readonly string $reason)
    {
        parent::__construct('The path is not inside the share.');
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
