<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Concurrency\ConcurrencyBarrier;
use App\Identity\AttemptToAuthenticateThroughGate;
use App\Identity\PasskeyLoginController;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Symfony\Component\Finder\Finder;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| Every session starts in SignInGate (ADR-0037): each door, raced by a change of the account between its own check and
| the gate, and no other sign-in of the web guard anywhere.
*/

/** Runs $change once, when a door reaches the gate: after its own check, before the account is read for the session. */
function atTheGate(Closure $change): void
{
    app()->instance(ConcurrencyBarrier::class, new class($change) implements ConcurrencyBarrier
    {
        public function __construct(private ?Closure $change) {}

        public function reached(string $point): void
        {
            if ($point === 'sign-in.enter' && $this->change !== null) {
                [$change, $this->change] = [$this->change, null];
                $change();
            }
        }
    });
}

/**
 * The account and the request that signs it in through $door.
 *
 * @return array{0: Closure(): User, 1: Closure(): mixed, 2: Closure(User): void} account, sign-in, switching the way off
 */
function door(string $door): array
{
    $off = fn (string $table) => fn (User $user) => DB::table($table)->where('user_id', $user->id)->update(['disabled_at' => now()]);
    $passwordOff = fn (User $user) => DB::table('users')->where('id', $user->id)->update(['password_disabled_at' => now()]);
    $kim = fn () => User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $authenticator = new VirtualAuthenticator;

    switch ($door) {
        case 'password':
            return [$kim, fn () => test()->post(route('login.store'), ['login' => 'kim', 'password' => 'password']), $passwordOff];
        case 'totp':
            $secret = '';

            return [
                function () use ($kim, &$secret): User {
                    $user = $kim();
                    $secret = withConfirmedTotp($user);

                    return $user;
                },
                function () use (&$secret): mixed {
                    test()->post(route('login.store'), ['login' => 'kim', 'password' => 'password']);

                    return test()->post(route('two-factor.login.store'), ['code' => totpCode($secret)]);
                },
                $passwordOff,
            ];
        case 'passkey':
            return [
                function () use ($kim, $authenticator): User {
                    $user = $kim();
                    registerPasskeyFor($user, $authenticator);
                    auth()->logout();
                    session()->flush();

                    return $user;
                },
                function () use ($authenticator): mixed {
                    $options = test()->getJson(route('passkey.login-options'))->json('options');

                    return test()->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)]);
                },
                $off('passkeys'),
            ];
        case 'oidc':
            $provider = oidcProvider();

            return [
                function () use ($kim, $provider): User {
                    $user = $kim();
                    $user->identities()->create(['method' => 'oidc', 'provider_key' => $provider->key(), 'subject' => 'subject-1', 'email' => null]);

                    return $user;
                },
                fn () => oidcSignIn($provider, ['sub' => 'subject-1']),
                $off('identities'),
            ];
        case 'plex':
            config(['app.url' => 'https://tesserarr.example.org']);
            fakePlex();
            enablePlex();

            return [fn () => plexAccount(4711), fn () => plexSignIn(), $off('identities')];
        case 'header':
            config(['app.url' => 'https://tesserarr.example.org']);
            enableHeaderAuth();

            return [fn () => headerAccount('portal-user-1'), fn () => headerEntry(), $off('identities')];
        case 'invitation':
            $account = null;

            return [
                function () use ($kim, &$account): User {
                    return $account = $kim();
                },
                function () use (&$account): mixed {
                    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $account);
                    test()->post(route('invite.reserve'), ['token' => $issued->plainToken])->assertRedirect();
                    $id = $issued->invitation->getKey();
                    $password = 'a-long-new-password-1';

                    return test()->post(route('invite.password', $id), ['password' => $password, 'password_confirmation' => $password, 'second_factor_acknowledged' => true]);
                },
                $passwordOff,
            ];
    }
    throw new LogicException($door);
}

dataset('doors', ['password', 'totp', 'passkey', 'oidc', 'plex', 'header', 'invitation']);

it('signs in through each door while nothing changes', function (string $door) {
    [$account, $signIn] = door($door);
    $user = $account();

    $signIn();

    $this->assertAuthenticatedAs($user);
})->with('doors');

