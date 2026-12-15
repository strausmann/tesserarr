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

it('gives and takes away a grant by share name or id and username, and audits it as the console', function () {
    $this->artisan('tesserarr:grant:set', ['path' => 'Serien/Alpha', '--share' => 'series', '--user' => $this->bob->username])
        ->expectsOutputToContain('Rule written on "Series" (id '.$this->share->id.')')->assertSuccessful();
    expect(Grant::query()->where('user_id', $this->bob->id)->pluck('relative_path')->all())->toBe(['Serien/Alpha']);

    $this->artisan('tesserarr:grant:set', ['path' => 'Serien/Alpha', '--share-id' => (string) $this->share->id, '--user' => $this->bob->username, '--remove' => true])
        ->expectsOutputToContain('Rule removed')->assertSuccessful();
    expect(Grant::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'grant.create')->sole()->actor_type)->toBe('cli');
});

it('gives the default grant without --user and says when nothing changed', function () {
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Series'])->assertSuccessful();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Series'])->expectsOutputToContain('Nothing to change')->assertSuccessful();
    expect(Grant::query()->whereNull('user_id')->count())->toBe(1);
});

it('refuses an unknown share, account, folder and an unclean path', function () {
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Nope'])->expectsOutputToContain('No media share "Nope"')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share-id' => '999999'])->expectsOutputToContain('No media share with the id 999999')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Series', '--user' => 'carol'])->expectsOutputToContain('No account with the username "carol"')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Gibtsnicht', '--share' => 'Series'])->expectsOutputToContain('does not know that folder')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => '../etc', '--share' => 'Series'])->expectsOutputToContain('not a clean folder path')->assertFailed();
    expect(Grant::query()->count())->toBe(0);
});

it('never reads a share name made of digits as an id', function () {
    // A share whose NAME is the id of another share: the old command opened the other one.
    $digits = indexedShare(['Filme'], (string) $this->share->id);

    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => (string) $this->share->id])->expectsOutputToContain('(id '.$digits->id.')')->assertSuccessful();
    expect(Grant::query()->sole()->media_share_id)->toBe($digits->id);

    $this->artisan('tesserarr:grant:set', ['path' => 'Serien', '--share-id' => (string) $this->share->id])->expectsOutputToContain('(id '.$this->share->id.')')->assertSuccessful();
    expect(Grant::query()->where('media_share_id', $this->share->id)->count())->toBe(1);
});

it('wants exactly one of --share and --share-id', function () {
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme'])->expectsOutputToContain('Name the share with --share or --share-id')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Series', '--share-id' => (string) $this->share->id])->expectsOutputToContain('not both')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share-id' => 'abc'])->expectsOutputToContain('--share-id wants the number')->assertFailed();
    expect(Grant::query()->count())->toBe(0);
});

it('opens a whole share only with --whole-share, never through an empty path', function () {
    $this->artisan('tesserarr:grant:set', ['path' => '', '--share' => 'Series', '--user' => $this->bob->username])->expectsOutputToContain('--whole-share')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['--share' => 'Series', '--user' => $this->bob->username])->expectsOutputToContain('Name a folder')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--whole-share' => true, '--share' => 'Series', '--user' => $this->bob->username])->expectsOutputToContain('not both')->assertFailed();
    expect(Grant::query()->count())->toBe(0);

    $this->artisan('tesserarr:grant:set', ['--whole-share' => true, '--share' => 'Series', '--user' => $this->bob->username])->expectsOutputToContain('Rule written')->assertSuccessful();
    expect(Grant::query()->sole()->relative_path)->toBe('');
});

it('fails when a rule to remove does not exist, and says so instead of "already so"', function () {
    grantOn($this->share, $this->bob, 'Serien/Alpha');

    // Wrong spelling, wrong account, a folder without a rule, a folder the index does not know.
    $this->artisan('tesserarr:grant:set', ['path' => 'serien/alpha', '--share' => 'Series', '--user' => $this->bob->username, '--remove' => true])
        ->expectsOutputToContain('There is no such rule')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Serien/Alpha', '--share' => 'Series', '--remove' => true])
        ->expectsOutputToContain('There is no such rule')->assertFailed();
    $this->artisan('tesserarr:grant:set', ['path' => 'Filme', '--share' => 'Series', '--user' => $this->bob->username, '--remove' => true])
        ->expectsOutputToContain('There is no such rule')->assertFailed();
    expect(Grant::query()->count())->toBe(1);
});

it('warns when the folder stays visible after a removal, and names the rule', function () {
    grantOn($this->share, null, 'Serien');
    grantOn($this->share, $this->bob, 'Serien/Alpha');

    $this->artisan('tesserarr:grant:set', ['path' => 'Serien/Alpha', '--share' => 'Series', '--user' => $this->bob->username, '--remove' => true])
        ->expectsOutputToContain('Rule removed')
        ->expectsOutputToContain('still sees "Serien/Alpha" through the rule on "Serien" (for everybody)')
        ->assertSuccessful();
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
