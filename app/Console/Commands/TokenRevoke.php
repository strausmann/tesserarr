<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Console\Support\TerminalText;
use App\Invitations\OpenLinks;
use App\Models\User;
use App\Tokens\TokenRevoker;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Sanctum\PersonalAccessToken;

final class TokenRevoke extends Command
{
    protected $signature = 'tesserarr:token:revoke
        {id : the id of the token of an account (the number before the bar, shown in the token list); a satellite is revoked with tesserarr:satellite:revoke}
        {--revoke-invitations : also revoke the open invitation links issued with it}';

    protected $description = 'Revoke an API token: it stops working at once';

    public function handle(TokenRevoker $revoker, OpenLinks $links): int
    {
        $id = (string) $this->argument('id');
        $token = preg_match('/^[1-9]\d{0,18}$/', $id) === 1 ? PersonalAccessToken::query()->where('tokenable_type', (new User)->getMorphClass())->find((int) $id) : null;

        if ($token === null) {
            $this->error(sprintf('No token with the id "%s".', TerminalText::safe($id)));

            return self::FAILURE;
        }

        try {
            $open = $links->issuedByToken((int) $token->getKey(), (int) $token->getAttribute('tokenable_id'))->count();
            $revoker->revoke($token, Actor::console(), (bool) $this->option('revoke-invitations'));
        } catch (ModelNotFoundException) {
            $this->error(sprintf('No token with the id "%s".', TerminalText::safe($id)));

            return self::FAILURE;
        }

        $this->info(sprintf('Token %d "%s" revoked.', $token->getKey(), TerminalText::safe((string) $token->getAttribute('name'))));
        if ($open > 0) {
            $this->info($this->option('revoke-invitations')
                ? sprintf('Open invitation links revoked: %d.', $open)
                : sprintf('%d open invitation links issued with it stay valid. Revoke them on the users page, or run this command with --revoke-invitations before the token is gone.', $open));
        }

        return self::SUCCESS;
    }
}
