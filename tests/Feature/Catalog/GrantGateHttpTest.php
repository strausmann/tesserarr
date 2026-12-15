<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;

/*
| The cases of the grant gate through the real routes (task 21, security review
| L5). The unit test of GrantGate checks check() and visibleChildren(), which no
| request calls; what a request decides is the SQL of scopeVisible(). These
| tests ask the routes, as a signed-in friend (session) and with a token.
*/

beforeEach(function () {
    $this->share = indexedShare(['Serien/Alpha', 'Serien2/Geheim', 'Serien-X/Geheim', 'Filme']);
    $this->friend = catalogFriend();
});

/** Asks the level as the friend with a session ('session') or an API token ('token'). */
function levelVia(string $how, User $user, $share, string $path = '')
{
    auth()->forgetGuards();
    if ($how === 'session') {
        return getLevel($user, $share, ['path' => $path]);
    }

    return test()->withToken($user->createToken('t-'.bin2hex(random_bytes(3)), ['catalog.browse'])->plainTextToken)
        ->getJson('/api/v1/catalog/shares/'.$share->id.'/level?'.http_build_query(['path' => $path]));
}

it('does not read a rule for /Serien as a rule for /Serien2 or /Serien-X', function (string $how) {
    grantOn($this->share, $this->friend, 'Serien');

    $root = levelVia($how, $this->friend, $this->share)->assertOk();
    expect(collect($root->json('entries'))->pluck('name')->all())->toBe(['Serien']);

    foreach (['Serien2', 'Serien2/Geheim', 'Serien-X', 'Serien-X/Geheim', 'serien', 'Filme'] as $path) {
        levelVia($how, $this->friend, $this->share, $path)->assertForbidden();
    }
    expect(collect(levelVia($how, $this->friend, $this->share, 'Serien')->assertOk()->json('entries'))->pluck('name')->all())->toBe(['Alpha']);
})->with(['session', 'token']);

it('does not read a rule for /Serien/Alpha as one for /Serien/Alpha2 either', function (string $how) {
    indexFolders($this->share, ['Serien/Alpha2']);
    grantOn($this->share, $this->friend, 'Serien/Alpha');

    expect(collect(levelVia($how, $this->friend, $this->share, 'Serien')->assertOk()->json('entries'))->pluck('name')->all())->toBe(['Alpha']);
    levelVia($how, $this->friend, $this->share, 'Serien/Alpha2')->assertForbidden();
})->with(['session', 'token']);

it('shows a folder on the way to a rule by name only, with nothing about what is not granted', function (string $how) {
    $share = indexedShare(['A/In', 'A/Other', 'B/In'], 'Ways');
    setFolderValues($share, ['A' => [9_000_000, 1_700_000_100], 'A/Other' => [123, 1_700_000_200]]);
    grantOn($share, $this->friend, 'A/In');

    $root = levelVia($how, $this->friend, $share)->assertOk();
    $a = collect($root->json('entries'))->firstWhere('name', 'A');
    expect(collect($root->json('entries'))->pluck('name')->all())->toBe(['A'])
        ->and($a['visibility'])->toBe('path')
        // The size of A says something about A/Other, which he may not see.
        ->and($a['size_bytes'])->toBeNull()->and($a['entry_count'])->toBeNull()->and($a['child_folder_count'])->toBeNull();

    expect(collect(levelVia($how, $this->friend, $share, 'A')->assertOk()->json('entries'))->pluck('name')->all())->toBe(['In']);
    levelVia($how, $this->friend, $share, 'A/Other')->assertForbidden();
    levelVia($how, $this->friend, $share, 'B')->assertForbidden();
    // A rule on a folder is a rule on what is inside it.
    expect(levelVia($how, $this->friend, $share, 'A/In')->assertOk()->json('entries'))->toBe([]);
})->with(['session', 'token']);

it('does not take /Serien for a folder on the way to a rule on /Serien2/Geheim', function (string $how) {
    grantOn($this->share, $this->friend, 'Serien2/Geheim');

    // "Serien" is only the start of the name "Serien2": it is not above the rule, so it is not shown, not even by name.
    expect(collect(levelVia($how, $this->friend, $this->share)->assertOk()->json('entries'))->pluck('name')->all())->toBe(['Serien2']);
    levelVia($how, $this->friend, $this->share, 'Serien')->assertForbidden();
})->with(['session', 'token']);

it('shows nothing to a locked account, with a rule and with the default grant', function (string $how) {
    grantOn($this->share, $this->friend, 'Serien');
    grantOn($this->share, null, 'Filme');
    $this->friend->forceFill(['locked_at' => now()])->save();

    foreach (['', 'Serien', 'Filme'] as $path) {
        $response = levelVia($how, $this->friend, $this->share, $path);
        // The gate answers 403; a token or session of a locked account may be refused before it, which is no wider.
        expect($response->status())->toBeIn([401, 403])->and($response->getContent())->not->toContain('Alpha')->not->toContain('Filme"');
    }
})->with(['session', 'token']);

it('answers a path without the rule and an unknown folder alike', function (string $how) {
    grantOn($this->share, $this->friend, 'Serien');

    $hidden = levelVia($how, $this->friend, $this->share, 'Serien2');
    $unknown = levelVia($how, $this->friend, $this->share, 'Gibtsnicht');

    expect($hidden->status())->toBe($unknown->status())->and($hidden->getContent())->toBe($unknown->getContent());
})->with(['session', 'token']);

it('takes the jump letter as exactly one letter, with no line break after it', function () {
    grantOn($this->share, $this->friend, 'Serien');

    getLevel($this->friend, $this->share, ['starts_with' => 's'])->assertOk();
    getLevel($this->friend, $this->share, ['starts_with' => "s\n"])->assertStatus(422);
    getLevel($this->friend, $this->share, ['starts_with' => 'ss'])->assertStatus(422);
});
