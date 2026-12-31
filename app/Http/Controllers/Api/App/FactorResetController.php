<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Http\Controllers\Controller;
use App\Http\Ui\Audience;
use App\Invitations\InvitationView;
use App\Mail\InvitationMailer;
use App\Mail\MailDelivery;
use App\Mfa\FactorReset;
use App\Mfa\FactorResetRefused;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Remove a factor and issue a recovery invitation" on the user detail
 * (task 12, User-Detail.dc.html "Zweiter Faktor (MFA)"; Spec 9.3). The link
 * of the invitation is in the answer once; on request it is also mailed to
 * the account's confirmed address, like a recovery invitation of its own.
 */
final class FactorResetController extends Controller
{
    public function __construct(
        private readonly FactorReset $reset,
        private readonly InvitationMailer $mailer,
    ) {}

    public function store(Request $request, int $user, #[CurrentUser] User $actor): JsonResponse
    {
        // Looked up here, after `can:`: a missing row answers like an existing one to who may not (RouteModelAnswersTest).
        $user = User::query()->findOrFail($user);

        $valid = $request->validate([
            'factor' => ['required', 'string', Rule::in(FactorReset::FACTORS)],
            'passkey' => ['nullable', 'integer', 'required_if:factor,passkey', 'prohibited_unless:factor,passkey'],
            'send_mail' => ['nullable', 'boolean'],
        ]);

        try {
            $issued = $this->reset->reset($actor, $user, (string) $valid['factor'], isset($valid['passkey']) ? (int) $valid['passkey'] : null);
        } catch (FactorResetRefused $refused) {
            return response()->json(['message' => $refused->reason], $refused->reason === FactorResetRefused::NOT_THERE ? 404 : 422);
        } catch (PrivilegeEscalation $refused) {
            return response()->json(['message' => 'privilege_escalation', 'refused' => Permission::values($refused->permissions)], 403);
        }

        $delivery = $request->boolean('send_mail')
            ? $this->mailer->send($issued, null, null, Actor::user($actor))
            : MailDelivery::None;

        return response()->json([
            'invitation' => InvitationView::answer($issued->invitation, Audience::granted($actor)),
            'url' => $issued->url,
            'mail' => $delivery->value,
        ], 201)->header('Cache-Control', 'no-store, private');
    }
}
