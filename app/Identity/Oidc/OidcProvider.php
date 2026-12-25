<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Mfa\UpstreamMfaTrust;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An OIDC provider the operator configured (task 13, Spec 16.14). Any number
 * of them sign in in parallel, each with its own button (display name, sort
 * order), client, trust in its own second factor and auto-link option.
 *
 * Identities name a provider by key() (`oidc:<id>`), never by the slug: an
 * operator may rename the slug, and the identities stay with the provider.
 * The client secret is encrypted at rest (application key) and never leaves
 * the model in an array or JSON form ($hidden).
 *
 * @property int $id
 * @property string $slug
 * @property string $display_name
 * @property string $issuer
 * @property string $client_id
 * @property string|null $client_secret (decrypted)
 * @property string $scopes
 * @property bool $enabled
 * @property UpstreamMfaTrust $mfa_trust
 * @property int $max_age
 * @property int $sort_order
 * @property bool $auto_link_by_verified_email
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['slug', 'display_name', 'issuer', 'client_id', 'client_secret', 'scopes', 'enabled', 'mfa_trust', 'max_age', 'sort_order', 'auto_link_by_verified_email'])]
#[Hidden(['client_secret'])]
final class OidcProvider extends Model
{
    /** The prefix of identities.provider_key for an OIDC provider. */
    public const KEY_PREFIX = 'oidc:';

    protected $table = 'oidc_providers';

    /** What identities.provider_key holds for this provider: its id, never its slug. */
    public function key(): string
    {
        return self::KEY_PREFIX.$this->getKey();
    }

    /** The id a provider key names, or null when it names no OIDC provider. */
    public static function idOf(string $providerKey): ?int
    {
        if (! str_starts_with($providerKey, self::KEY_PREFIX)) {
            return null;
        }
        $id = substr($providerKey, strlen(self::KEY_PREFIX));

        return preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 ? (int) $id : null;
    }

    /**
     * The names of the providers behind identities.provider_key values, by key;
     * a key of another kind, or of a provider that is gone, has none.
     *
     * @param  iterable<int, mixed>  $providerKeys
     * @return array<string, string>
     */
    public static function namesByKey(iterable $providerKeys): array
    {
        $ids = [];
        foreach ($providerKeys as $key) {
            $id = self::idOf((string) $key);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach (self::query()->whereIn('id', array_values($ids))->get() as $provider) {
            $names[$provider->key()] = (string) $provider->display_name;
        }

        return $names;
    }

    /** The scopes to ask for: always with `openid`, without duplicates. */
    public function scopeList(): string
    {
        $scopes = preg_split('/\s+/', trim($this->scopes)) ?: [];

        return implode(' ', array_values(array_unique(['openid', ...array_filter($scopes, fn (string $s) => $s !== '')])));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'enabled' => 'boolean',
            'auto_link_by_verified_email' => 'boolean',
            'mfa_trust' => UpstreamMfaTrust::class,
            'max_age' => 'integer',
            'sort_order' => 'integer',
        ];
    }
}
