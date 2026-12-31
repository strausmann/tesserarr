<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Connections\ConnectionKind;
use App\Invitations\Invitation;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Satellites\Satellite;
use App\Settings\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| Every command that changes something leaves an audit entry of the console
| (Actor::cli), so the log shows what an operator did without the interface
| (Spec 16, task 23). Each case sets the scene, runs the command and reads
| what the log gained: entries made while the scene was set do not count.
|
| A command that is new has to be put in one of the three lists below, so
| the question "does it write an audit entry?" is answered once, here.
*/

/** Commands that change data and are run below, one case each. */
const AUDITED_COMMANDS = [
    'tesserarr:invite',
    'tesserarr:invite:revoke',
    'tesserarr:invite:recovery',
    'tesserarr:user:lock',
    'tesserarr:user:unlock',
    'tesserarr:role:assign',
    'tesserarr:grant:set',
    'tesserarr:token:issue',
    'tesserarr:token:revoke',
    'tesserarr:satellite:register',
    'tesserarr:satellite:revoke',
    'tesserarr:connection:test',
    'tesserarr:settings:set',
    'tesserarr:index:rebuild',
    'tesserarr:setup-code',
    'tesserarr:start',
    'tesserarr:email:release-expired',
    'tesserarr:pii:rotate',
];

/** Commands that change nothing a person could ask about afterwards. */
const READ_ONLY_COMMANDS = [
    'tesserarr:grant:list',
    'tesserarr:settings:get',
    'tesserarr:selftest',
    'tesserarr:health',
    // What the first run lacks, read from the state (task 22a).
    'tesserarr:setup:status',
    // Asks GitHub for the newest release and keeps the answer in the cache.
    'tesserarr:release-check',
    // Notes what a stored PGP key says of itself; derived from the key, no decision of anybody.
    'tesserarr:pgp:check-keys',
    // The satellite process: it has no database to write an entry to; its
    // work arrives as jobs the central instance audits.
    'tesserarr:satellite:run',
];

/**
 * Commands whose proof needs a set-up of their own: file and test name.
 *
 * @var array<string, array{0: string, 1: string}>
 */
const AUDITED_ELSEWHERE = [
    'tesserarr:migrate' => ['tests/Feature/Console/MigrateCommandTest.php', 'writes an audit entry of the console after a migration'],
    'tesserarr:restore' => ['tests/Feature/Console/RestoreReconciliationTest.php', 'writes an audit entry of the console after a restore'],
    // An entry only when something was deleted: the scene needs old entries (task P3, ADR-0021).
    'tesserarr:audit:prune' => ['tests/Feature/Console/AuditPruneCommandTest.php', 'prunes, says how many and leaves one entry of the console'],
];

/**
 * Sets the scene for $command and returns its arguments.
 *
 * @return array<string, mixed>
 */
function cliAuditScene(string $command): array
{
    $operator = fn () => User::factory()->operator()->create(['username' => 'alice']);
    $bob = fn () => User::factory()->withRole(Roles::USER)->create(['username' => 'bob']);

    switch ($command) {
        case 'tesserarr:invite:revoke':
            Artisan::call('tesserarr:invite');

            return ['id' => (string) Invitation::query()->sole()->id];
        case 'tesserarr:invite:recovery':
            $bob();

            return ['username' => 'bob'];
        case 'tesserarr:user:lock':
            $operator();
            $bob();

            return ['username' => 'bob'];
        case 'tesserarr:user:unlock':
            $operator();
            $bob()->forceFill(['locked_at' => now()])->save();

            return ['username' => 'bob'];
        case 'tesserarr:role:assign':
            $bob();

            return ['username' => 'bob', 'role' => 'operator'];
        case 'tesserarr:grant:set':
            indexedShare(['Serien/Alpha']);
            $bob();

            return ['path' => 'Serien/Alpha', '--share' => 'series', '--user' => 'bob'];
        case 'tesserarr:token:issue':
            $bob();

            return ['username' => 'bob', '--name' => 'Sonarr', '--permission' => ['catalog.browse'], '--expires' => '30'];
        case 'tesserarr:token:revoke':
            $token = $bob()->createToken('old', ['catalog.browse'])->accessToken;

            return ['id' => (string) $token->id];
        case 'tesserarr:satellite:register':
            return ['name' => 'Garage'];
        case 'tesserarr:satellite:revoke':
            Artisan::call('tesserarr:satellite:register', ['name' => 'Garage']);
            expect(Satellite::query()->count())->toBe(1);

            return ['name' => 'Garage'];
        case 'tesserarr:connection:test':
            Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
            connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd']);

            return ['slug' => 'sonarr-hd'];
        case 'tesserarr:settings:set':
            return ['key' => 'ui.page_size', 'value' => '100'];
        case 'tesserarr:index:rebuild':
            indexedShare(['Serien/Alpha']);

            return ['share' => 'series'];
        case 'tesserarr:email:release-expired':
            Mail::fake();
            app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
            $alice = User::factory()->create();
            app(EmailConfirmation::class)->request($alice, 'squat@example.org', Actor::user($alice));
            test()->travel(EmailConfirmation::RESERVATION_HOURS + 1)->hours();

            return [];
        default:
            return [];
    }
}

it('audits every mutating command with Actor::cli', function (string $command) {
    $arguments = cliAuditScene($command);
    $after = (int) AuditEntry::query()->max('id');

    $exit = Artisan::call($command, $arguments);

    $gained = AuditEntry::query()->where('id', '>', $after)->get();
    expect($exit)->toBe(0, Artisan::output())
        ->and($gained)->not->toBeEmpty("{$command} wrote no audit entry")
        ->and($gained->pluck('actor_type')->unique()->all())->toBe([Actor::CLI]);
})->with(AUDITED_COMMANDS);

it('has every tesserarr command in exactly one list', function () {
    $all = collect(array_keys(Artisan::all()))
        ->filter(fn (string $name) => str_starts_with($name, 'tesserarr:') && ! str_starts_with($name, 'tesserarr:test:'))
        ->values()->all();
    $listed = [...AUDITED_COMMANDS, ...READ_ONLY_COMMANDS, ...array_keys(AUDITED_ELSEWHERE)];

    expect(array_values(array_diff($all, $listed)))->toBe([], 'a command is in no list of CliAuditTest')
        ->and(array_values(array_diff($listed, $all)))->toBe([], 'a listed command does not exist')
        ->and(count($listed))->toBe(count(array_unique($listed)));
});

it('finds the proof of every command audited elsewhere', function (string $command, string $file, string $title) {
    expect((string) file_get_contents(base_path($file)))->toContain("it('{$title}'");
})->with(collect(AUDITED_ELSEWHERE)->map(fn (array $proof, string $command) => [$command, ...$proof])->all());
