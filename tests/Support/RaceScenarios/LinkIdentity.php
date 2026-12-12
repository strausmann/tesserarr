<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProvider;
use App\Models\User;

/**
 * Binds the OIDC subject in the third argument to the account in the first
 * (a username) at the provider in the second (its id), through
 * IdentityLinker::link with a fresh intent. The call stops at the barrier
 * point `identity.link`, after the lookup of the subject missed and before the
 * identity is inserted: two accounts that bind one subject both pass the
 * lookup, and the unique index has to decide. Reports "ok" or the refusal.
 */
final class LinkIdentity implements RaceScenario
{
    public function __construct(private readonly IdentityLinker $linker) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $provider = OidcProvider::query()->findOrFail((int) $arguments[1]);
        $intent = LinkIntent::query()->forceCreate([
            'user_id' => $user->getKey(),
            'session_id_hash' => hash('sha256', 'race-session-'.$user->getKey()),
            'target_method' => LoginMethod::Oidc->value,
            'target_provider_id' => $provider->getKey(),
            'token_hash' => hash('sha256', 'race-token-'.$user->getKey()),
            'expires_at' => now()->addMinutes(5),
        ]);

        try {
            $this->linker->link($user, $intent, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $arguments[2]));
        } catch (LinkRefused $refused) {
            return ['outcome' => 'refused: '.$refused->reason, 'message' => $refused->shown()];
        }

        return ['outcome' => 'ok'];
    }
}
