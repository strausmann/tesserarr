<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of ModelBootRequestStateRule (#133, review round 1): the reading ways
// of the singleton rules apply to a model's boot method too. Real leaks first,
// harmless reads after. Analysed by PHPStan in the rule tests, never loaded.

namespace App\Fixtures\Models\MoreReads;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Lang;

final class Leaky extends Model
{
    protected static function booted(): void
    {
        $a = Container::getInstance()->make('request');
        $b = app()['request'];
        $c = app(Authenticatable::class);
        $d = App::getLocale();
        $e = Lang::getLocale();
        $f = app()->getLocale();
        $g = Cookie::get('theme');
        $h = trans('shares.title');
    }
}

final class Harmless extends Model
{
    protected static function booted(): void
    {
        $a = config('tesserarr.limit');
        $b = Config::get('app.name');
        $c = app(Repository::class);
        $d = app('config');
        $e = app()['config'];
        $f = app('log');
        self::creating(fn (self $share) => app('request')->ip());
    }
}
