<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * What a bulk action changed: `changed` rules written or removed, `unchanged`
 * already as asked. For a revoke two more things the operator must not miss:
 * `noRule`, the paths that had no rule of that audience to take away (a typo
 * looks exactly like "already so"), and `stillVisible`, the paths the audience
 * still sees through another rule (a rule on a parent folder, the default
 * grant), each with the rule that says so.
 */
final readonly class BulkResult
{
    /**
     * @param  list<string>  $noRule
     * @param  list<array{path: string, via_path: string, via_audience: 'all'|'user'}>  $stillVisible
     */
    public function __construct(public int $changed, public int $unchanged, public array $noRule = [], public array $stillVisible = []) {}

    /** @return array{changed: int, unchanged: int, no_rule: list<string>, still_visible: list<array{path: string, via_path: string, via_audience: 'all'|'user'}>} */
    public function toArray(): array
    {
        return ['changed' => $this->changed, 'unchanged' => $this->unchanged, 'no_rule' => $this->noRule, 'still_visible' => $this->stillVisible];
    }
}
