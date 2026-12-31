<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Invite;

use App\Http\Controllers\Controller;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\Rules\UnlikeOtherUsernames;
use App\Identity\Rules\Username;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Invitations\FirstFactor;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\RedeemedInvitation;
use App\Invitations\Reservation;
use App\Invitations\UsernameTaken;
use App\Mfa\RecoveryCodes;
use App\Mfa\RecoveryCodeView;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The first factor of a redemption (task 11, Spec 9.2; Invite-Phone.dc.html
 * step "Wie willst du dich anmelden?"): a password, or a passkey for an
 * account without a password. Public: the reservation of this session is
 * the proof (ReservationGate). It never confirms a password for the session
 * (no passwordConfirmed(), N3): after it, the account is signed in like any
 * other, and every security change still needs a fresh second factor.
 *
 * The passkey is registered through these routes, not Fortify's: the
 * account does not exist yet. Its options are made for an unsaved account
 * with the key reserved for it (S2), so the user handle the authenticator
 * keeps is the account's; complete() then makes the account with that key
 * and stores the passkey in the same transaction (FirstFactor).
 */
final class FirstFactorController extends Controller
{
    private const OPTIONS = 'invitation.passkey_options.';

    public function __construct(
        private readonly InvitationService $invitations,
        private readonly ReservationGate $gate,
        private readonly LoginMethodSettings $methods,
        private readonly RecoveryCodes $codes,
        private readonly SignInGate $signInGate,
    ) {}

    public function password(Request $request, int $invitation): RedirectResponse
    {
        $reservation = $this->gate->current($request, $invitation);
        $this->assertOn($request, $reservation, LoginMethod::Password);
        $valid = $request->validate([
            ...$this->usernameRules($reservation),
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);
        $username = $reservation->kind === InvitationKind::Recovery ? null : (string) $valid['username'];

        $redeemed = $this->complete($request, $reservation, LoginMethod::Password, $username, FirstFactor::password((string) $valid['password']), $request->boolean('second_factor_acknowledged'));

        return redirect()->to($redeemed === null ? route('login') : $this->home($redeemed));
    }

    public function passkeyOptions(Request $request, int $invitation, GenerateRegistrationOptions $generate): JsonResponse
    {
        $reservation = $this->gate->current($request, $invitation);
        $this->assertOn($request, $reservation, LoginMethod::Passkey);
        $valid = $request->validate($this->usernameRules($reservation));
        if ($reservation->kind !== InvitationKind::Recovery) {
            $reservation = $reservation->withUsername((string) $valid['username']);
            $reservation->store($request->session());
        }

        $options = $generate($this->accountFor($reservation));
        $request->session()->put(self::OPTIONS.$invitation, WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function passkey(Request $request, int $invitation): JsonResponse
    {
        $reservation = $this->gate->current($request, $invitation);
        $this->assertOn($request, $reservation, LoginMethod::Passkey);
        $valid = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'array'],
            'credential.type' => ['required', 'string', 'in:public-key'],
        ]);
        $serialized = $request->session()->pull(self::OPTIONS.$invitation);
        if (! is_string($serialized) || ($reservation->kind !== InvitationKind::Recovery && $reservation->username === null)) {
            throw ValidationException::withMessages(['credential' => __('passkeys.invalid')]);
        }
        try {
            $credential = WebAuthn::fromJson((string) json_encode($request->input('credential')), PublicKeyCredential::class);
            $options = WebAuthn::fromJson($serialized, PublicKeyCredentialCreationOptions::class);
        } catch (Throwable) {
            throw ValidationException::withMessages(['credential' => __('passkeys.invalid')]);
        }

        $redeemed = $this->complete($request, $reservation, LoginMethod::Passkey, $reservation->username, FirstFactor::passkey($credential, $options, (string) $valid['name']));

        if ($redeemed === null) {
            return response()->json(['redirect' => route('login')]);
        }

        // The passkey is the account's first second factor: it comes with a set of
        // recovery codes, shown once, now that the account is signed in (review round 1, M8).
        if (! $this->codes->exists($redeemed->user)) {
            $passkey = (string) $redeemed->user->passkeys()->orderByDesc('id')->value('id');
            RecoveryCodeView::offer($request->session(), $this->codes->regenerate($redeemed->user, 'passkey', $passkey));

            return response()->json(['redirect' => route('account.recovery-codes')]);
        }

        return response()->json(['redirect' => $this->home($redeemed)]);
    }

