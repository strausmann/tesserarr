<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A folder for a media share root (task 17): the page refuses a root it cannot
| read, so a test that creates a share through the page needs a real one. The
| folders live below one temp directory per process, removed when the run ends.
| Loaded by tests/Pest.php.
*/

/**
 * The path of a new, empty, readable folder (and, with $sub, a child of it). Every call makes a new one: since task 22b one
 * folder is the root of one share only, so a test that creates a second share through the page asks for a second folder.
 */
function mediaShareRoot(string $sub = ''): string
{
    static $base = null;
    if ($base === null) {
        $base = realpath(sys_get_temp_dir()).'/tesserarr-shares-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($base, 0o755, true);
        register_shutdown_function(static fn () => removeMediaShareTree($base));
    }

    $path = $base.'/'.bin2hex(random_bytes(6)).($sub === '' ? '' : '/'.$sub);
    mkdir($path, 0o755, true);

    return $path;
}

/**
 * Plain PHP: it runs at shutdown, when the application and its facades are gone
 * (a facade there ends the run with a fatal error and exit code 255).
 */
function removeMediaShareTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeMediaShareTree($path.'/'.$entry);
        }
    }
    @rmdir($path);
}
