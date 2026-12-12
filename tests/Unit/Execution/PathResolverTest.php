<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;

/*
| Fail-closed path resolution (task 17, Spec 16.1): one function decides
| whether a path of a share lies inside its root, in the central instance and
| in the satellite alike. The tests build a real directory tree with symlinks,
| because the point is what the file system says, not what a string looks like.
|
| Layout, below a fresh temp directory:
|   base/tv/            the share root
|   base/tv/shows/a/    a nested folder
|   base/tv/inside      -> shows/a            (a symlink that stays inside)
|   base/tv/outside     -> ../secret          (a symlink that leaves the root)
|   base/tv/dangling    -> ../nowhere         (a symlink to nothing)
|   base/tv2/           a sibling whose name starts with the root's name
|   base/secret/        another folder next to the root
*/

beforeEach(function () {
    $this->base = realpath(sys_get_temp_dir()).'/tesserarr-resolver-'.bin2hex(random_bytes(6));
    foreach (['tv/shows/a', 'tv2/other', 'secret'] as $dir) {
        mkdir($this->base.'/'.$dir, 0o755, true);
    }
    symlink('shows/a', $this->base.'/tv/inside');
    symlink('../secret', $this->base.'/tv/outside');
    symlink('../nowhere', $this->base.'/tv/dangling');
    symlink('../tv2', $this->base.'/tv/sibling');
    $this->root = $this->base.'/tv';
});

afterEach(function () {
    // Links first (a link to a directory is removed with unlink), then the tree.
    foreach (['inside', 'outside', 'dangling', 'sibling'] as $link) {
        @unlink($this->base.'/tv/'.$link);
    }
    foreach (['tv/shows/a', 'tv/shows', 'tv', 'tv2/other', 'tv2', 'secret'] as $dir) {
        @rmdir($this->base.'/'.$dir);
    }
    @rmdir($this->base);
});

/** The reason a call is refused for, or null when it is resolved. */
function refusalOf(string $root, string $relative): ?string
{
    try {
        PathResolver::resolveWithin($root, $relative);
    } catch (PathOutsideShare $e) {
        return $e->reason;
    }

    return null;
}

it('resolves the share root itself for "" and "."', function () {
    expect(PathResolver::resolveWithin($this->root, ''))->toBe($this->root)
        ->and(PathResolver::resolveWithin($this->root, '.'))->toBe($this->root)
        ->and(PathResolver::resolveWithin($this->root, './'))->toBe($this->root);
});

it('resolves a nested folder', function () {
    expect(PathResolver::resolveWithin($this->root, 'shows/a'))->toBe($this->root.'/shows/a')
        ->and(PathResolver::resolveWithin($this->root, 'shows//a/'))->toBe($this->root.'/shows/a')
        ->and(PathResolver::resolveWithin($this->root, 'shows/./a'))->toBe($this->root.'/shows/a');
});

it('resolves a root that is given through a symlink and a trailing slash', function () {
    symlink($this->root, $this->base.'/via-link');

    try {
        expect(PathResolver::resolveWithin($this->base.'/via-link/', 'shows'))->toBe($this->root.'/shows')
            ->and(PathResolver::resolveWithin($this->base.'/via-link', ''))->toBe($this->root);
    } finally {
        unlink($this->base.'/via-link');
    }
});

it('rejects ../ escaping the root', function () {
    expect(refusalOf($this->root, '..'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, '../secret'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, 'shows/../../secret'))->toBe(PathOutsideShare::ESCAPES);
});

it('rejects a/../../b', function () {
    // Both b and a exist outside / inside: the answer must not depend on it.
    expect(refusalOf($this->root, 'shows/../../secret'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, 'shows/../../nowhere'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, 'nothing/../../secret'))->toBe(PathOutsideShare::ESCAPES);
});

it('does not mistake a name made of dots for the root', function () {
    mkdir($this->root.'/...');

    try {
        expect(PathResolver::resolveWithin($this->root, '...'))->toBe($this->root.'/...')
            ->and(refusalOf($this->root, '....'))->toBe(PathOutsideShare::MISSING);
    } finally {
        rmdir($this->root.'/...');
    }
});

it('allows a ../ that stays inside the root', function () {
    expect(PathResolver::resolveWithin($this->root, 'shows/a/../a'))->toBe($this->root.'/shows/a');
});

