<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Accounts\AccountContainment;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\SelfService;
use App\Identity\DisabledSignIns;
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
            'hasPassword' => $user->hasPassword(),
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
            $user->forceFill(['password' => $request->password, 'password_disabled_at' => null])->save();
            // A password a recovery noted is replaced: nothing waits for it any more (ADR-0037).
            if (($user->recovery_pending['way'] ?? null) === DisabledSignIns::PASSWORD) {
                app(DisabledSignIns::class)->forgetPending($user);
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
}
