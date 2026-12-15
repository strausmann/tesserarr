<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Spies;

use App\Authorization\Authorizer;
use App\Catalog\GrantDecision;
use App\Catalog\GrantGate;
use App\Catalog\VisibleChildren;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Routing\Route;

/**
 * Counts the entries into the grant gate per route and passes each one on to
 * the real gate unchanged (a decorator, swapped into the container before the
 * request builds its controller).
 *
 *     $spy = GrantGateSpy::install();
 *     ... one request ...
 *     $spy->entriesFor($route);
 */
final class GrantGateSpy extends GrantGate
{
    /** @var list<array{route: string|null, entry: string}> */
    private array $entries = [];

    public function __construct(private readonly GrantGate $inner)
    {
        parent::__construct(app(Authorizer::class));
    }

    public static function install(): self
    {
        $spy = new self(app(GrantGate::class));
        app()->instance(GrantGate::class, $spy);

        return $spy;
    }

    public function check(User $user, MediaShare $share, string $relativePath): GrantDecision
    {
        $this->note('check');

        return $this->inner->check($user, $share, $relativePath);
    }

    public function visibleChildren(User $user, MediaShare $share, string $relativePath, array $childNames): VisibleChildren
    {
        $this->note('visibleChildren');

        return $this->inner->visibleChildren($user, $share, $relativePath, $childNames);
    }

    public function scopeVisible(Builder $query, User $user, MediaShare $share): Builder
    {
        $this->note('scopeVisible');

        return $this->inner->scopeVisible($query, $user, $share);
    }

    public function visibleShares(User $user): array
    {
        $this->note('visibleShares');

        return $this->inner->visibleShares($user);
    }

    public function checkLibraries(User $user): GrantDecision
    {
        $this->note('checkLibraries');

        return $this->inner->checkLibraries($user);
    }

    public function entriesFor(Route $route): int
    {
        $key = self::key($route);

        return count(array_filter($this->entries, fn (array $e) => $e['route'] === $key));
    }

    /** @return int every entry of the request, whichever route handled it */
    public function entries(): int
    {
        return count($this->entries);
    }

    private function note(string $entry): void
    {
        $route = request()->route();
        $this->entries[] = ['route' => $route instanceof Route ? self::key($route) : null, 'entry' => $entry];
    }

    private static function key(Route $route): string
    {
        return implode('|', $route->methods()).' '.$route->uri();
    }
}
