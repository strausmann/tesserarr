<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Mail\HeaderBootstrapMail;
use App\Mail\OutgoingMail;
use App\Mail\PlexBootstrapMail;
use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Issues a ConfirmationProof for one security change (the "Confirm" dialog,
 * Account.dc.html): with a passkey of the signed-in account (user
 * verification required, the assertion must belong to this account), a TOTP
 * code of its authenticator app (a code is used once per time window), or,
 * for an account without either and only to set up the first second
 * factor, its password. Self-service: it proves who one is and changes
 * nothing; the change itself is checked by RequireConfirmation.
 */
#[SelfService]
final class ConfirmationController extends Controller
{
    private const PASSKEY_OPTIONS = 'confirmation.passkey_options.';

    public function __construct(
        private readonly ConfirmationProofs $proofs,
        private readonly SignInReview $review,
    ) {}

    /** Which ways the account has to confirm $action, and whether a fresh proof for it is there already. */
    public function show(Request $request, string $action, #[CurrentUser] User $user): JsonResponse
    {
        $action = self::action($action);

        return response()->json([
            'action' => $action->value,
            'confirmed' => $this->proofs->has($request->session(), $user, $action),
            'kinds' => array_map(fn (ProofKind $kind) => $kind->value, $this->proofs->kindsFor($user, $action, $request->session())),
        ]);
    }

    public function passkeyOptions(Request $request, string $action, #[CurrentUser] User $user, GenerateVerificationOptions $generate): JsonResponse
    {
        $action = $this->allowed($request, $user, self::action($action), ProofKind::Passkey);
        $options = $generate($user);
        $request->session()->put(self::PASSKEY_OPTIONS.$action->value, WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function passkey(Request $request, string $action, #[CurrentUser] User $user, VerifyPasskey $verify): JsonResponse
    {
        $action = $this->allowed($request, $user, self::action($action), ProofKind::Passkey);
        $request->validate(['credential' => ['required', 'array'], 'credential.type' => ['required', 'string', 'in:public-key']]);
        $serialized = $request->session()->pull(self::PASSKEY_OPTIONS.$action->value);
        if (! is_string($serialized)) {
            throw ValidationException::withMessages(['credential' => __('confirmation.expired')]);
        }

        try {
            $credential = WebAuthn::fromJson((string) json_encode($request->input('credential')), PublicKeyCredential::class);
            $options = WebAuthn::fromJson($serialized, PublicKeyCredentialRequestOptions::class);
            // The account as third argument: a passkey of another account is refused.
            $passkey = $verify($credential, $options, $user);
        } catch (InvalidPasskeyException) {
            throw ValidationException::withMessages(['credential' => __('confirmation.passkey_failed')]);
        } catch (Throwable) {
            throw ValidationException::withMessages(['credential' => __('confirmation.passkey_failed')]);
        }

        if ($this->review->guards($user, $action) && ! $this->review->owns($user, (int) $passkey->getKey())) {
            throw ValidationException::withMessages(['credential' => __('confirmation.passkey_not_new')]);
        }

        return $this->confirmed($request, $user, $action, ProofKind::Passkey);
    }

    public function totp(Request $request, string $action, #[CurrentUser] User $user, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $action = $this->allowed($request, $user, self::action($action), ProofKind::Totp);
        $code = (string) $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']])['code'];

        // Fortify's provider remembers a used code for its time window, so
        // the same code does not confirm twice.
        if (! $provider->verify((string) decrypt((string) $user->two_factor_secret), $code)) {
            throw ValidationException::withMessages(['code' => __('confirmation.code_failed')]);
        }

        return $this->confirmed($request, $user, $action, ProofKind::Totp);
    }

    public function password(Request $request, string $action, #[CurrentUser] User $user): JsonResponse
    {
        $action = $this->allowed($request, $user, self::action($action), ProofKind::PasswordBootstrap);
        $password = (string) $request->validate(['password' => ['required', 'string']])['password'];

        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages(['password' => __('confirmation.password_failed')]);
        }

        return $this->confirmed($request, $user, $action, ProofKind::PasswordBootstrap);
    }

    /**
     * An account without a password and without a second factor confirms the
     * set-up of its first one with the fresh upstream sign-in of this session
     * (operator ruling 02.12.2026). Uses the sign-in up: once.
     */
    public function upstream(Request $request, string $action, #[CurrentUser] User $user, UpstreamBootstrap $upstream, AuditLogger $audit): JsonResponse
    {
        $action = $this->allowed($request, $user, self::action($action), ProofKind::UpstreamBootstrap);
        $kind = $upstream->consumeKind($request->session(), $user);
        abort_unless($kind !== null, 403, __('confirmation.kind_not_available'));
        if ($kind === UpstreamBootstrap::KIND_HEADER) {
            // A header entry needs no approval at all: any open portal session mints it. The
            // holder hears of every use, and the log records it (operator ruling 09.12.2026).
            $audit->record(AuditAction::MfaBootstrapHeader, Actor::user($user), $user, ['action' => $action->value]);
            $address = $user->confirmedEmail();
            if ($address !== null) {
                app(OutgoingMail::class)->queue($address, $user->locale, (new HeaderBootstrapMail($user->username, $user->pgp_public_key))->forAccount($user->id));
            }
        }
        if ($kind === UpstreamBootstrap::KIND_PLEX) {
            // A Plex approval can be talked out of somebody (a PIN someone else
            // started): the holder hears of it, and the log records it.
            $audit->record(AuditAction::MfaBootstrapPlex, Actor::user($user), $user, ['action' => $action->value]);
            $address = $user->confirmedEmail();
            if ($address !== null) {
                app(OutgoingMail::class)->queue($address, $user->locale, (new PlexBootstrapMail($user->username, $user->pgp_public_key))->forAccount($user->id));
            }
        }

        return $this->confirmed($request, $user, $action, ProofKind::UpstreamBootstrap);
    }

    private function confirmed(Request $request, User $user, SecurityAction $action, ProofKind $kind): JsonResponse
    {
        $proof = $this->proofs->issue($request->session(), $user, $action, $kind);
        // A new id: a copy of the cookie from before does not get the proof with it.
        $request->session()->migrate(true);

        return response()->json([
            'confirmed' => true,
            'action' => $action->value,
            'kind' => $kind->value,
            'expires_at' => $proof->expiresAt()->toIso8601String(),
        ]);
    }

    /** $action, when $user may confirm it with $kind; 403 otherwise. */
    private function allowed(Request $request, User $user, SecurityAction $action, ProofKind $kind): SecurityAction
    {
        abort_unless(in_array($kind, $this->proofs->kindsFor($user, $action, $request->session()), true), 403, __('confirmation.kind_not_available'));

        return $action;
    }

    private static function action(string $value): SecurityAction
    {
        return SecurityAction::tryFrom($value) ?? abort(404);
    }
}
