<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The OIDC providers that may sign in now (Spec 16.14): the enabled ones, in
 * the operator's order. A disabled provider shows no button and its
 * callbacks are refused; its identities stay (they belong to the accounts).
 * Read from the database on every call: a worker serves many requests.
 */
final class OidcProviderRegistry
{
    public function __construct(private readonly OidcProviderLogos $logos) {}

    /** @return Collection<int, OidcProvider> */
    public function enabled(): Collection
    {
        return self::enabledQuery()->orderBy('sort_order')->orderBy('id')->get();
    }

    /** The enabled provider with $slug, or null. */
    public function enabledBySlug(string $slug): ?OidcProvider
    {
        return self::enabledQuery()->where('slug', $slug)->first();
    }

    /** Is the provider with this id enabled (the one condition of "can sign in" for its identities)? */
    public function isEnabled(int $id): bool
    {
        return self::enabledQuery()->whereKey($id)->exists();
    }

    /** @return list<int> */
    public function enabledIds(): array
    {
        return array_values(self::enabledQuery()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * The one place that says what an enabled provider is.
     *
     * @return Builder<OidcProvider>
     */
    private static function enabledQuery(): Builder
    {
        return OidcProvider::query()->where('enabled', true);
    }

    /**
     * The buttons of the sign-in page: name and optional logo per enabled provider.
     *
     * @return list<array{slug: string, name: string, logo: string|null}>
     */
    public function buttons(): array
    {
        $logos = $this->logos->urls();

        return array_values($this->enabled()->map(fn (OidcProvider $p) => [
            'slug' => $p->slug,
            'name' => $p->display_name,
            'logo' => $logos[(int) $p->getKey()] ?? null,
        ])->all());
    }
}
