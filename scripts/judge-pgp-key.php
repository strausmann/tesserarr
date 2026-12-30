<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Reads a public key and a message (JSON, the message in base64) from standard
| input, lets the OpenPGP library judge the key and encrypt the message to it
| (App\Mail\KeyWork), and writes the answer as JSON. Started by
| App\Mail\KeyCheck, which limits its time and memory. No application is
| booted: the process needs no configuration and no secret. Key and message
| travel through the pipes only.
*/

use App\Mail\KeyWork;

require dirname(__DIR__).'/vendor/autoload.php';

$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

echo json_encode(KeyWork::run((string) $input['key'], (string) base64_decode((string) $input['message'], true)), JSON_THROW_ON_ERROR);
