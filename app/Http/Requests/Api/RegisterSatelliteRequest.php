<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Satellites\SatelliteRegistrar;
use Illuminate\Foundation\Http\FormRequest;

/** A FormRequest, so that a refused form keeps the fresh confirmation (RequireConfirmation). */
final class RegisterSatelliteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:'.SatelliteRegistrar::NAME_MAX]];
    }
}
