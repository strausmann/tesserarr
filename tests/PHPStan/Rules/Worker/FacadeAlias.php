<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

/**
 * The global aliases Laravel registers for the facades the worker rules look
 * at (`\Auth::id()`, `\Event::listen()`, as in `config/app.php` of a default
 * application). PHPStan's name resolution hands the rules the alias, not the
 * facade class, so a rule that compares class names has to map it first.
 */
final class FacadeAlias
{
    private const ALIASES = [
        'App' => 'Illuminate\Support\Facades\App',
        'Auth' => 'Illuminate\Support\Facades\Auth',
        'Config' => 'Illuminate\Support\Facades\Config',
        'Cookie' => 'Illuminate\Support\Facades\Cookie',
        'Event' => 'Illuminate\Support\Facades\Event',
        'Lang' => 'Illuminate\Support\Facades\Lang',
        'Request' => 'Illuminate\Support\Facades\Request',
        'Session' => 'Illuminate\Support\Facades\Session',
        'View' => 'Illuminate\Support\Facades\View',
    ];

    /**
     * The facade class behind a global alias, or the name unchanged. A name
     * with a namespace is never an alias: `Auth` inside `namespace App\Http`
     * resolves to `App\Http\Auth`, which PHP does not alias either.
     */
    public static function resolve(string $name): string
    {
        return self::ALIASES[$name] ?? $name;
    }
}
