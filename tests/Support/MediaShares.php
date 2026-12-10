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

use Illuminate\Support\Facades\File;

/** The path of a new, empty, readable folder (and, with $sub, a child of it). */
function mediaShareRoot(string $sub = ''): string
{
    static $base = null;
    if ($base === null) {
        $base = realpath(sys_get_temp_dir()).'/tesserarr-shares-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($base, 0o755, true);
        register_shutdown_function(static fn () => File::deleteDirectory($base));
    }

    $path = $base.'/'.bin2hex(random_bytes(6)).($sub === '' ? '' : '/'.$sub);
    mkdir($path, 0o755, true);

    return $path;
}
