<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * The answer of GrantGate::check(): may the account open the folder, why, and
 * which rule said so (null when no rule did, as with `view_all`).
 */
final readonly class GrantDecision
{
    public const GRANTED = 'granted';

    public const DEFAULT_GRANT = 'default_grant';

    public const VIEW_ALL = 'view_all';

    public const MANAGE = 'manage';

    public const NOT_GRANTED = 'not_granted';

    public const LOCKED_USER = 'locked_user';

    /**
     * @param  self::GRANTED|self::DEFAULT_GRANT|self::VIEW_ALL|self::MANAGE|self::NOT_GRANTED|self::LOCKED_USER  $reason
     */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public ?int $matchedGrantId = null,
    ) {}
}
