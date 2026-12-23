<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Http\Controllers\Admin\OidcProviderController;
use App\Identity\LoginMethodGuard;
use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the OIDC provider given as the second argument as the operator named in the first, through
 * OidcProviderController::destroy (what the route calls), which runs LoginMethodGuard::assertNoneLockedOut and stops
 * at the barrier point `login-methods.check` after the change, before the locks and the count. The third argument is
 * an account the change concerns (its lock is what the other side waits on).
 * Like DeletePasskey, the deletion commits only once the other side has counted as well or waits at the advisory lock
 * of that account: with the lock exactly one of two changes that leave the account one way in wins, without it both
 * count the other way still there and both commit.
 */
final class DeleteProvider implements RaceScenario
{
    private const WAIT_SECONDS = 10.0;

    public function __construct(private readonly OidcProviderController $controller, private readonly ConfirmationProofs $proofs) {}

    public function run(array $arguments): mixed
    {
        [$operatorName, $providerId, $accountId] = $arguments;
        $operator = User::query()->where('username', $operatorName)->firstOrFail();
        $signal = self::signalConnection();
        $key = (int) Env::get('TESSERARR_TEST_BARRIER_KEY') + 1;

        $session = new Store('race', new ArraySessionHandler(120));
        $session->start();
        $this->proofs->issue($session, $operator, SecurityAction::OidcProvider, ProofKind::Passkey);
        $request = Request::create('/settings/sign-in/oidc/'.$providerId, 'DELETE', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setLaravelSession($session);

        DB::beginTransaction();

        $response = $this->controller->destroy($request, (int) $providerId, $operator);
        if ($response->getStatusCode() === 422) {
            DB::rollBack();

            return ['removed' => false, 'affected' => json_decode((string) $response->getContent(), true)['affected'] ?? null];
        }

        // "I have counted": a shared lock held on a connection of its own.
        $signal->select('select pg_advisory_lock_shared(?)', [$key]);

        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline && ! self::otherSideDone($signal, $key, (int) $accountId)) {
            usleep(10_000);
        }

        DB::commit();
        $signal->disconnect();

        return ['removed' => true];
    }

    /** Both sides have counted, or the other one waits at the lock of the account or of the guard. */
    private static function otherSideDone(ConnectionInterface $signal, int $key, int $userId): bool
    {
        $counted = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and granted and mode = 'ShareLock' and classid = 0 and objid = ? and objsubid = 1",
            [$key],
        );
        $waiting = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and not granted and objsubid = 1 and ((classid::bigint << 32) | objid::bigint) in (hashtext(?)::bigint, hashtext(?)::bigint)",
            [LoginMethodGuard::lockKey($userId), LoginMethodGuard::GLOBAL_LOCK],
        );

        return $counted >= 2 || $waiting >= 1;
    }

    private static function signalConnection(): ConnectionInterface
    {
        config(['database.connections.race_signal' => config('database.connections.'.config('database.default'))]);
        DB::purge('race_signal');

        return DB::connection('race_signal');
    }
}
