<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Catalog\GrantDecision;
use App\Catalog\GrantGate;
use App\Indexing\FolderIndex;

/*
| The one grant check (task 21): who may see which folder of a share. Every
| test runs as a session of the web group, which is what the Authorizer needs
| to count a request as a credential.
*/

beforeEach(function () {
    $this->gate = app(GrantGate::class);
});

it('allows a path under an individual grant and denies its sibling', function () {
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta', 'Filme']);
    $grant = grantOn($share, $friend, 'Serien/Alpha');

    $inside = $this->gate->check($friend, $share, 'Serien/Alpha/Staffel 1');
    $sibling = $this->gate->check($friend, $share, 'Serien/Beta');

    expect($inside->allowed)->toBeTrue()
        ->and($inside->reason)->toBe(GrantDecision::GRANTED)
        ->and($inside->matchedGrantId)->toBe($grant->id)
        ->and($this->gate->check($friend, $share, 'Serien/Alpha')->allowed)->toBeTrue()
        ->and($sibling->allowed)->toBeFalse()
        ->and($sibling->reason)->toBe(GrantDecision::NOT_GRANTED)
        ->and($sibling->matchedGrantId)->toBeNull();
});

it('does not hand a grant of one friend to another', function () {
    $friend = asSession(catalogFriend());
    $other = catalogFriend();
    $share = indexedShare(['Serien/Alpha']);
    grantOn($share, $other, 'Serien/Alpha');

    expect($this->gate->check($friend, $share, 'Serien/Alpha')->allowed)->toBeFalse();
});

it('applies a default grant to every user', function () {
    $share = indexedShare(['Serien/Alpha', 'Filme']);
    $grant = grantOn($share, null, 'Serien');

    foreach ([catalogFriend(), catalogFriend()] as $friend) {
        asSession($friend);
        $decision = $this->gate->check($friend, $share, 'Serien/Alpha');
        expect($decision->allowed)->toBeTrue()
            ->and($decision->reason)->toBe(GrantDecision::DEFAULT_GRANT)
            ->and($decision->matchedGrantId)->toBe($grant->id)
            ->and($this->gate->check($friend, $share, 'Filme')->allowed)->toBeFalse();
    }
});

it('prefers the grant of the user over the default grant on the same path', function () {
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien']);
    grantOn($share, null, 'Serien');
    $own = grantOn($share, $friend, 'Serien');

    $decision = $this->gate->check($friend, $share, 'Serien');

    expect($decision->reason)->toBe(GrantDecision::GRANTED)->and($decision->matchedGrantId)->toBe($own->id);
});

it('does not treat /Serien2 as inside a grant for /Serien', function () {
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien', 'Serien2', 'Serien-Extra']);
    grantOn($share, $friend, 'Serien');

    expect($this->gate->check($friend, $share, 'Serien2')->allowed)->toBeFalse()
        ->and($this->gate->check($friend, $share, 'Serien2/Alpha')->allowed)->toBeFalse()
        ->and($this->gate->check($friend, $share, 'Serien-Extra')->allowed)->toBeFalse()
        ->and($this->gate->visibleChildren($friend, $share, '', ['Serien', 'Serien2', 'Serien-Extra'])->names())->toBe(['Serien']);
});

it('denies a locked user even with a grant', function () {
    $friend = catalogFriend();
    $share = indexedShare(['Serien']);
    grantOn($share, $friend, 'Serien');
    grantOn($share, null, 'Serien');
    $friend->forceFill(['locked_at' => now()])->save();
    asSession($friend);

    $decision = $this->gate->check($friend, $share, 'Serien');

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe(GrantDecision::LOCKED_USER)
        ->and($this->gate->visibleChildren($friend, $share, '', ['Serien'])->names())->toBe([])
        ->and($this->gate->scopeVisible(FolderIndex::query(), $friend, $share)->count())->toBe(0);
});

it('denies an account without catalog.browse even with a grant', function () {
    $nobody = asSession(userWithPermissions(['tokens.manage_own']));
    $share = indexedShare(['Serien']);
    grantOn($share, $nobody, 'Serien');

    expect($this->gate->check($nobody, $share, 'Serien')->allowed)->toBeFalse();
});

it('shows a parent folder without a grant only as the path towards granted subtrees', function () {
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien/Alpha/Staffel 1', 'Serien/Beta', 'Filme/Kino', 'Musik']);
    grantOn($share, $friend, 'Serien/Alpha/Staffel 1');

    $root = $this->gate->visibleChildren($friend, $share, '', ['Serien', 'Filme', 'Musik']);
    $serien = $this->gate->visibleChildren($friend, $share, 'Serien', ['Alpha', 'Beta']);
    $alpha = $this->gate->visibleChildren($friend, $share, 'Serien/Alpha', ['Staffel 1', 'Staffel 2']);

    expect($root->toArray())->toBe(['Serien' => 'path'])
        ->and($serien->toArray())->toBe(['Alpha' => 'path'])
        ->and($alpha->toArray())->toBe(['Staffel 1' => 'full'])
        // The path to a grant is not a grant: nothing of the folder itself is open.
        ->and($this->gate->check($friend, $share, 'Serien')->allowed)->toBeFalse()
        ->and($this->gate->check($friend, $share, 'Serien/Alpha')->allowed)->toBeFalse();
});

it('lets catalog.view_all see everything through the gate', function () {
    $viewer = asSession(userWithPermissions(['catalog.browse', 'catalog.view_all']));
    $share = indexedShare(['Serien/Alpha', 'Filme']);

    $decision = $this->gate->check($viewer, $share, 'Filme');

    expect($decision->reason)->toBe('view_all')
        ->and($decision->allowed)->toBeTrue()
        ->and($this->gate->visibleChildren($viewer, $share, '', ['Serien', 'Filme'])->toArray())->toBe(['Serien' => 'full', 'Filme' => 'full']);
});

