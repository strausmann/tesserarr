<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\OidcProvider;
use App\Identity\ProviderBusy;
use App\Identity\ProviderSlots;
use App\Mfa\UpstreamMfaTrust;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
| ADR-0048: a sign-in provider that does not answer holds only a part of the PHP threads, and a healthy one is not
| turned away for it.
*/

/** Holds $count places of $name (`all`, or a provider) as a request that started $seconds ago would. */
function holdPlaces(string $name, int $count, float $seconds = 5, int $ttl = 30): void
{
    $key = $name === 'all' ? 'sign-in-provider:all' : 'sign-in-provider:'.hash('sha256', $name);
    for ($i = 0; $i < $count; $i++) {
        Cache::add("{$key}:{$i}", microtime(true) - $seconds, $ttl);
    }
}

/** @return float the seconds until the refusal */
function secondsToRefusal(ProviderSlots $slots, string $provider): float
{
    $start = microtime(true);
    expect(fn () => $slots->run($provider, fn () => test()->fail('asked although no place was free')))->toThrow(ProviderBusy::class);

    return microtime(true) - $start;
}

it('gives the place back after the request, also after one that failed', function () {
    $slots = new ProviderSlots(total: 1, perProvider: 1, wait: 0.0);

    expect($slots->run('idp:443', fn () => 'answer'))->toBe('answer')
        ->and(fn () => $slots->run('idp:443', fn () => throw new RuntimeException('no answer')))->toThrow(RuntimeException::class)
        ->and($slots->run('idp:443', fn () => 'again'))->toBe('again');
});

it('leaves a place that is another request\'s by now, after one that outlived its own', function () {
    $slots = new ProviderSlots(total: 1, perProvider: 1, wait: 0.0, hold: 2);

    $slots->run('idp:443', function () {
        usleep(2_100_000);
        // Its places have run out, and the next request has taken them.
        holdPlaces('idp:443', 1, seconds: 0);
        holdPlaces('all', 1, seconds: 0);
    });

    secondsToRefusal($slots, 'idp:443');
    secondsToRefusal($slots, 'other:443');
});

it('counts the requests that are under way', function () {
    $slots = new ProviderSlots(total: 2, perProvider: 1, wait: 0.0);

    $slots->run('idp:443', function () use ($slots) {
        secondsToRefusal($slots, 'idp:443');
        expect($slots->run('other:443', fn () => 'served'))->toBe('served');
    });
});

it('turns a request away at once when every place is held for long', function () {
    holdPlaces('idp:443', 2);

    expect(secondsToRefusal(new ProviderSlots(total: 3, perProvider: 2), 'idp:443'))->toBeLessThan(0.5);
});

it('waits while a holder is young, and no longer', function () {
    holdPlaces('idp:443', 1, seconds: 0);

    expect(secondsToRefusal(new ProviderSlots(total: 2, perProvider: 1, wait: 0.4, patience: 5), 'idp:443'))->toBeGreaterThanOrEqual(0.4)->toBeLessThan(2.0)
        ->and(secondsToRefusal(new ProviderSlots(total: 2, perProvider: 1, wait: 5, patience: 0.4), 'idp:443'))->toBeLessThan(2.0);
});

it('takes the place that comes free while it waits, and one whose holder died', function () {
    holdPlaces('idp:443', 1, seconds: 0, ttl: 1);

    expect((new ProviderSlots(total: 2, perProvider: 1, wait: 3, patience: 5))->run('idp:443', fn () => 'served'))->toBe('served');
});

it('leaves a healthy provider its place beside a silent one, up to the limit of all', function () {
    holdPlaces('silent:443', 2);
    holdPlaces('all', 2);
    $slots = new ProviderSlots(total: 3, perProvider: 2, wait: 0.0);

    expect($slots->run('healthy:443', fn () => 'served'))->toBe('served');

    Cache::add('sign-in-provider:all:2', microtime(true) - 5, 30);
    secondsToRefusal($slots, 'healthy:443');
});

