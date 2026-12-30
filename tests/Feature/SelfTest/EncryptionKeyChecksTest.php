<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use App\Privacy\PiiEncrypter;
use App\Privacy\PiiKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| The two checks of the self-test that try the keys on what is stored:
| `stored_secrets` (APP_KEY) and `personal_data` (TESSERARR_PII_KEY and the
| blind index key). A restore with the wrong .env leaves well-formed keys that
| open nothing; the check of the key's shape does not see that.
*/

const STORED_SECRET_MARKER = 'marker-api-key-0001';

/** @return array{status: string, code: string, params: array<string, mixed>, message: string} */
function keyCheck(string $id): array
{
    Artisan::call('tesserarr:selftest', ['--json' => true]);

    foreach (json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['checks'] as $check) {
        if ($check['id'] === $id) {
            return $check;
        }
    }
    throw new RuntimeException("no check {$id}");
}

function storedConnection(): void
{
    DB::table('connections')->insert([
        'kind' => 'sonarr', 'slug' => 'stored', 'name' => 'Stored', 'base_url' => 'http://sonarr.example.invalid',
        'api_key' => app('encrypter')->encryptString(STORED_SECRET_MARKER), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function useAnotherAppKey(): void
{
    config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc')), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    Model::encryptUsing(null);
}

function selftestPiiKeys(array $pii): void
{
    config(['tesserarr.pii' => [...config('tesserarr.pii'), ...$pii]]);
    app()->forgetInstance(PiiKeys::class);
    app()->forgetInstance(PiiEncrypter::class);
}

it('says that there is nothing to check on an empty instance', function (string $id) {
    expect(keyCheck($id))->toMatchArray(['status' => 'ok', 'code' => 'nothing']);
})->with(['stored_secrets', 'personal_data']);

it('reads what is stored with the right keys', function () {
    storedConnection();
    User::factory()->withConfirmedEmail()->create();

    expect(keyCheck('stored_secrets'))->toMatchArray(['status' => 'ok', 'code' => 'ok', 'params' => ['count' => 1]])
        ->and(keyCheck('personal_data'))->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('fails for another APP_KEY and leaves the personal data alone', function () {
    storedConnection();
    User::factory()->withConfirmedEmail()->create();
    useAnotherAppKey();

    $check = keyCheck('stored_secrets');

    expect($check)->toMatchArray(['status' => 'fail', 'code' => 'unreadable', 'params' => ['column' => 'connections.api_key']])
        ->and($check['message'])->toContain('APP_KEY')->not->toContain(STORED_SECRET_MARKER)
        ->and(keyCheck('personal_data'))->toMatchArray(['status' => 'ok']);
});

it('fails when only one of several stored secrets cannot be read', function () {
    storedConnection();
    User::factory()->withConfirmedEmail()->create();
    DB::table('users')->update(['two_factor_secret' => (new Encrypter(Encrypter::generateKey('aes-256-cbc'), 'aes-256-cbc'))->encrypt('x')]);

    expect(keyCheck('stored_secrets'))->toMatchArray(['status' => 'fail', 'code' => 'unreadable', 'params' => ['column' => 'users.two_factor_secret']]);
});

it('accepts a secret written with a previous APP_KEY that is still configured', function () {
    storedConnection();
    $old = (string) config('app.key');
    useAnotherAppKey();
    config(['app.previous_keys' => [$old]]);
    app()->forgetInstance('encrypter');

    expect(keyCheck('stored_secrets'))->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('fails for another TESSERARR_PII_KEY and shows no address', function () {
    $user = User::factory()->withConfirmedEmail()->create();
    $address = $user->email;
    selftestPiiKeys(['key' => Str::random(32), 'previous_keys' => null]);

    $check = keyCheck('personal_data');

    expect($check)->toMatchArray(['status' => 'fail', 'code' => 'unreadable', 'params' => ['column' => 'users.email']])
        ->and($check['message'])->toContain('TESSERARR_PII_KEY')->not->toContain((string) $address);
});

it('fails for another TESSERARR_BLIND_INDEX_KEY and is content once the previous one is named', function () {
    User::factory()->withConfirmedEmail()->create();
    $old = (string) config('tesserarr.pii.blind_index_key');

    selftestPiiKeys(['blind_index_key' => Str::random(40)]);
    expect(keyCheck('personal_data'))->toMatchArray(['status' => 'fail', 'code' => 'index_mismatch', 'params' => ['column' => 'users.email_bidx']]);

    selftestPiiKeys(['blind_index_previous_key' => $old]);
    expect(keyCheck('personal_data'))->toMatchArray(['status' => 'ok']);
});

it('fails when the keys for personal data are refused', function () {
    User::factory()->withConfirmedEmail()->create();
    selftestPiiKeys(['key' => 'short']);

    expect(keyCheck('personal_data'))->toMatchArray(['status' => 'fail', 'code' => 'keys_refused', 'params' => ['reason' => 'pii_key_invalid']]);
});

it('fails, and does not pass, when the tables cannot be read', function () {
    DB::statement('alter table connections rename column api_key to api_key_gone');

    expect(keyCheck('stored_secrets'))->toMatchArray(['status' => 'fail', 'code' => 'error']);
});