it('lets grants.manage see everything through the gate', function () {
    $manager = asSession(userWithPermissions(['grants.manage']));
    $share = indexedShare(['Serien']);

    $decision = $this->gate->check($manager, $share, 'Serien');

    expect($decision->reason)->toBe('manage')->and($decision->allowed)->toBeTrue();
});

it('does not widen a token that lacks catalog.view_all to everything', function () {
    $owner = userWithPermissions(['catalog.browse', 'catalog.view_all']);
    $share = indexedShare(['Serien', 'Filme']);
    grantOn($share, $owner, 'Serien');
    // Signed in by a token that carries catalog.browse only (token path, no session).
    $token = $owner->createToken('arr', ['catalog.browse'])->accessToken;
    $owner->withAccessToken($token);

    expect($this->gate->check($owner, $share, 'Serien')->reason)->toBe(GrantDecision::GRANTED)
        ->and($this->gate->check($owner, $share, 'Filme')->allowed)->toBeFalse();
});

it('refuses a path that is not clean instead of matching it as text', function (string $path) {
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien', 'Geheim']);
    grantOn($share, $friend, 'Serien');

    $decision = $this->gate->check($friend, $share, $path);

    expect($decision->allowed)->toBeFalse()->and($decision->reason)->toBe(GrantDecision::NOT_GRANTED);
})->with([
    'parent step into a sibling' => 'Serien/../Geheim',
    'parent step at the end' => 'Serien/..',
    'dot' => 'Serien/.',
    'empty segment' => 'Serien//Alpha',
    'leading slash' => '/Serien',
    'trailing slash' => 'Serien/',
]);

it('keeps scopeVisible and visibleChildren consistent on a fixed tree of look-alike names', function () {
    // The random rounds below may or may not draw this case; this one is always there (security review L5).
    $friend = asSession(catalogFriend());
    $share = indexedShare(['Serien/Alpha', 'Serien2/Geheim', 'Serien-X/Geheim', 'Serien/Alpha2'], 'Look-alike');
    grantOn($share, $friend, 'Serien/Alpha');

    $scoped = $this->gate->scopeVisible(FolderIndex::query(), $friend, $share)->get()->pluck('visibility', 'path')->all();
    unset($scoped['']);
    ksort($scoped);

    expect($scoped)->toBe(['Serien' => 'path', 'Serien/Alpha' => 'full']);
    $roots = $this->gate->visibleChildren($friend, $share, '', ['Serien', 'Serien2', 'Serien-X'])->toArray();
    $inside = $this->gate->visibleChildren($friend, $share, 'Serien', ['Alpha', 'Alpha2'])->toArray();
    expect($roots)->toBe(['Serien' => 'path'])->and($inside)->toBe(['Alpha' => 'full']);
});

it('keeps scopeVisible and visibleChildren consistent on random trees', function () {
    mt_srand(2112);
    foreach (range(1, 6) as $round) {
        $friend = asSession(catalogFriend());
        $folders = [];
        foreach (range(1, 25) as $i) {
            $depth = mt_rand(1, 4);
            $segments = [];
            foreach (range(1, $depth) as $level) {
                // Few names, so that trees share branches and siblings differ by a prefix (Serien, Serien2).
                $segments[] = ['Serien', 'Serien2', 'Filme', 'A', 'B', 'Ba'][mt_rand(0, 5)];
            }
            $folders[] = implode('/', $segments);
        }
        $folders = array_values(array_unique($folders));
        $share = indexedShare($folders, 'Random '.$round);

        foreach (range(1, mt_rand(1, 4)) as $i) {
            $path = $folders[mt_rand(0, count($folders) - 1)];
            grantOn($share, mt_rand(0, 3) === 0 ? null : $friend, $path);
        }

        $scoped = $this->gate->scopeVisible(FolderIndex::query(), $friend, $share)->get()->pluck('visibility', 'path')->all();

        $byParent = FolderIndex::query()->where('media_share_id', $share->id)->whereNotNull('parent_path')->get()->groupBy('parent_path');
        $viaChildren = [];
        foreach ($byParent as $parent => $rows) {
            $names = $rows->pluck('name')->all();
            foreach ($this->gate->visibleChildren($friend, $share, (string) $parent, $names)->toArray() as $name => $visibility) {
                $viaChildren[$parent === '' ? $name : $parent.'/'.$name] = $visibility;
            }
        }

        // The root is no child of anything: it is visible when anything below it is.
        unset($scoped['']);
        ksort($scoped);
        ksort($viaChildren);
        expect($scoped)->toBe($viaChildren, 'round '.$round);

        // check() agrees with the label "full" and with nothing else.
        foreach ($folders as $path) {
            expect($this->gate->check($friend, $share, $path)->allowed)->toBe(($viaChildren[$path] ?? null) === 'full', $path);
        }
    }
});

it('does not read the grants of another share', function () {
    $friend = asSession(catalogFriend());
    $one = indexedShare(['Serien'], 'One');
    $two = indexedShare(['Serien'], 'Two');
    grantOn($one, $friend, 'Serien');

    expect($this->gate->check($friend, $one, 'Serien')->allowed)->toBeTrue()
        ->and($this->gate->check($friend, $two, 'Serien')->allowed)->toBeFalse()
        ->and($this->gate->scopeVisible(FolderIndex::query(), $friend, $two)->count())->toBe(0);
});
