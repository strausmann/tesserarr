<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Reads an armored public key from standard input and writes what the OpenPGP
| library says about it (App\Mail\KeyFacts) as JSON. Started by
| App\Mail\KeyCheck, which limits its time and memory. No application is
| booted: the process needs no configuration and no secret.
*/

use App\Mail\KeyFacts;

require dirname(__DIR__).'/vendor/autoload.php';

echo json_encode(KeyFacts::judge((string) stream_get_contents(STDIN))->toArray());
