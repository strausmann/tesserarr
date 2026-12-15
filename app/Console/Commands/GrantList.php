<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Catalog\Grant;
use App\Console\Commands\Concerns\FindsAccounts;
use App\Console\Support\TerminalText;
use Illuminate\Console\Command;

final class GrantList extends Command
{
    use FindsAccounts;

    protected $signature = 'tesserarr:grant:list
        {--user= : only the rules of this account, by username}';

    protected $description = 'List the grant rules: share, folder and who they are for';

    public function handle(): int
    {
        $query = Grant::query()->with(['share:id,name', 'user:id,username']);
        if (is_string($this->option('user'))) {
            $user = $this->findAccount($this->option('user'));
            if ($user === null) {
                return self::FAILURE;
            }
            $query->where('user_id', $user->id);
        }

        $rows = [];
        foreach ($query->orderBy('media_share_id')->orderByRaw('relative_path collate "C"')->orderBy('id')->cursor() as $rule) {
            $rows[] = [
                TerminalText::safe((string) $rule->share?->name),
                TerminalText::safe($rule->relative_path === '' ? '(whole share)' : $rule->relative_path),
                ($rule->user === null ? 'everybody' : TerminalText::safe($rule->user->username)).($rule->orphaned_at !== null ? ' (orphaned: its folder is gone, the rule does nothing)' : ''),
            ];
        }

        if ($rows === []) {
            $this->info('There is no grant rule.');

            return self::SUCCESS;
        }
        $this->table(['Share', 'Folder', 'For'], $rows);

        return self::SUCCESS;
    }
}