it('lets nobody in whose account changed between the check of the door and the session', function (string $door, string $change) {
    [$account, $signIn, $switchOff] = door($door);
    $user = $account();
    atTheGate(fn () => match ($change) {
        'way switched off' => $switchOff($user),
        'sign-ins ended' => SignInEpoch::raise(User::query()->findOrFail($user->id)),
        'locked' => DB::table('users')->where('id', $user->id)->update(['locked_at' => now()]),
    });

    $signIn();

    $this->assertGuest();
})->with('doors')->with(['way switched off', 'sign-ins ended', 'locked']);

it('refuses a password that was replaced between its check and the session', function () {
    [$account, $signIn] = door('password');
    $user = $account();
    atTheGate(fn () => DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('another-long-password-2')]));

    $signIn();

    $this->assertGuest();
});

/**
 * Every call in $source that can start a session, as "line ->method". The search reads text, not code: it takes any
 * method or static call of these names, whatever stands before it. It cannot see a method name held in a variable
 * ($guard->{$name}()), a callable array ([$guard, 'login']), a package that signs in by itself (the test below holds
 * those we know) or a write of the session keys of the guard.
 *
 * @return list<string>
 */
function sessionStarts(string $source): array
{
    preg_match_all('/(?:->|::)\\s*(login|loginUsingId|once|onceUsingId|onceBasic|basic|attempt|attemptWhen|setUser)\\s*\\(/i', $source, $matches, PREG_OFFSET_CAPTURE);

    return array_map(fn (array $match) => (substr_count(substr($source, 0, $match[1]), "\n") + 1).' ->'.$match[0], $matches[1]);
}

it('sees a sign-in however it is written', function (string $call) {
    expect(sessionStarts("<?php\n\n{$call};"))->toHaveCount(1)->each->toStartWith((3 + substr_count($call, "\n")).' ->');
})->with([
    "auth('web')->login(\$user)", 'auth()->login($user)', "Auth::guard('web')->login(\$user)", 'Auth::login($user)',
    '$this->guard->login($user)', 'Auth::loginUsingId(1)', 'Auth::onceUsingId(1)', 'Auth::once([])', 'auth()->setUser($user)',
    'Auth::attempt([])', 'Auth::attemptWhen([], fn () => true)', 'Auth::onceBasic()', "auth()->guard()\n    ->Login(\$user)",
]);

it('starts no session anywhere but in the gate', function () {
    // "path ->method" => how often, and why it may.
    $allowed = [
        'app/Identity/SignInGate.php ->login' => [1, 'the gate'],
        'app/Testing/E2eLoginController.php ->login' => [1, 'the browser tests sign in without a door; in the e2e image only (App\\Runtime\\E2eImage)'],
        'app/Providers/FortifyServiceProvider.php ->attempt' => [1, 'PasswordSignIn::attempt checks a password and starts no session'],
        'app/Console/Commands/MigrateCommand.php ->attempt' => [1, 'a method of the command itself'],
    ];
    $calls = [];
    foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes'), base_path('bootstrap')])->exclude('cache') as $file) {
        $path = str_replace('\\', '/', Str::after($file->getPathname(), base_path().DIRECTORY_SEPARATOR));
        foreach (sessionStarts($file->getContents()) as $call) {
            [$line, $method] = explode(' ', $call);
            $calls["{$path} {$method}"][] = "{$path}:{$line} {$method}";
        }
    }

    $unexpected = [];
    foreach ($calls as $key => $places) {
        if (count($places) !== ($allowed[$key][0] ?? 0)) {
            array_push($unexpected, ...$places);
        }
    }

    expect($unexpected)->toBe([], 'a session starts outside App\\Identity\\SignInGate, or an excepted file got a second call: '.implode(', ', $unexpected))
        ->and(array_keys(array_diff_key($allowed, $calls)))->toBe([], 'an exception that matches nothing any more');
});

it('puts the gate where the packages would sign in themselves', function () {
    expect(app(AttemptToAuthenticate::class))->toBeInstanceOf(AttemptToAuthenticateThroughGate::class)
        ->and(Route::getRoutes()->getByName('passkey.login')?->getControllerClass())->toBe(PasskeyLoginController::class);

    $packages = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->getActionName())->filter(fn (string $action) => str_starts_with($action, 'Laravel\Passkeys\Http\Controllers\PasskeyLoginController')
        || str_starts_with($action, 'Laravel\Fortify\Http\Controllers\RegisteredUserController'));
    expect($packages->all())->toBe([]);
});
