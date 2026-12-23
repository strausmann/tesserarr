<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Runs before Larastan boots the application (phpstan.neon lists it first). The
// session is encrypted by default, so without an APP_KEY Larastan cannot build
// the session store and types `$request->session()` as the contract, which has
// no `passwordConfirmed()`. CI has the key from `.env`; a clone without one gets
// a throwaway key here, only for the analysis. A key that is set stays.
if (($_SERVER['APP_KEY'] ?? $_ENV['APP_KEY'] ?? getenv('APP_KEY') ?: '') === '') {
    $key = 'base64:'.base64_encode(str_repeat('a', 32));
    putenv('APP_KEY='.$key);
    $_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $key;
}
