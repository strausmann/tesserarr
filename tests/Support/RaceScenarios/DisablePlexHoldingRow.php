<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use App\Http\Controllers\Admin\PlexSettingsController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * An operator (the first argument) switches Plex off, as in DisablePlex, and keeps the key-share lock that the write
 * of the setting takes on his own row (the foreign key updated_by) for a while before the guard is asked for its
 * exclusive lock. Both sides first meet at the barrier point `operators.check`, so the other one starts while the
 * row is held. Reports whether the switch was applied.
 */
final class DisablePlexHoldingRow implements RaceScenario
{
    public function __construct(private readonly PlexSettingsController $controller, private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $operator = User::query()->where('username', $arguments[0])->firstOrFail();
        $this->barrier->reached('operators.check');

        $held = false;
        DB::listen(function ($query) use (&$held): void {
            if (! $held && str_contains($query->sql, '"app_settings"') && preg_match('/^(insert|update)/i', $query->sql) === 1) {
                $held = true;
                usleep(1_500_000);
            }
        });

        $request = Request::create('/settings/sign-in/plex', 'PUT', ['enabled' => false, 'mfa_trust' => 'require_own'], server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $this->controller->update($request, $operator);

        return ['applied' => $response->getStatusCode() !== 422];
    }
}
