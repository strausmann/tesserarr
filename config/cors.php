<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| No path allows cross-origin reading: the web interface runs on the same origin, and the token API serves programs,
| which no browser rule binds. The framework's default would answer `api/*` with `Access-Control-Allow-Origin: *`.
| A page of another origin that needs the API is not a supported setup.
*/

return [
    'paths' => [],
];
