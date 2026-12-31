<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| What a level of a share is asked with is checked before the share is looked up (both APIs): an input that is no
| input answers 422, the same for a share that does not exist, a share nothing of which is granted and a granted
| one, so the answer never tells which shares there are. And no value of a cursor or a filter is an error of the
| server.
*/

/** A cursor as LevelBrowser writes them, with values of our choice. */
function cursorOf(string $sort, array $values, string $direction = 'a'): string
{
    return rtrim(strtr(base64_encode(json_encode(['d' => $direction, 's' => $sort, 'k' => $values], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

dataset('bad input', [
    'a path with a parent step' => [['path' => 'a/../b'], 'invalid_path'],
    'a path with a NUL byte' => [['path' => "a\0b"], null],
    'a cursor that is none' => [['cursor' => '!!not a cursor'], 'invalid_cursor'],
    'a cursor of another sort order' => [['cursor' => cursorOf('size', [1, 'a', 'a'])], 'invalid_cursor'],
    'a time in the year 0000' => [['sort' => 'mtime', 'cursor' => cursorOf('mtime', ['0000-01-01 00:00:00+00:00', 'a', 'a'])], 'invalid_cursor'],
    'a day that does not exist' => [['sort' => 'mtime', 'cursor' => cursorOf('mtime', ['2026-02-30 00:00:00+00:00', 'a', 'a'])], 'invalid_cursor'],
    'an hour that does not exist' => [['sort' => 'mtime', 'cursor' => cursorOf('mtime', ['2026-01-01 25:00:00+00:00', 'a', 'a'])], 'invalid_cursor'],
    'a time zone that does not exist' => [['sort' => 'mtime', 'cursor' => cursorOf('mtime', ['2026-01-01 00:00:00+99:00', 'a', 'a'])], 'invalid_cursor'],
    'a name with a NUL byte in the cursor' => [['cursor' => cursorOf('name', ["a\0", 'a'])], 'invalid_cursor'],
    'a number too large for the database' => [['sort' => 'size', 'cursor' => cursorOf('size', [1.0e30, 'a', 'a'])], 'invalid_cursor'],
    'a filter with a NUL byte' => [['filter' => "a\0b"], null],
]);

it('answers bad input the same for a missing, a hidden and a granted share, on both APIs', function (array $query, ?string $error) {
    $share = indexedShare(['Serien/Alpha']);
    $hidden = indexedShare(['Geheim'], 'Films');
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');
    $token = $friend->createToken('test', ['catalog.browse'])->plainTextToken;

    $answers = [];
    foreach ([$share->id, $hidden->id, $hidden->id + 1000] as $id) {
        $this->flushHeaders();
        $session = $this->actingAs($friend, 'web')->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/shares/'.$id.'/level?'.http_build_query($query));
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $api = $this->withToken($token)->getJson('/api/v1/catalog/shares/'.$id.'/level?'.http_build_query($query));
        $this->app['auth']->forgetGuards();
        $answers[] = [$session->status(), $session->json(), $api->status(), $api->json()];
    }

    expect($answers[0][0])->toBe(422)->and($answers[0][2])->toBe(422);
    if ($error !== null) {
        expect($answers[0][1]['error'])->toBe($error);
    }
    expect($answers[1])->toBe($answers[0])->and($answers[2])->toBe($answers[0]);
})->with('bad input');

it('still takes the cursors it hands out, for every sort order', function (string $sort) {
    $share = indexedShare(array_map(fn (int $i) => 'Title '.$i, range(10, 19)));
    $friend = catalogFriend();
    grantOn($share, $friend, '');

    $first = getLevel($friend, $share, ['sort' => $sort, 'per_page' => 4])->assertOk();

    getLevel($friend, $share, ['sort' => $sort, 'per_page' => 4, 'cursor' => $first->json('next_cursor')])->assertOk();
})->with(['name', 'size', 'mtime']);

it('refuses a cursor of the rules of a share that the database cannot hold', function () {
    $share = indexedShare(['Serien/Alpha']);
    $operator = userWithPermissions(['catalog.browse', 'grants.manage']);

    $this->actingAs($operator)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/shares/'.$share->id.'/grants?'.http_build_query(['after_path' => "a\0b", 'after_id' => 1]))
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('after_path');
});
