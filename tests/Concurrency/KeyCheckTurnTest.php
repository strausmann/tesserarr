<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\Mail\TestKeys;

/*
| One account sends three key checks at the same moment, in processes of their own, with the slots in the database
| cache as an installation keeps them. It gets one of the three slots; another account uploads its key meanwhile.
*/

beforeEach(function () {
    (new RolesSeeder)->run();
    config(['cache.default' => 'database']);
});

afterEach(function () {
    foreach (['model_has_roles', 'users', 'cache', 'cache_locks'] as $table) {
        DB::table($table)->delete();
    }
    (new RolesSeeder)->run();
});

it('lets one account hold one slot only, so another account can still hand in its key', function () {
    [$public] = TestKeys::pair();
    $key = (string) tempnam(sys_get_temp_dir(), 'turn-key-');
    file_put_contents($key, $public);
    $release = $key.'.release';
    // A check that lasts until the test lets it end (at most a minute).
    $slow = (string) tempnam(sys_get_temp_dir(), 'turn-check-');
    file_put_contents($slow, '<?php for ($i = 0; $i < 1200 && ! file_exists('.var_export($release, true).'); $i++) { usleep(50000); }'
        .' echo json_encode(["facts" => ["reason" => null, "fingerprint" => "AB"]]);');
    User::factory()->create(['username' => 'turn-alice']);
    $bob = User::factory()->create(['username' => 'turn-bob']);

    $start = fn (): InvokedProcess => Process::path(base_path())->timeout(120)
        ->env(['APP_ENV' => 'testing', 'CACHE_STORE' => 'database', 'TESSERARR_TEST_BARRIER' => 'advisory', 'TESSERARR_TEST_BARRIER_POINT' => 'email.claim', 'TESSERARR_TEST_BARRIER_KEY' => '1'])
        ->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'email.claim', 'CheckKeySlowly', 'turn-alice', $slow, $key]);
    $children = [$start(), $start(), $start()];

    try {
        // Until the three have got as far as they get: one check runs and two were refused, or all slots are held.
        $slots = fn (): int => DB::table('cache_locks')->where('key', 'like', '%pgp-key-check:console:%')->count();
        $ended = fn (): int => count(array_filter($children, fn (InvokedProcess $child) => ! $child->running()));
        $deadline = microtime(true) + 60;
        while (! ($slots() === 3 || ($slots() === 1 && $ended() === 2)) && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $this->actingAs($bob)->withSession(confirmedFor($bob, SecurityAction::PgpKey))->from('/account')
            ->put('/account/pgp-key', ['pgp_public_key' => $public])
            ->assertSessionHasNoErrors();

        expect($bob->fresh()?->pgp_public_key)->not->toBeNull();
    } finally {
        touch($release);
        $output = array_map(fn (InvokedProcess $child) => $child->wait()->output(), $children);
        foreach ([$key, $slow, $release] as $file) {
            @unlink($file);
        }
    }

    $results = array_map(function (string $out): mixed {
        $lines = explode("\n", trim($out));

        return json_decode((string) end($lines), true)['result'] ?? $out;
    }, $output);
    sort($results);

    expect($results)->toBe(['ok', 'running', 'running']);
});
