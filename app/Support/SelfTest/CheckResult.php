<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

/**
 * The answer of one check: its id, a status and a code that names what was
 * found (`stale`, `unreachable`, `mismatch` ...), with the numbers that belong
 * to it. Never a message of the system underneath, an address, a path or a
 * key: the text shown is the translation of "selftest.<id>.<code>".
 */
final readonly class CheckResult
{
    /** @param  array<string, int|string>  $params */
    private function __construct(
        public string $id,
        public CheckStatus $status,
        public string $code,
        public array $params = [],
    ) {}

    /** @param  array<string, int|string>  $params */
    public static function ok(string $id, string $code = 'ok', array $params = []): self
    {
        return new self($id, CheckStatus::Ok, $code, $params);
    }

    /** @param  array<string, int|string>  $params */
    public static function warn(string $id, string $code, array $params = []): self
    {
        return new self($id, CheckStatus::Warn, $code, $params);
    }

    /** @param  array<string, int|string>  $params */
    public static function fail(string $id, string $code, array $params = []): self
    {
        return new self($id, CheckStatus::Fail, $code, $params);
    }

    public function message(): string
    {
        return __("selftest.{$this->id}.{$this->code}", $this->params);
    }

    public function title(): string
    {
        return __("selftest.{$this->id}.title");
    }

    /** @return array{id: string, status: string, code: string, params: array<string, int|string>, title: string, message: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'code' => $this->code,
            'params' => $this->params,
            'title' => $this->title(),
            'message' => $this->message(),
        ];
    }
}
