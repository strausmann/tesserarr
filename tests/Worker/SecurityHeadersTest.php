<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Http\Request;
use Tests\Support\Worker\OneWorker;
use Tests\Support\Worker\UserRequest;

// The nonce of the Content Security Policy (ADR-0023) is made per request. Vite keeps
// the one it prints into the tags in a property of an object that lives as long as
// the worker; the middleware writes it again on every request. Three pages through
// ONE worker: each names its own nonce, in its header and in its tags.

it('never hands the nonce of one request to the next one in a worker', function () {
    $guest = fn () => UserRequest::as(workerUser('Alice'), Request::create('/login'))->anonymous();

    $responses = OneWorker::run([$guest(), $guest(), $guest()]);

    $seen = [];
    foreach ($responses as $response) {
        $policy = (string) $response->headers->get('Content-Security-Policy');
        expect(preg_match("/'nonce-([A-Za-z0-9+\\/]+)'/", $policy, $match))->toBe(1);
        $nonce = $match[1];

        expect((string) $response->getContent())->toContain('<style nonce="'.$nonce.'">');
        $seen[] = $nonce;
    }

    expect(array_unique($seen))->toHaveCount(3);
});
