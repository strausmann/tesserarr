<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Bytes that are no UTF-8 reach a query or a JSON answer and end as a server error. They are refused with 422 for
| every request, wherever the text sits: the query string, the path, or a form field.
*/

it('refuses bytes that are no UTF-8 in a query with 422', function (string $url) {
    $share = indexedShare(['Serien/Lichtblick']);
    $operator = userWithPermissions(['catalog.browse', 'catalog.view_all', 'grants.manage', 'audit.view']);

    test()->actingAs($operator)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson(str_replace('{share}', (string) $share->id, $url))
        ->assertStatus(422)
        ->assertJson(['error' => 'invalid_encoding']);
})->with([
    'catalogue search' => '/api/v1/app/catalog/search?q=%FF%FE%FD',
    'rules search' => '/api/v1/app/shares/{share}/folders/search?q=%FF%FE%FD',
    'level filter' => '/api/v1/app/catalog/shares/{share}/level?filter=%FF%FE%FD',
    'level folder' => '/api/v1/app/catalog/shares/{share}/level?path=%FF%FE%FD',
    'audit search' => '/audit?q=%FF%FE%FD',
    'shares of a friend' => '/shared?q=%FF%FE%FD',
    'a parameter name' => '/api/v1/app/catalog/search?q=abc&%FF=1',
]);

it('refuses bytes that are no UTF-8 in a form field with 422', function () {
    test()->post('/login', ['email' => "\xFF\xFE", 'password' => 'x'])->assertStatus(422);
});

// An open tab learns of a new version from this header, also from an answer refused before the application ran.
it('names the running build on answers refused early', function () {
    test()->post('/login', ['email' => "\xFF\xFE", 'password' => 'x'])
        ->assertStatus(422)
        ->assertHeader('X-Tesserarr-Version');
    test()->postJson('/api/v1/app/catalog/search', ['q' => str_repeat('a', 70_000)])
        ->assertStatus(413)
        ->assertHeader('X-Tesserarr-Version');
    test()->post('/login', [], ['Content-Type' => 'multipart/form-data; boundary=x'])
        ->assertStatus(415)
        ->assertHeader('X-Tesserarr-Version');
});

it('lets text with umlauts, NUL and other valid characters through', function () {
    indexedShare(['Serien/Lichtblick']);
    $friend = catalogFriend();

    test()->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/catalog/search?q=%C3%BCber%00%5C')
        ->assertOk();
});
