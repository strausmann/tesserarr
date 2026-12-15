<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Audit\Actor;
use App\MediaShares\MediaShareWriter;
use Illuminate\Validation\ValidationException;

/**
 * Creates a central share by hand as the form does (App\MediaShares\MediaShareWriter): the folder in the first
 * argument, the name in the second. Answers whether it was created or refused for the folder.
 */
final class CreateRoot implements RaceScenario
{
    public function __construct(private readonly MediaShareWriter $writer) {}

    public function run(array $arguments): mixed
    {
        try {
            $this->writer->createCentral(Actor::cli('race'), $arguments[1], $arguments[0], 'other');
        } catch (ValidationException $refused) {
            return ['created' => false, 'refused' => array_keys($refused->errors())];
        }

        return ['created' => true];
    }
}
