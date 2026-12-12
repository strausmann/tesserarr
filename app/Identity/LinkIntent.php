<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The one-time mark to bind one more sign-in method to an account (task 16).
 * Only the SHA-256 of the mark is stored; LinkIntentService makes and uses it.
 *
 * @property int $id
 * @property int $user_id
 * @property string $session_id_hash
 * @property string $target_method
 * @property int|null $target_provider_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property-read User $user
 */
final class LinkIntent extends Model
{
    protected $table = 'link_intents';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['token_hash', 'session_id_hash'];

    /** The mark itself, set only on the object begin() returns; never stored. */
    public ?string $plainToken = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime', 'target_provider_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function method(): LoginMethod
    {
        return LoginMethod::from($this->target_method);
    }
}
