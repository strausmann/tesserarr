<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Two requests of one session, each with a store of its own (SessionSaveTest, SessionSaveRulesTest).
*/

use Illuminate\Session\Store;

function useSessionStorage(string $storage, bool $encrypt = true): void
{
    config([
        'session.driver' => $storage === 'database' ? 'database' : 'apc',
        'session.store' => $storage === 'database' ? null : 'database',
        'session.encrypt' => $encrypt,
        'cache.default' => 'database',
    ]);
    app('session')->forgetDrivers();
}

/** A store of its own, with a handler of its own: what another process has. */
function otherProcessStore(): Store
{
    $manager = app('session');
    $class = $manager::class;

    return (new $class(app()))->driver();
}

function loadedSession(string $id): Store
{
    $store = otherProcessStore();
    $store->setId($id);
    $store->start();

    return $store;
}

/** @param  array<string, mixed>  $data */
function savedSession(array $data = []): string
{
    $store = otherProcessStore();
    $store->start();
    $store->put($data);
    $store->save();

    return $store->getId();
}
