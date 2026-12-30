<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Catalog\BulkGrantAction;
use App\Catalog\Grant;
use App\Catalog\GrantChange;
use App\Catalog\InvalidBulkAction;
use App\Console\Commands\Concerns\FindsAccounts;
use App\Console\Commands\Concerns\FindsMediaShares;
use App\Console\Support\TerminalText;
use Illuminate\Console\Command;

final class GrantSet extends Command
{
    use FindsAccounts;
    use FindsMediaShares;

    protected $signature = 'tesserarr:grant:set
        {path? : the folder, relative to the share}
        {--share= : the name of the media share}
        {--share-id= : the id of the media share (instead of --share)}
        {--whole-share : the rule is for the whole share, not for a folder (an empty path is refused)}
        {--user= : the account, by username; leave it out for the default grant (everybody)}
        {--remove : take the rule away instead of giving it}
        {--rule= : with --remove, the number of the rule, instead of folder, share and account}';

    protected $description = 'Give or take away the grant on one folder of a media share, for one account or for everybody';

    public function handle(BulkGrantAction $bulk): int
    {
        if ($this->option('rule') !== null) {
            return $this->removeRule($bulk, (string) $this->option('rule'));
        }

        $share = $this->findShare();
        if ($share === null) {
            return self::FAILURE;
        }

        // The whole share is a decision, not an empty string: "" typed by mistake would open everything.
        $path = $this->argument('path');
        if ($this->option('whole-share')) {
            if (is_string($path) && $path !== '') {
                $this->error('Name a folder or use --whole-share, not both.');

                return self::FAILURE;
            }
            $path = '';
        } elseif (! is_string($path) || $path === '') {
            $this->error(is_string($path) ? 'An empty path would be the whole share: say so with --whole-share.' : 'Name a folder, or use --whole-share for the whole share.');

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
            $result = $bulk->apply(Actor::console(), null, $share, [$path], $change);
        } catch (InvalidBulkAction $refused) {
            $this->error(match ($refused->reason) {
                InvalidBulkAction::UNKNOWN_PATH => 'The index does not know that folder. Read the share again first (tesserarr:index:rebuild).',
                InvalidBulkAction::INVALID_PATH => 'That is not a clean folder path (no ".", "..", empty part or slash at either end).',
                default => 'Refused: '.$refused->reason,
            });

            return self::FAILURE;
        }

        $audience = $userId === null ? 'everybody' : TerminalText::safe((string) $this->option('user'));
        if ($this->option('remove') && $result->changed === 0) {
            $this->error(sprintf(
                'There is no such rule on %s for %s in %s. Nothing was removed; the folder must be spelled exactly as in the index (tesserarr:grant:list shows the rules).',
                $path === '' ? 'the whole share' : '"'.TerminalText::safe($path).'"',
                $audience,
                $this->describeShare($share),
            ));

            return self::FAILURE;
        }

        $this->info($result->changed > 0
            ? ($this->option('remove') ? 'Rule removed' : 'Rule written').' on '.$this->describeShare($share).'.'
            : 'Nothing to change: it was already so.');

        foreach ($result->stillVisible as $left) {
            $this->warn(sprintf(
                '%s still sees %s through the rule on %s (%s).',
                $audience,
                $left['path'] === '' ? 'the whole share' : '"'.TerminalText::safe($left['path']).'"',
                $left['via_path'] === '' ? 'the whole share' : '"'.TerminalText::safe($left['via_path']).'"',
                $left['via_audience'] === 'all' ? 'for everybody' : 'for this account',
            ));
        }

        return self::SUCCESS;
    }

    /** Takes one rule away by its number: nothing of a folder or account name has to be typed. */
    private function removeRule(BulkGrantAction $bulk, string $number): int
    {
        if (! $this->option('remove') || $this->argument('path') !== null || $this->option('share') !== null
            || $this->option('share-id') !== null || $this->option('user') !== null || $this->option('whole-share')) {
            $this->error('--rule goes with --remove and nothing else.');

            return self::FAILURE;
        }
        $grant = preg_match('/\A[0-9]{1,18}\z/', $number) === 1 ? Grant::query()->with('share')->find((int) $number) : null;
        $share = $grant?->share;
        if ($grant === null || $share === null) {
            $this->error(sprintf('There is no rule with the number "%s". Nothing was removed.', TerminalText::safe($number)));

            return self::FAILURE;
        }

        try {
            $bulk->apply(Actor::console(), null, $share, [$grant->relative_path], GrantChange::revoke($grant->user_id));
        } catch (InvalidBulkAction $refused) {
            $this->error('Refused: '.$refused->reason);

            return self::FAILURE;
        }
        $this->info('Rule removed on '.$this->describeShare($share).'.');

        return self::SUCCESS;
    }
}