it('rejects a symlink pointing outside', function () {
    // The link itself is inside the root, its target is not.
    expect(refusalOf($this->root, 'outside'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, 'sibling'))->toBe(PathOutsideShare::ESCAPES);
});

it('accepts a symlink pointing inside', function () {
    expect(PathResolver::resolveWithin($this->root, 'inside'))->toBe($this->root.'/shows/a');
});

it('rejects /media/tv2 for root /media/tv', function () {
    // A sibling whose name begins with the root's name: a plain prefix test lets it through.
    expect(refusalOf($this->root, '../tv2'))->toBe(PathOutsideShare::ESCAPES)
        ->and(refusalOf($this->root, '../tv2/other'))->toBe(PathOutsideShare::ESCAPES)
        // The same through a link: the resolved path is base/tv2, which starts with base/tv.
        ->and(refusalOf($this->root, 'sibling/other'))->toBe(PathOutsideShare::ESCAPES);
});

it('rejects a missing path', function () {
    expect(refusalOf($this->root, 'nothing'))->toBe(PathOutsideShare::MISSING)
        ->and(refusalOf($this->root, 'shows/nothing/deeper'))->toBe(PathOutsideShare::MISSING)
        ->and(refusalOf($this->root, 'dangling'))->toBe(PathOutsideShare::MISSING);
});

it('rejects an absolute path and a NUL byte', function () {
    expect(refusalOf($this->root, '/etc/passwd'))->toBe(PathOutsideShare::ABSOLUTE)
        ->and(refusalOf($this->root, $this->root.'/shows'))->toBe(PathOutsideShare::ABSOLUTE)
        ->and(refusalOf($this->root, "shows\0/a"))->toBe(PathOutsideShare::NUL_BYTE)
        ->and(refusalOf($this->root, "\0"))->toBe(PathOutsideShare::NUL_BYTE);
});

it('rejects a root that is empty, missing, a file or has a NUL byte', function () {
    file_put_contents($this->base.'/file', 'x');

    try {
        expect(refusalOf('', ''))->toBe(PathOutsideShare::UNREADABLE_ROOT)
            ->and(refusalOf($this->base.'/missing', ''))->toBe(PathOutsideShare::UNREADABLE_ROOT)
            ->and(refusalOf($this->base.'/file', ''))->toBe(PathOutsideShare::UNREADABLE_ROOT)
            ->and(refusalOf("{$this->root}\0", ''))->toBe(PathOutsideShare::UNREADABLE_ROOT)
            // A relative root is no root: it would depend on the working directory.
            ->and(refusalOf('tv', ''))->toBe(PathOutsideShare::UNREADABLE_ROOT);
    } finally {
        unlink($this->base.'/file');
    }
});

it('rejects a root the process may not read', function () {
    chmod($this->root, 0o000);

    try {
        expect(refusalOf($this->root, ''))->toBe(PathOutsideShare::UNREADABLE_ROOT);
    } finally {
        chmod($this->root, 0o755);
    }
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root reads every directory');

it('rejects a root that can be read but not entered', function () {
    chmod($this->root, 0o444);

    try {
        expect(refusalOf($this->root, ''))->toBe(PathOutsideShare::UNREADABLE_ROOT);
    } finally {
        chmod($this->root, 0o755);
    }
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root enters every directory');

it('works for the file system root: every absolute path is inside it', function () {
    expect(PathResolver::resolveWithin('/', 'etc'))->toBe('/etc')
        ->and(PathResolver::resolveWithin('/', ''))->toBe('/');
});

it('says the same thing for every reason, and names no path', function () {
    $messages = [];
    foreach (['..', 'outside', 'nothing', '/etc', "a\0"] as $relative) {
        try {
            PathResolver::resolveWithin($this->root, $relative);
        } catch (PathOutsideShare $e) {
            $messages[] = $e->getMessage();
        }
    }

    expect(array_unique($messages))->toBe(['The path is not inside the share.']);
});

it('keeps the resolver free of the framework', function () {
    // The satellite runs this file without a Laravel application (Spec 16.1). A source guard,
    // because the property is the absence of a dependency, which no behaviour shows; it sees
    // text only (a comment naming the namespace would trip it), and the failure names the file.
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Execution/PathResolver.php');

    expect($source)->not->toContain('Illuminate\\')->not->toContain('use App\\Models');
});
