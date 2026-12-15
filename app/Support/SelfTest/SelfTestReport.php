<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

/** The results of a run, in the order of the checks. */
final readonly class SelfTestReport
{
    /** @param  list<CheckResult>  $results */
    public function __construct(public array $results) {}

    public function status(): CheckStatus
    {
        return CheckStatus::worst(...array_map(fn (CheckResult $r) => $r->status, $this->results));
    }

    /**
     * Ids of the checks that failed.
     *
     * @return list<string>
     */
    public function failed(): array
    {
        return array_values(array_map(
            fn (CheckResult $r) => $r->id,
            array_filter($this->results, fn (CheckResult $r) => $r->status === CheckStatus::Fail),
        ));
    }

    /** @return array{status: string, checks: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'status' => $this->status()->value,
            'checks' => array_map(fn (CheckResult $r) => $r->toArray(), $this->results),
        ];
    }
}
