<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Accounts\AccountContainment;
use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\SelfService;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LoginMethodGuard;
use App\Mfa\LiveSession;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

#[SelfService]
class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(Request $request, #[CurrentUser] User $user): Response
    {
        $props = [
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $user
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at?->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            // Without one, the form sets a first password and asks for no current one.
            'hasPassword' => $user->password !== null,
        ];

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        DB::transaction(function () use ($request, $user): void {
            LiveSession::lockAccount($user);
            // Asked before the change: a session signed in with the old password no longer matches after it.
            $review = app(SignInReview::class);
            $entitled = $review->mayAnswer($user, $request->session());
            $user->forceFill(['password' => $request->password, 'password_changed_at' => now()])->save();
            // Changed by the session that may answer a review after a recovery: its own (ADR-0037).
            if ($entitled) {
                $review->claim($user, 'password');
            }
            // Every other session and "remember me" ends (ADR-0030); API accesses stay.
            app(AccountContainment::class)->endSessions($user, Actor::user($user));
            // Every change of an account is logged (Spec 12.10); the entry
            // says that the password changed, nothing about it.
            app(AuditLogger::class)->record(AuditAction::PasswordChanged, Actor::user($user), $user);
        });
        // This session stays, under a new id: a copy of its cookie ends like every other session.
        $request->session()->migrate(true);
        SignInEpoch::remember($request->session(), $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('account.password_changed')]);

        return back();
    }

    /** Removes the password, when the account keeps another way to sign in. */
    public function destroy(Request $request, #[CurrentUser] User $user, LoginMethodGuard $guard): RedirectResponse
    {
        try {
            $guard->assertKeepsOne($user, function () use ($user): void {
                LiveSession::lockAccount($user);
                $user->forceFill(['password' => null, 'password_changed_at' => null])->save();
                // As for a change of the password (ADR-0030).
                app(AccountContainment::class)->endSessions($user, Actor::user($user));
                app(AuditLogger::class)->record(AuditAction::PasswordRemoved, Actor::user($user), $user);
            });
        } catch (LastLoginMethodProtected) {
            return back()->withErrors(['password' => __('account.password_last_way')]);
        }
        $request->session()->migrate(true);
        SignInEpoch::remember($request->session(), $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('account.password_removed')]);

        return back();
    }
}