it('counts the cores as the web server does: the CPU set, and a quota rounded down', function (string $list, array $limits, int $cores) {
    $root = sys_get_temp_dir().'/cgroup-'.bin2hex(random_bytes(8));
    mkdir($root.'/cpu', recursive: true);
    file_put_contents($root.'/status', "Name:\tphp\nCpus_allowed_list:\t{$list}\n");
    foreach ($limits as $file => $content) {
        file_put_contents($root.'/'.$file, $content."\n");
    }

    expect(ProviderSlots::cores($root.'/status', $root))->toBe($cores);
})->with([
    'half a CPU' => ['0-7', ['cpu.max' => '50000 100000'], 1],
    'one CPU' => ['0-7', ['cpu.max' => '100000 100000'], 1],
    'one and a half' => ['0-7', ['cpu.max' => '150000 100000'], 1],
    'two CPUs' => ['0-7', ['cpu.max' => '200000 100000'], 2],
    'no quota' => ['0-7', ['cpu.max' => 'max 100000'], 8],
    'a quota above the set' => ['0,2-3', ['cpu.max' => '800000 100000'], 3],
    'cgroup version 1' => ['0-7', ['cpu/cpu.cfs_quota_us' => '150000', 'cpu/cpu.cfs_period_us' => '100000'], 1],
    'cgroup version 1 without a quota' => ['0-7', ['cpu/cpu.cfs_quota_us' => '-1', 'cpu/cpu.cfs_period_us' => '100000'], 8],
    'no limits to read' => ['0-7', [], 8],
]);

it('leaves threads for everything else, on a host with few cores too', function (int $cores, int $places) {
    // The web server starts two threads per core.
    expect(ProviderSlots::totalFor($cores))->toBe($places)->toBeLessThan(2 * $cores);
})->with([[1, 1], [2, 3], [4, 4], [8, 8], [32, 32]]);

it('lets one provider have three quarters of the places at most, and at least one', function (int $total, int $most) {
    $slots = new ProviderSlots(total: $total, wait: 0.0);

    holdPlaces('idp:443', $most - 1);
    expect($slots->run('idp:443', fn () => 'served'))->toBe('served');

    holdPlaces('idp:443', $most);
    secondsToRefusal($slots, 'idp:443');
})->with([[1, 1], [3, 2], [4, 3], [5, 3], [6, 4], [7, 5], [8, 6]]);

it('refuses to be asked inside a transaction', function () {
    expect(fn () => DB::transaction(fn () => (new ProviderSlots)->run('idp:443', fn () => null)))->toThrow(LogicException::class);
});

it('tells a person that the sign-in service is not answering instead of failing', function () {
    OidcProvider::query()->create([
        'slug' => 'home', 'display_name' => 'Home', 'issuer' => 'https://idp.example.org/', 'client_id' => 'tesserarr-client',
        'client_secret' => 'synthetic-client-secret', 'enabled' => true, 'mfa_trust' => UpstreamMfaTrust::RequireOwnFactor, 'max_age' => 300, 'sort_order' => 0,
    ]);
    // The real client, and every place taken: nothing leaves this test.
    holdPlaces('idp.example.org:443', 64);
    holdPlaces('plex.tv:443', 64);
    enablePlex();

    $this->post(route('oidc.start', ['provider' => 'home']))->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('auth.provider_busy')]);
    $this->post(route('plex.start'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('auth.provider_busy')]);
});

it('says on the way back from a provider that it does not answer, not that the sign-in failed', function () {
    $provider = oidcProvider();
    $location = (string) $this->post(route('oidc.start', ['provider' => $provider->slug]))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    session()->save();
    allProviderPlacesTaken();

    $this->get(route('oidc.callback', ['provider' => $provider->slug, 'code' => 'synthetic-code', 'state' => $query['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors(['oidc' => __('auth.provider_busy')]);
});

it('says on the way back from plex that it does not answer', function () {
    fakePlex();
    enablePlex();
    $this->post(route('plex.start'))->assertRedirect();
    allProviderPlacesTaken();

    $this->get(route('plex.callback'))->assertRedirect(route('login'))->assertSessionHasErrors(['plex' => __('auth.provider_busy')]);
});
