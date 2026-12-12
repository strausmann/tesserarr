<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('generates exactly 10 codes, stores only hashes, invalidates the previous set, accepts a code once', function () {
    $user = User::factory()->withTwoFactor()->create();
    $codes = app(RecoveryCodes::class);

    $first = $codes->regenerate($user, 'totp', 'totp');
    expect($first)->toHaveCount(10)
        ->and(array_unique($first))->toHaveCount(10)
        ->each->toMatch('/\A[a-z2-9]{5}-[a-z2-9]{5}\z/');

    // Only hashes: no stored value contains a code, with or without its dash.
    $stored = DB::table('recovery_codes')->where('user_id', $user->id)->get();
    expect($stored)->toHaveCount(10);
    foreach ($first as $code) {
        foreach ($stored as $row) {
            expect(json_encode($row))->not->toContain($code)->not->toContain(str_replace('-', '', $code));
        }
    }

    $second = $codes->regenerate($user, 'totp', 'totp');
    expect(array_intersect($first, $second))->toBe([])
        ->and($codes->consume($user, $first[0]))->toBeFalse()
        ->and($codes->consume($user, $second[0]))->toBeTrue()
        ->and($codes->consume($user, $second[0]))->toBeFalse()
        ->and($codes->remaining($user))->toBe(9);
});

it('accepts a code in upper case, without its dash or with spaces', function () {
    $user = User::factory()->withTwoFactor()->create();
    $codes = app(RecoveryCodes::class);
    [$a, $b, $c] = $codes->regenerate($user, 'totp', 'totp');

    expect($codes->consume($user, strtoupper($a)))->toBeTrue()
        ->and($codes->consume($user, str_replace('-', '', $b)))->toBeTrue()
        ->and($codes->consume($user, ' '.str_replace('-', ' - ', $c).' '))->toBeTrue()
        ->and($codes->consume($user, 'not-a-code'))->toBeFalse()
        ->and($codes->consume($user, ''))->toBeFalse();
});

it('accepts a code only for the account it belongs to', function () {
    $user = User::factory()->withTwoFactor()->create();
    $other = User::factory()->withTwoFactor()->create();
    $plain = app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
    app(RecoveryCodes::class)->regenerate($other, 'totp', 'totp');

    expect(app(RecoveryCodes::class)->consume($other, $plain[0]))->toBeFalse()
        ->and(app(RecoveryCodes::class)->consume($user, $plain[0]))->toBeTrue();
});

it('logs a new set and every use, never a code', function () {
    $user = User::factory()->withTwoFactor()->create();
    $plain = app(RecoveryCodes::class)->regenerate($user, 'passkey', '7');
    app(RecoveryCodes::class)->consume($user, $plain[3]);

    $made = AuditEntry::query()->where('action', AuditAction::RecoveryCodesGenerated->value)->sole();
    $used = AuditEntry::query()->where('action', AuditAction::RecoveryCodeUsed->value)->sole();
    expect($made->context)->toBe(['factor' => 'passkey'])
        ->and($used->subject_id)->toBe($user->id)
        ->and($used->context)->toBe(['left' => 9])
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain($plain[3]);
});

it('refuses a set for anything but a totp or passkey factor', function (string $factor, string $ref) {
    app(RecoveryCodes::class)->regenerate(User::factory()->create(), $factor, $ref);
})->with([
    'password' => ['password', 'x'],
    'empty ref' => ['totp', ''],
    'long ref' => ['passkey', str_repeat('1', 65)],
])->throws(InvalidArgumentException::class);

it('forgets the set of an account', function () {
    $user = User::factory()->withTwoFactor()->create();
    app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
    app(RecoveryCodes::class)->forget($user);

    expect(app(RecoveryCodes::class)->exists($user))->toBeFalse()
        ->and(app(RecoveryCodes::class)->remaining($user))->toBe(0);
});

// Review round 1, M6: a gentle key rotation keeps the codes, a hard one voids them.
it('accepts a code made under a key that APP_PREVIOUS_KEYS still lists', function () {
    $user = User::factory()->withTwoFactor()->create();
    $old = (string) config('app.key');
    [$a, $b] = app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
    expect(app(RecoveryCodes::class)->consume($user, $a))->toBeTrue();

    config(['app.previous_keys' => []]);
    expect(app(RecoveryCodes::class)->consume($user, $b))->toBeFalse();
});
