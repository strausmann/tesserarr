<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Tests;

use Illuminate\Http\Client\Factory;

/** Helpers of the package tests; no Laravel application is booted. */
final class Support
{
    public static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/jmap/'.$name);
    }

    /** @return array<mixed> */
    public static function json(string $name): array
    {
        return json_decode(self::fixture($name), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $routes */
    public static function http(array $routes): Factory
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake($routes);

        return $http;
    }
}
