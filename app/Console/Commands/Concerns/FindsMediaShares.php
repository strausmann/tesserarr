<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Console\Support\TerminalText;
use App\MediaShares\MediaShare;

/**
 * Commands that act on one media share find it by name (`--share`) or by id
 * (`--share-id`), never by one argument that could be either: a share named
 * "2024" is not the share with the id 2024 (security review L6). The name of
 * the share found is always printed back, so a wrong pick shows.
 */
trait FindsMediaShares
{
    private function findShare(): ?MediaShare
    {
        $name = $this->option('share');
        $id = $this->option('share-id');
        $name = is_string($name) && $name !== '' ? $name : null;
        $id = is_string($id) && $id !== '' ? $id : null;

        if ($name === null && $id === null) {
            $this->error('Name the share with --share or --share-id.');

            return null;
        }
        if ($name !== null && $id !== null) {
            $this->error('Name the share with --share or --share-id, not both.');

            return null;
        }

        if ($id !== null) {
            if (! ctype_digit($id)) {
                $this->error(sprintf('--share-id wants the number of the share, not "%s".', TerminalText::safe($id)));

                return null;
            }
            $share = MediaShare::query()->whereKey((int) $id)->first();
            if ($share === null) {
                $this->error(sprintf('No media share with the id %d.', (int) $id));
            }

            return $share;
        }

        $share = MediaShare::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $name)])->first();
        if ($share === null) {
            $this->error(sprintf('No media share "%s".', TerminalText::safe((string) $name)));
        }

        return $share;
    }

    private function describeShare(MediaShare $share): string
    {
        return sprintf('"%s" (id %d)', TerminalText::safe($share->name), $share->id);
    }
}
