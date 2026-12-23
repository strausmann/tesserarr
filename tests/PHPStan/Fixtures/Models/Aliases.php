<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of ModelBootRequestStateRule (#133, L2): global facade aliases and
// container lookups by name. Analysed by PHPStan in the rule tests, never loaded.

namespace App\Fixtures\Models\Aliases;

use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class Aliased extends Model
{
    protected static function booted(): void
    {
        $owner = \Auth::id();
        $ip = \Request::ip();
        $flash = \Session::get('flash');
        $guard = app('auth');
        $request = resolve('request');
        $byClass = app(Guard::class);
        $viaApp = app()->make('session');
        $viaFacade = \App::make('auth.driver');
        $config = app('config');
        $other = app(Plain::class);
        $named = app()->make('events');
    }
}

final class AliasedScope implements Scope
{
    private mixed $owner;

    public function __construct()
    {
        $this->owner = app('auth')->id();
    }

    public function apply(Builder $builder, Model $model): void
    {
        $builder->where('owner_id', $this->owner ?? app('auth')->id());
    }
}

final class Plain {}
