<?php

declare(strict_types=1);

namespace App\Providers;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Throttle\AddressKey;
use App\Identity\AttemptToAuthenticateThroughGate;
use App\Identity\DisabledSignIns;
use App\Identity\HashedLoginRateLimiter;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\LoginResolver;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Identity\PasswordSignIn;
use App\Mfa\ConfirmTwoFactorWithPendingSecret;
use App\Mfa\DisableTwoFactorWithPendingSecret;
use App\Mfa\EnableTwoFactorWithoutFortifyCodes;
use App\Mfa\GenerateRegistrationOptionsWithinLimit;
use App\Mfa\SecondFactorEvents;
use App\Mfa\SingleUseVerifyPasskey;
use App\Mfa\StorePasskeyForLiveSession;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /** The request attribute that keeps the result of the password check. */
    private const SIGN_IN_RESULT = 'tesserarr.sign-in.result';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fortify counts failed attempts under a key of its own; ours names nobody.
        $this->app->bind(LoginRateLimiter::class, HashedLoginRateLimiter::class);

        // Task 12: the routes are ours to list (routes/fortify.php, without
        // Fortify's recovery code routes), and enabling TOTP writes no
        // Fortify recovery codes (App\Mfa\RecoveryCodes replaces them).
        Fortify::ignoreRoutes();
        $this->app->bind(EnableTwoFactorAuthentication::class, EnableTwoFactorWithoutFortifyCodes::class);
        // A new app waits as a pending secret until its first code (review round 1, I1).
        $this->app->bind(ConfirmTwoFactorAuthentication::class, ConfirmTwoFactorWithPendingSecret::class);
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTwoFactorWithPendingSecret::class);
        // A passkey is written under the account row and only for a session no reset has ended (I3).
        $this->app->bind(StorePasskey::class, StorePasskeyForLiveSession::class);
        // A full account is refused before its device makes a passkey.
        $this->app->bind(GenerateRegistrationOptions::class, GenerateRegistrationOptionsWithinLimit::class);
        // One assertion per challenge (ADR-0043).
        $this->app->bind(VerifyPasskey::class, SingleUseVerifyPasskey::class);
        // Every session starts in SignInGate (ADR-0037).
        $this->app->bind(AttemptToAuthenticate::class, AttemptToAuthenticateThroughGate::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();

        // The sign-in context of the session and the own second factors (task
        // 12, App\Mfa\SecondFactorEvents): what a sign-in proved, codes for the
        // first factor, deleting them with the last one, the log.
        Event::listen(PasskeyVerified::class, [SecondFactorEvents::class, 'passkeyVerified']);
        Event::listen(Login::class, [SecondFactorEvents::class, 'signedIn']);
        Event::listen(TwoFactorAuthenticationChallenged::class, [SecondFactorEvents::class, 'challenged']);
        Event::listen(TwoFactorAuthenticationEnabled::class, [SecondFactorEvents::class, 'totpSetupStarted']);
        Event::listen(TwoFactorAuthenticationConfirmed::class, [SecondFactorEvents::class, 'totpConfirmed']);
        Event::listen(TwoFactorAuthenticationDisabled::class, [SecondFactorEvents::class, 'totpRemoved']);
        Event::listen(PasskeyRegistered::class, [SecondFactorEvents::class, 'passkeyRegistered']);
        Event::listen(PasskeyDeleted::class, [SecondFactorEvents::class, 'passkeyDeleted']);
    }

    /**
     * Configure Fortify actions.
     *
     * The login field is called "login" ("Username or email"): a username,
     * or a confirmed account address (LoginResolver, Spec 16.16). Every
     * attempt checks exactly one password hash: the account's, or a
     * placeholder of the current cost when no account matches or it has no
     * password (PlaceholderHash), inside a Timebox of auth.timebox_duration
     * that returns early on success only, so a failure takes the same time
     * whichever way it failed. Fortify 1.43 runs a custom callback without a
     * Timebox of its own (Actions/AttemptToAuthenticate.php), so this one
     * brings it; the duration must stay above the time of one hash
     * (LoginTimingTest, group `timing`). Every failure
     * returns null: one message for an unknown name, an unconfirmed address,
     * a wrong password and a locked account.
     *
     * A passkey signs in a locked account as little as a password.
     */
    private function configureActions(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            // Fortify's pipeline calls this twice when the password is right
            // (RedirectIfTwoFactorAuthenticatable, then AttemptToAuthenticate):
            // the answer of the first call is kept for the second.
            if ($request->attributes->has(self::SIGN_IN_RESULT)) {
                $known = $request->attributes->get(self::SIGN_IN_RESULT);

                return $known instanceof User ? $known : null;
            }

            $user = (new Timebox)->call(function (Timebox $timebox) use ($request): ?User {
                $user = app(PasswordSignIn::class)->attempt(
                    (string) $request->input(Fortify::username()),
                    (string) $request->input('password'),
                    // The address itself: AccountThrottle makes the HMAC, once (ADR-0024, point 4).
                    (string) $request->ip(),
                );
                if ($user !== null) {
                    $timebox->returnEarly();
                }

                return $user;
            }, (int) config('auth.timebox_duration'));
            $request->attributes->set(self::SIGN_IN_RESULT, $user);

            return $user;
        });

        Passkeys::authorizeLoginUsing(
            function (Request $request, PasskeyUser $user, Passkey $passkey): bool {
                if (! $user instanceof User || $user->locked_at !== null) {
                    return false;
                }
                // Switched off as a way to sign in; as a second step it still counts (ADR-0037).
                if (app(DisabledSignIns::class)->passkey($passkey)) {
                    throw ValidationException::withMessages(['credential' => __('auth.way_disabled')]);
                }

                return true;
            },
        );
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'status' => $request->session()->get('status'),
            // Only the methods the operator switched on (Spec 9.2).
            'methods' => [
                'password' => app(LoginMethodSettings::class)->enabled(LoginMethod::Password),
                'passkey' => app(LoginMethodSettings::class)->enabled(LoginMethod::Passkey),
            ],
            // One button per enabled OIDC provider, in the operator's order (task 13).
            'oidc' => app(OidcProviderRegistry::class)->buttons(),
            // The Plex button (task 14), when the operator switched Plex on.
            'plex' => app(LoginMethodSettings::class)->enabled(LoginMethod::Plex),
            // The "continue with your portal" link (task 15), when the operator switched the header sign-in on.
            'header' => app(LoginMethodSettings::class)->enabled(LoginMethod::Header),
        ]));

        // The TOTP challenge of the password sign-in (the account is not signed
        // in yet): the same page as the challenge of a signed-in session, with
        // the code of the app or a recovery code (task 12).
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/MfaChallenge', ['mode' => 'sign_in', 'ways' => ['totp', 'recovery']]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        // The TOTP challenge of the sign-in and the challenge of a signed-in
        // session (task 12): a TOTP code or a recovery code, 5 a minute and 20
        // an hour per account. Six digits are guessed in a million tries; the
        // hourly limit keeps that out of reach.
        RateLimiter::for('two-factor', function (Request $request) {
            $id = 'two-factor:'.(string) $request->session()->get('login.id');

            return [Limit::perMinute(5)->by($id), Limit::perHour(20)->by($id.'|hour')];
        });
        RateLimiter::for('mfa-challenge', function (Request $request) {
            $user = $request->user();
            $id = 'mfa-challenge:'.($user instanceof User ? (string) $user->getKey() : 'guest|'.AddressKey::of((string) $request->ip()));

            return [Limit::perMinute(5)->by($id), Limit::perHour(20)->by($id.'|hour')];
        });

        // Three limits on the password sign-in (Go audit #5.1): 5 a minute for
        // one typed name from one address, 20 an hour for one typed name from
        // any address, 30 a minute from one address for any name. Each key that
        // names the sign-in is an HMAC of what was typed (LoginResolver::
        // throttleKey). The two names of one account share AccountThrottle,
        // which answers like a wrong password instead of 429 (task review I1).
        RateLimiter::for('login', function (Request $request) {
            $name = LoginResolver::throttleKey((string) $request->input(Fortify::username()));

            return [
                Limit::perMinute(5)->by('name-address:'.$name.'|'.AddressKey::of((string) $request->ip())),
                Limit::perHour(20)->by('name:'.$name),
                Limit::perMinute(30)->by('address:'.AddressKey::of((string) $request->ip())),
            ];
        });

        // Guesses at a factor of the own account (task 11): TOTP codes and the
        // password in the confirmation dialog (task review M6, re-review N2)
        // and the current password of the password form (re-review N3: a
        // proof kept over a refused form gives no unlimited password checks).
        // One budget per account for all three: 5 a minute and 20 an hour.
        // Reaching the hour is logged once an hour per account: someone with
        // the session keeps guessing.
        RateLimiter::for('confirmation-guess', function (Request $request) {
            $user = $request->user();
            $id = $user instanceof User ? (string) $user->getKey() : 'guest|'.AddressKey::of((string) $request->ip());

            return [
                Limit::perMinute(5)->by('confirmation-guess:'.$id),
                Limit::perHour(20)->by('confirmation-guess-hour:'.$id)->response(function (Request $request, array $headers) use ($user, $id) {
                    if ($user instanceof User && Cache::add('confirmation-guess-logged:'.$id, true, 3600)) {
                        app(AuditLogger::class)->record(AuditAction::ConfirmationThrottled, Actor::user($user), $user);
                    }

                    return $request->expectsJson() && ! $request->header('X-Inertia')
                        ? response()->json(['message' => __('Too Many Attempts.')], 429, $headers)
                        : back()->withErrors(['current_password' => __('Too Many Attempts.')])->withHeaders($headers);
                }),
            ];
        });

        // Redemption with a password or a passkey (task 11): 5 reservations an
        // hour per address (besides the 5 an invitation allows).
        RateLimiter::for('invite-reserve', fn (Request $request) => Limit::perHour(5)->by('address:'.AddressKey::of((string) $request->ip())));

        // The setup code of the first run: 5 attempts a minute and 20 an hour per address. The limit on refused codes
        // in total is in SetupController: it comes after the code is checked, so strangers cannot use it up for the
        // operator (ADR-0030).
        RateLimiter::for('setup', fn (Request $request) => [
            Limit::perMinute(5)->by('address:'.AddressKey::of((string) $request->ip())),
            Limit::perHour(20)->by('address-hour:'.AddressKey::of((string) $request->ip())),
        ]);

        // OIDC (task 13, Go audit #5.1): starting a sign-in costs a request to
        // the provider, 20 a minute per address; the callback 30 a minute.
        // Keys of the rate limiter name the address only (in memory or cache).
        RateLimiter::for('oidc-start', fn (Request $request) => Limit::perMinute(20)->by('oidc-start:'.AddressKey::of((string) $request->ip())));
        RateLimiter::for('oidc-callback', fn (Request $request) => Limit::perMinute(30)->by('oidc-callback:'.AddressKey::of((string) $request->ip())));
        // Plex (task 14): starting a sign-in costs a request to plex.tv, 10 a
        // minute per address (fewer than OIDC: every start makes a PIN there);
        // the callback asks once more, 30 a minute.
        RateLimiter::for('plex-start', fn (Request $request) => Limit::perMinute(10)->by('plex-start:'.AddressKey::of((string) $request->ip())));
        RateLimiter::for('plex-callback', fn (Request $request) => Limit::perMinute(30)->by('plex-callback:'.AddressKey::of((string) $request->ip())));
        // Header sign-in (task 15): the entry reads the headers of a proxy and
        // looks up an account, 30 a minute per address (the client address
        // when TrustProxies resolves one); handing a token over, 10.
        RateLimiter::for('header-entry', fn (Request $request) => Limit::perMinute(30)->by('header-entry:'.AddressKey::of((string) $request->ip())));
        RateLimiter::for('header-invitation', fn (Request $request) => Limit::perMinute(10)->by('header-invitation:'.AddressKey::of((string) $request->ip())));
        // The passkey sign-in has no name: 10 a minute per credential (or
        // session) and address, 30 a minute per address.
        RateLimiter::for('passkeys', function (Request $request) {
            $credential = $request->input('credential.id');

            return [
                Limit::perMinute(10)->by('credential-address:'.hash('sha256', is_string($credential) && $credential !== '' ? $credential : $request->session()->getId()).'|'.AddressKey::of((string) $request->ip())),
                Limit::perMinute(30)->by('address:'.AddressKey::of((string) $request->ip())),
            ];
        });
    }
}
