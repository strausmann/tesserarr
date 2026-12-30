<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\UncheckedKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tesserarr:pgp:check-keys')]
#[Description('Check stored PGP public keys of which nothing is noted yet')]
final class CheckPgpKeys extends Command
{
    public function handle(UncheckedKeys $keys): int
    {
        $this->info(sprintf('Checked %d key(s).', $keys->check()));

        return self::SUCCESS;
    }
}
