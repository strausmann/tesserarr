<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Catalog\Grant;

beforeEach(function () {
    $this->share = indexedShare(['Serien/Alpha', 'Filme']);
    $this->bob = catalogFriend();
});

it('gives and takes away a grant by share name and username, and audits it as the console', function () {
    $this->artisan('tesserarr:grant:set', ['share' => 'series', 'path' => 'Serien/Alpha', '--user' => $this->bob->username])
        ->expectsOutputToContain('Rule written')->assertSuccessful();
    expect(Grant::query()->where('user_id', $this->bob->id)->pluck('relative_path')->all())->toBe(['Serien/Alpha']);

    $this->artisan('tesserarr:grant:set', ['share' => (string) $this->share->id, 'path' => 'Serien/Alpha', '--user' => $this->bob->username, '--remove' => true])
        ->expectsOutputToContain('Rule removed')->assertSuccessful();
    expect(Grant::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'grant.create')->sole()->actor_type)->toBe('cli');
});

it('gives the default grant without --user and says when nothing changed', function () {
    $this->artisan('tesserarr:grant:set', ['share' => 'Series', 'path' => 'Filme'])->assertSuccessful();
    $this->artisan('tesserarr:grant:set', ['share' => 'Series', 'path' => 'Filme'])->expectsOutputToContain('Nothing to change')->assertSuccessful();
    expect(Grant::query()->whereNull('user_id')->count())->toBe(1);
});

it('refuses an unknown share, account, folder and an unclean path', function () {
    $this->artisan('tesserarr:grant:set', ['share' => 'Nope', 'path' => 'Filme'])->expectsOutputToContain('No media share "Nope"')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['share' => 'Series', 'path' => 'Filme', '--user' => 'carol'])->expectsOutputToContain('No account with the username "carol"')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['share' => 'Series', 'path' => 'Gibtsnicht'])->expectsOutputToContain('does not know that folder')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['share' => 'Series', 'path' => '../etc'])->expectsOutputToContain('not a clean folder path')->assertFailed();
    expect(Grant::query()->count())->toBe(0);
});

it('lists the rules, all or of one account', function () {
    grantOn($this->share, $this->bob, 'Filme');
    grantOn($this->share, null, 'Serien');

    $this->artisan('tesserarr:grant:list')->expectsOutputToContain('everybody')->expectsOutputToContain($this->bob->username)->assertSuccessful();
    $this->artisan('tesserarr:grant:list', ['--user' => $this->bob->username])->doesntExpectOutputToContain('everybody')->assertSuccessful();
    $this->artisan('tesserarr:grant:list', ['--user' => 'carol'])->assertFailed();
});

it('says so when there is no rule', function () {
    $this->artisan('tesserarr:grant:list')->expectsOutputToContain('There is no grant rule')->assertSuccessful();
});
