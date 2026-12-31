<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireConfirmation;
use App\Http\Ui\Audience;
use App\Invitations\InvalidInvitationRequest;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRevocable;
use App\Invitations\InvitationRequest;
use App\Invitations\InvitationService;
use App\Invitations\InvitationView;
use App\Mail\InvitationMailer;
use App\Mail\MailDelivery;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Invitations from the interface (session path): the dialog on the user list
 * (Users.dc.html) issues access invitations, the user detail a recovery
 * invitation for that account (`user`, which also needs `users.manage`
 * and every permission the account holds). The answer carries the link once,
 * with `Cache-Control: no-store`.
 */
final class InvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitations,
        private readonly InvitationMailer $mailer,
        private readonly ConfirmationProofs $proofs,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, #[CurrentUser] User $actor): \Symfony\Component\HttpFoundation\Response
    {
        $request->validate(['user' => ['nullable', 'integer'], 'send_mail' => ['nullable', 'boolean']]);
        [$ttl, $note] = InvitationRequest::read($request);
        [$email, $key] = InvitationRequest::recipient($request);
        // After every other field: the answer about the account must not depend on what else was wrong.
        $for = $request->filled('user') ? $this->account((int) $request->integer('user'), $actor) : null;
        // A recovery link is a way into another account: it needs a fresh second factor (ADR-0030).
        if ($for !== null && $this->proofs->consume($request->session(), $actor, SecurityAction::RecoveryLink) === null) {
            return RequireConfirmation::refusal($request, SecurityAction::RecoveryLink);
        }

        try {
            $issued = $this->invitations->issue(
                Actor::user($actor),
                $for === null ? InvitationKind::Access : InvitationKind::Recovery,
                $for,
                $ttl,
                $note,
            );
        } catch (InvalidInvitationRequest $invalid) {
            throw ValidationException::withMessages([$invalid->field => __('invitations.invalid.'.$invalid->field)]);
        } catch (PrivilegeEscalation $refused) {
            return response()->json([
                'message' => 'privilege_escalation',
                'refused' => Permission::values($refused->permissions),
            ], 403);
        }

        // A recovery invitation is mailed to the account's own address when asked to.
        $delivery = $for !== null && ! $request->boolean('send_mail')
            ? MailDelivery::None
            : $this->mailer->send($issued, $email, $key, Actor::user($actor));

        return response()->json([
            'invitation' => InvitationView::answer($issued->invitation, Audience::granted($actor)),
            'url' => $issued->url,
            'mail' => $delivery->value,
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function destroy(int $invitation, #[CurrentUser] User $actor): Response|JsonResponse
    {
        try {
            $this->invitations->revoke($invitation, Actor::user($actor));
        } catch (InvitationNotRevocable) {
            abort(404);
        } catch (PrivilegeEscalation) {
            return response()->json(['message' => 'privilege_escalation'], 403);
        }

        return response()->noContent();
    }

    /**
     * The account of a recovery invitation. Ids are sequential: who does not
     * see the accounts gets the answer of an unknown one for every account
     * they may not recover, so no answer says whether an id is taken.
     *
     * @throws ValidationException
     */
    private function account(int $id, User $actor): User
    {
        $account = User::query()->find($id);
        if ($account !== null) {
            if ($actor->can(Permission::UsersView->value)) {
                return $account;
            }
            try {
                $this->invitations->assertMayRecover(Actor::user($actor), $account);

                return $account;
            } catch (PrivilegeEscalation) {
                $this->audit->record(AuditAction::InvitationIssued, Actor::user($actor), $account, ['kind' => InvitationKind::Recovery->value, 'expires_at' => null], AuditOutcome::Denied);
            }
        }

        throw ValidationException::withMessages(['user' => __('validation.exists', ['attribute' => 'user'])]);
    }
}
