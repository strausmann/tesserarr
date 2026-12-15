<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Catalog\BulkGrantAction;
use App\Catalog\GrantChange;
use App\Catalog\InvalidBulkAction;
use App\Console\Commands\Concerns\FindsAccounts;
use App\Console\Commands\Concerns\FindsMediaShares;
use Illuminate\Console\Command;

final class GrantSet extends Command
{
    use FindsAccounts;
    use FindsMediaShares;

    protected $signature = 'tesserarr:grant:set
        {share : the name or the id of a media share}
        {path : the folder, relative to the share ("" for the whole share)}
        {--user= : the account, by username; leave it out for the default grant (everybody)}
        {--remove : take the rule away instead of giving it}';

    protected $description = 'Give or take away the grant on one folder of a media share, for one account or for everybody';

    public function handle(BulkGrantAction $bulk): int
    {
        $share = $this->findShare((string) $this->argument('share'));
        if ($share === null) {
            return self::FAILURE;
        }

        $userId = null;
        if (is_string($this->option('user'))) {
            $user = $this->findAccount($this->option('user'));
            if ($user === null) {
                return self::FAILURE;
            }
            $userId = $user->id;
        }

        $change = $this->option('remove')
            ? GrantChange::revoke($userId)
            : ($userId === null ? GrantChange::grantDefault() : GrantChange::grantUser($userId));

        try {
            $result = $bulk->apply(Actor::console(), null, $share, [(string) $this->argument('path')], $change);
        } catch (InvalidBulkAction $refused) {
            $this->error(match ($refused->reason) {
                InvalidBulkAction::UNKNOWN_PATH => 'The index does not know that folder. Read the share again first (tesserarr:index:rebuild).',
                InvalidBulkAction::INVALID_PATH => 'That is not a clean folder path (no ".", "..", empty part or slash at either end).',
                default => 'Refused: '.$refused->reason,
            });

            return self::FAILURE;
        }

        $this->info($result->changed > 0 ? ($this->option('remove') ? 'Rule removed.' : 'Rule written.') : 'Nothing to change: it was already so.');

        return self::SUCCESS;
    }
}
