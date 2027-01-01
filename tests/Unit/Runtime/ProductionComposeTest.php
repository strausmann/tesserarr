<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

// deploy/compose.yaml and the satellite examples are read as data: that the
// stack starts with these limits was checked by starting it; this test keeps
// them from getting lost.
function productionServices(): array
{
    return Yaml::parseFile(dirname(__DIR__, 3).'/deploy/compose.yaml', 0)['services'];
}

/** A service with the `<<` merge keys of the file resolved by the parser. */
function productionService(string $name): array
{
    return productionServices()[$name];
}

const PRODUCTION_SERVICES = ['postgres', 'prepare', 'migrate', 'web', 'worker', 'scheduler', 'reverb'];

it('knows every service of the production stack', function () {
    expect(array_keys(productionServices()))->toBe(PRODUCTION_SERVICES);
});

it('gives no service new privileges, any capability by default or a writable image', function (string $name) {
    $service = productionService($name);

    expect($service['security_opt'] ?? [])->toContain('no-new-privileges:true')
        ->and($service['cap_drop'] ?? [])->toBe(['ALL'])
        ->and($service['read_only'] ?? false)->toBeTrue()
        ->and($service)->not->toHaveKeys(['privileged']);
})->with(PRODUCTION_SERVICES);

it('adds back only the capabilities a start needs', function (string $name) {
    $allowed = [
        'postgres' => ['CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'SETGID', 'SETUID'],
        'prepare' => ['CHOWN'],
    ];

    expect(productionService($name)['cap_add'] ?? [])->toBe($allowed[$name] ?? []);
})->with(PRODUCTION_SERVICES);

it('gives Reverb only the variables it needs, never APP_KEY or the keys of the personal data', function () {
    $reverb = productionService('reverb');

    expect($reverb)->not->toHaveKey('env_file')
        ->and(array_keys($reverb['environment']))->toEqualCanonicalizing([
            'TESSERARR_ROLE', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
            'BROADCAST_CONNECTION', 'REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME', 'REVERB_APP_ID', 'REVERB_APP_KEY',
            'REVERB_APP_SECRET', 'REVERB_ALLOWED_ORIGINS', 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION',
            'REVERB_APP_MAX_CONNECTIONS', 'REVERB_APP_RATE_LIMITING_ENABLED', 'REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS',
            'REVERB_APP_PING_INTERVAL', 'REVERB_SERVER_PORT', 'APP_URL', 'LOG_LEVEL',
        ]);
});

it('passes every documented setting of Reverb to the reverb container', function (string $page) {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/'.$page);
    // The rows of the tables only; REVERB_UPSTREAM is a setting of the web container.
    preg_match_all('/^\|[^|]*`REVERB_[A-Z_]+`[^|]*\|/m', $text, $rows);
    preg_match_all('/REVERB_[A-Z_]+/', implode("\n", $rows[0]), $names);
    $documented = array_values(array_diff($names[0], ['REVERB_UPSTREAM']));

    expect($documented)->toContain('REVERB_APP_PING_INTERVAL')
        ->and(array_values(array_diff($documented, array_keys(productionService('reverb')['environment']))))->toBe([]);
})->with([
    'website/src/content/docs/install/configuration.md',
    'website/src/content/docs/de/install/configuration.md',
]);

it('bounds the memory of the web container, which holds requests and answers in memory', function () {
    expect(productionService('web')['mem_limit'] ?? null)->toBe('${TESSERARR_WEB_MEMORY:-2g}');
});

it('hardens the satellite in every documented compose file', function (string $file) {
    $text = (string) file_get_contents(dirname(__DIR__, 3).'/'.$file);
    expect(preg_match('/```yaml\n(services:\n  tesserarr-satellite:.*?)```/s', $text, $match))->toBe(1);
    $satellite = Yaml::parse($match[1])['services']['tesserarr-satellite'];

    expect($satellite['security_opt'] ?? [])->toContain('no-new-privileges:true')
        ->and($satellite['cap_drop'] ?? [])->toBe(['ALL'])
        ->and($satellite['read_only'] ?? false)->toBeTrue()
        ->and($satellite['tmpfs'] ?? [])->toBe(['/tmp']);
})->with([
    'website/src/content/docs/install/satellite.md',
    'website/src/content/docs/de/install/satellite.md',
]);
