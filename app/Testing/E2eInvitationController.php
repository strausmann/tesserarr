<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Http\Controllers\Controller;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues an invitation for a browser test, as the console command does
 * (`tesserarr:invite`, `tesserarr:invite:recovery`), and answers with its
 * link. The browser tests run in another container than the application and
 * cannot call Artisan; an expired invitation cannot be made through the
 * interface at all (one day is the least it lasts).
 *
 * Part of the e2e image only (see App\Runtime\E2eImage). The marker is checked
 * again here, so the route does nothing even if it were registered by mistake.
 * The link is the only copy of the token, handed to the test that asked.
 */
final class E2eInvitationController extends Controller
{
    /** access: an open access invitation; expired: one that ran out a day ago; recovery: one for the fixture account of the role `user`. */
    public const KINDS = ['access', 'expired', 'recovery'];

    public function __invoke(InvitationService $invitations, string $kind): JsonResponse
    {
        abort_unless(E2eImage::enabled() && in_array($kind, self::KINDS, true), 404);

        if ($kind === 'recovery') {
            $account = User::query()->firstOrCreate(
                ['username' => 'e2e-friend'],
                ['display_name' => 'E2E Friend', 'password' => Str::password(32)],
            );
            $account->syncRoles([Roles::USER]);
            $issued = $invitations->issue(Actor::console(), InvitationKind::Recovery, $account);
        } else {
            $issued = $invitations->issue(Actor::console());
        }

        if ($kind === 'expired') {
            DB::table('invitations')->where('id', $issued->invitation->getKey())->update(['expires_at' => now()->subDay()]);
        }

        $link = parse_url($issued->url);

        return response()->json(
            ['path' => ($link['path'] ?? '/invite').'#'.($link['fragment'] ?? '')],
            201,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
