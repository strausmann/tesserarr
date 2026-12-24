<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Authorization\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * One answer for a change the guard rules refused: JSON with an `error` code
 * (and the refused permissions) for API-style requests, otherwise back to the
 * page with the message on the field, as Inertia forms expect.
 */
trait RefusesGuardedChanges
{
    /**
     * @param  list<Permission>  $permissions
     * @param  array<string, int|string>  $extra  more fields of the JSON answer, such as how many accounts a refusal concerns
     */
    private function refuse(Request $request, string $error, int $status, string $field, string $message, array $permissions = [], array $extra = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            $body = ['error' => $error, 'message' => $message, ...$extra];
            if ($permissions !== []) {
                $body['permissions'] = Permission::values($permissions);
            }

            return response()->json($body, $status);
        }

        return back()->withErrors([$field => $this->shown($error, $message, $permissions)]);
    }

    /**
     * What the page says: the refusals of the guard rules carry an English text for logs and API clients; a person
     * reads them in the language of the interface (`guard.<error>` in lang/*.json). Any other refusal already comes
     * with a translated text and is shown as it is.
     *
     * @param  list<Permission>  $permissions
     */
    private function shown(string $error, string $message, array $permissions): string
    {
        $key = 'guard.'.$error;
        $text = __($key, ['permissions' => implode(', ', Permission::values($permissions))]);

        return $text === $key ? $message : $text;
    }
}