    /** Redeems and signs in; null where the redemption stands but the account may not be signed in any more. */
    private function complete(Request $request, Reservation $reservation, LoginMethod $method, ?string $username, FirstFactor $factor, bool $factorAcknowledged = false): ?RedeemedInvitation
    {
        // Password and passkey belong to the account: the identity names it by its key.
        $claim = new IdentityClaim($method, 'local', (string) $reservation->accountId, username: $username, displayName: $username, usernameChosen: $username !== null);

        try {
            $redeemed = $this->invitations->complete($reservation, $claim, $factor, (string) $request->ip(), $factorAcknowledged);
        } catch (UsernameTaken) {
            // Taken between the check and the account (#208): the person's to fix. The reservation is kept (nothing
            // was used up), the passkey options are gone with this request, so the page asks for new ones.
            throw ValidationException::withMessages(['username' => __('invitations.redeem.username_taken')]);
        } catch (InvitationNotRedeemable $refused) {
            if ($refused->reason === InvitationNotRedeemable::FACTOR_UNACKNOWLEDGED) {
                // Nothing was used up and the reservation stays: tick the box and send it again.
                throw ValidationException::withMessages(['second_factor_acknowledged' => __('invitations.redeem.second_factor_required')]);
            }
            if ($refused->reason === InvitationNotRedeemable::METHOD_OFF) {
                $this->giveBack($request, $reservation);
            }
            Reservation::forget($request->session(), $reservation->invitationId);
            abort(403, __('invitations.redeem.reservation_gone'));
        }

        Reservation::forget($request->session(), $reservation->invitationId);
        $user = $redeemed->user;
        try {
            $this->signInGate->enter($user, $method === LoginMethod::Passkey
                ? SignInWay::passkey($user, (int) $user->passkeys()->orderByDesc('id')->value('id'))
                : SignInWay::password($user));
        } catch (SignInRefused) {
            // The redemption stands, the account was changed right after it (a lock, another recovery).
            return null;
        }
        $request->session()->regenerate();
        // A passkey just made with user verification is a second factor of this sign-in (task 12).
        if ($method === LoginMethod::Passkey) {
            SessionAuthContext::passkey($redeemed->user)->store($request->session());
        }

        return $redeemed;
    }

    /** A way switched off since the link was reserved: the reservation is given back. */
    private function assertOn(Request $request, Reservation $reservation, LoginMethod $method): void
    {
        if (! $this->methods->enabled($method)) {
            $this->giveBack($request, $reservation);
        }
    }

    /**
     * Nothing was used up: the reservation ends, so that the link can be opened again at once and another way
     * chosen, a provider's among them.
     *
     * @throws ValidationException
     */
    private function giveBack(Request $request, Reservation $reservation): never
    {
        $this->invitations->release($reservation);
        Reservation::forget($request->session(), $reservation->invitationId);

        throw ValidationException::withMessages(['token' => __('invitations.redeem.method_off')])
            ->redirectTo(route($reservation->kind === InvitationKind::Setup ? 'setup.show' : 'invite.show'));
    }

    /** @return array<string, list<mixed>> */
    private function usernameRules(Reservation $reservation): array
    {
        if ($reservation->kind === InvitationKind::Recovery) {
            return [];
        }
        // Stored in one form (lower case, NFC): "Sam" is taken when "sam" is.
        $request = request();
        if (is_string($request->input('username'))) {
            $request->merge(['username' => Username::normalise($request->input('username'))]);
        }

        return ['username' => ['bail', 'required', 'string', new Username, Rule::unique('users', 'username'), new UnlikeOtherUsernames]];
    }

    /**
     * The account the passkey is made for: the recovery invitation's, or an
     * unsaved one with the reserved key (its excludeCredentials stay empty).
     */
    private function accountFor(Reservation $reservation): User
    {
        if ($reservation->kind === InvitationKind::Recovery) {
            return User::query()->findOrFail($reservation->accountId);
        }

        $user = new User;
        $user->forceFill(['id' => $reservation->accountId, 'username' => (string) $reservation->username, 'display_name' => (string) $reservation->username]);

        return $user;
    }

    private function home(RedeemedInvitation $redeemed): string
    {
        return $redeemed->kind === InvitationKind::Setup ? route('dashboard') : route('home');
    }
}
