<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Execution;

/**
 * Decides whether a path of a media share lies inside the share's root, on
 * the file system of the execution site (Spec 16.1): the central instance in
 * the shared mode, and the satellite, run this very function. Pure PHP, no
 * framework, no state of its own (one counter for measuring): the satellite has no application around it.
 *
 * Fail closed. The answer is a resolved path or PathOutsideShare, never a
 * guess:
 *
 * - the relative path is never absolute and holds no NUL byte;
 * - a `..` that would climb above the root is refused before the file system
 *   is asked, so the answer does not tell whether something exists outside;
 * - the root and the target are resolved with realpath(), which follows every
 *   symlink: a link inside the share that points outside is refused, a link
 *   that stays inside is fine;
 * - the resolved target must be the resolved root, or begin with the root and
 *   a separator. The separator is the point: "/media/tv2" begins with
 *   "/media/tv" and is not inside it;
 * - nothing at the target is refused too ("missing"), as is a root that is
 *   not an absolute, readable directory.
 *
 * Time of check and time of use: the file system can change between this call
 * and the caller's use of the result (a link swapped in between). The result
 * is the only thing a caller may use: open, list or read the RETURNED path,
 * never re-join the root and the relative path afterwards. That narrows the
 * window to the gap between this call and the caller's open; it does not
 * close it. A caller that needs to close it opens the result and checks the
 * handle (fstat) against the root; no caller does so in 0.1.0, because the
 * execution site only lists folders (read-only jobs).
 */
final class PathResolver
{
    /**
     * How often a root was resolved (realpath and the directory checks) in this process. A counter for measuring, not
     * for decisions: a scan of many folders must resolve its root once, not once per folder (tests count it).
     */
    // worker-safe: a counter of a measurement; no decision reads it, and a stale value only matters to a test that resets it first.
    private static int $rootResolutions = 0;

    public static function rootResolutions(): int
    {
        return self::$rootResolutions;
    }

    public static function resetRootResolutions(): void
    {
        self::$rootResolutions = 0;
    }

    /**
     * The real path of `$relativePath` below `$rootPath`.
     *
     * @param  string  $rootPath  absolute path of the share root
     * @param  string  $relativePath  path inside the share; '' and '.' are the root itself
     * @return string the resolved absolute path, without symlinks
     *
     * @throws PathOutsideShare
     */
    public static function resolveWithin(string $rootPath, string $relativePath): string
    {
        return self::resolveBelow(self::resolveRoot($rootPath), $relativePath);
    }

    /**
     * The same answer as resolveWithin() for a root that resolveRoot() has already resolved: a caller that checks many
     * paths of one share resolves the root once (on a network file system each resolution is a round trip) and every
     * path is still checked against it.
     *
     * @param  string  $root  what resolveRoot() returned
     *
     * @throws PathOutsideShare
     */
    public static function resolveBelow(string $root, string $relativePath): string
    {
        if (str_contains($relativePath, "\0")) {
            throw PathOutsideShare::because(PathOutsideShare::NUL_BYTE);
        }
        if (str_starts_with($relativePath, '/')) {
            throw PathOutsideShare::because(PathOutsideShare::ABSOLUTE);
        }

        // Lexical pass: refuse a climb above the root without asking the file
        // system, and without caring whether the target exists.
        $depth = 0;
        $named = false;
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (--$depth < 0) {
                    throw PathOutsideShare::because(PathOutsideShare::ESCAPES);
                }

                continue;
            }
            $depth++;
            $named = true;
        }

        // Only separators and single dots (a climb would have been refused
        // above): the root itself. A name such as "..." is a name, not this.
        if (! $named) {
            return $root;
        }

        $resolved = realpath($root.'/'.$relativePath);
        if ($resolved === false) {
            throw PathOutsideShare::because(PathOutsideShare::MISSING);
        }

        // The separator after the root: "/media/tv2" is no child of "/media/tv".
        $prefix = $root === '/' ? '/' : $root.'/';
        if ($resolved !== $root && ! str_starts_with($resolved, $prefix)) {
            throw PathOutsideShare::because(PathOutsideShare::ESCAPES);
        }

        return $resolved;
    }

    /**
     * The real path of the root, which must be an absolute, existing and
     * readable directory.
     *
     * @throws PathOutsideShare
     */
    public static function resolveRoot(string $rootPath): string
    {
        self::$rootResolutions++;
        if ($rootPath === '' || $rootPath[0] !== '/' || str_contains($rootPath, "\0")) {
            throw PathOutsideShare::because(PathOutsideShare::UNREADABLE_ROOT);
        }

        $root = realpath($rootPath);
        if ($root === false || ! is_dir($root) || ! is_readable($root) || ! is_executable($root)) {
            throw PathOutsideShare::because(PathOutsideShare::UNREADABLE_ROOT);
        }

        return $root;
    }
}
