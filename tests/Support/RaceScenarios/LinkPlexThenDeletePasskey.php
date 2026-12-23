<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Account\PasskeyDeleteController;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\DeletePasskey as DeletePasskeyAction;

/**
 * An account (the first argument) links Plex, which is committed, and then deletes its only passkey through
 * PasskeyDeleteController::destroy, stopping at the barrier point `login-methods.check` after the change. Plex is the
 * only way left, and an operator switches it off at the same time: of the two, one is refused. Reports what came of
 * each step.
 */
final class LinkPlexThenDeletePasskey implements RaceScenario
{
    public function __construct(private readonly IdentityLinker $linker, private readonly PasskeyDeleteController $controller) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $intent = LinkIntent::query()->where('user_id', $user->getKey())->whereNull('used_at')->firstOrFail();

        try {
            $this->linker->link($user, $intent, new IdentityClaim(LoginMethod::Plex, 'plex', $arguments[1]));
        } catch (LinkRefused $refused) {
            return ['linked' => false, 'reason' => $refused->reason, 'removed' => false];
        }

        $passkey = $user->passkeys()->firstOrFail();
        $request = Request::create('/user/passkeys/'.$passkey->getKey(), 'DELETE', server: ['HTTP_ACCEPT' => 'application/json']);
        DB::beginTransaction();
        $response = $this->controller->destroy($request, $passkey, app(DeletePasskeyAction::class), app(LoginMethodGuard::class), $user);
        if ($response->getStatusCode() === 422) {
            DB::rollBack();

            return ['linked' => true, 'removed' => false];
        }
        DB::commit();

        return ['linked' => true, 'removed' => true];
    }
}
