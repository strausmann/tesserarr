<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Accounts\AccountActions;
use App\Accounts\AccountContainment;
use App\Accounts\AccountRemoval;
use App\Accounts\CannotRemoveSelf;
use App\Accounts\VisibleGrants;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Audit\AuditPresenter;
use App\Authorization\Authorizer;
use App\Authorization\LastOperatorProtected;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Authorization\Roles;
use App\Broadcasting\LiveConnections;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAccountEmailRequest;
use App\Http\Requests\Admin\UpdateUserRoleRequest;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Identity\Oidc\OidcProvider;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Invitations\InvitationView;
use App\Invitations\OpenLinks;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\AccountEmailState;
use App\Privacy\EmailAlreadyClaimed;
use App\Privacy\EmailClaimThrottled;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailEntryDisabled;
use App\Privacy\EmailKeyRequired;
use App\Privacy\EmailKeyUnusable;
use App\Privacy\EmailReservationBlocked;
use App\Settings\SettingKey;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
use App\Support\PageParameter;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

/**
 * The account list of the operator (Users.dc.html): who has which role, how
 * they sign in, the actions on an account (role, lock) and the open
 * invitations (task 10), the second factors of each account (task 12).
 *
 * Every change goes through RoleGuard: the actor needs every permission of
 * the role they give and of the account they change, and at least one active
 * operator remains.
 */
final class UserController extends Controller
{
    use RefusesGuardedChanges;

    public const RECENT_ENTRIES = 10;

    public function __construct(
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
        private readonly EmailConfirmation $confirmation,
        private readonly AccountEmailPolicy $policy,
        private readonly AuditPresenter $presenter,
        private readonly Authorizer $authorizer,
        private readonly SettingsRegistry $settings,
        private readonly MfaPolicy $mfa,
        private readonly RecoveryCodes $codes,
        private readonly AccountRemoval $removal,
        private readonly VisibleGrants $visibleGrants,
        private readonly LiveConnections $live,
        private readonly LoginMethodGuard $loginMethods,
        private readonly LoginMethodSettings $methodSettings,
        private readonly AccountActions $actions,
        private readonly OpenLinks $links,
        private readonly InvitationService $invitations,
        private readonly AccountContainment $containment,
    ) {}

    /** Accounts on one page of the list: a list of hundreds is a page nobody scrolls (issue #282). */
    public const PER_PAGE = 25;

    public function index(Request $request, #[CurrentUser] User $actor): Response
    {
        // A page number nobody can have is the first page, one behind the end the last (App\Support\PageParameter).
        $page = PageParameter::page($request->query('page'), User::query()->count(), self::PER_PAGE);
        $users = User::query()
            ->with(['roles:id,name', 'identities', 'passkeys:id,user_id,disabled_at'])
            ->orderBy('username')
            ->paginate(self::PER_PAGE, page: $page)
            ->withQueryString();
        $providerNames = OidcProvider::namesByKey($users->getCollection()->flatMap(fn (User $user) => $user->identities->pluck('provider_key')));

        $props = [
            'users' => $users->getCollection()->map(fn (User $user) => [
                'id' => $user->id,
                'username' => $user->username,
                'display_name' => $user->display_name,
                'locked_at' => $user->locked_at?->toIso8601String(),
                'role' => $user->roles->first()?->getAttribute('name'),
                'identities' => $this->waysOf($user, $providerNames),
                'self' => $user->id === $actor->id,
            ])->values()->all(),
            // The pager of the list: the page links as the audit log has them (newer, older) and the count.
            'pager' => [
                'page' => $users->currentPage(),
                'newer' => $users->previousPageUrl(),
                'older' => $users->nextPageUrl(),
                'shown' => $users->count(),
                'total' => $users->total(),
            ],
            // The validity the invitation dialog preselects (general settings, #173).
            'invitation_days' => (int) $this->settings->value(SettingKey::InvitationDays),
        ];
        // The open invitations (task 10): the prop is not there for an account that may not see them.
        if ($this->seesInvitations($actor)) {
            $props['invitations'] = InvitationView::open();
        }

        return Inertia::render('admin/Users', $props);
    }

    /**
     * The ways an account signs in, as its own page has them: the password and the passkeys from where they are
     * kept (never from the identity row that only records how the account began, so a removed password is gone),
     * the linked sign-ins from their identities, each saying whether a recovery switched it off (ADR-0037).
     * The relations are loaded with the list: no query per row.
     *
     * @param  array<int|string, string>  $providerNames
     * @return list<array{method: string, provider_key: string, name: string|null, off: bool}>
     */
    private function waysOf(User $user, array $providerNames): array
    {
        $way = fn (string $method, string $key, ?string $name, bool $off): array => ['method' => $method, 'provider_key' => $key, 'name' => $name, 'off' => $off];
        $ways = [];
        foreach ($user->identities as $identity) {
            if (! in_array($identity->method, [LoginMethod::Password->value, LoginMethod::Passkey->value], true)) {
                $ways[] = $way($identity->method, $identity->provider_key, $providerNames[$identity->provider_key] ?? null, $identity->disabled_at !== null);
            }
        }

        if ($user->password !== null) {
            $ways[] = $way(LoginMethod::Password->value, 'local', null, $user->password_disabled_at !== null);
        }
        [$off, $on] = $user->getRelation('passkeys')->partition(fn ($passkey) => $passkey->getAttribute('disabled_at') !== null);
        if ($on->isNotEmpty()) {
            $ways[] = $way(LoginMethod::Passkey->value, 'local', null, false);
        }
        if ($off->isNotEmpty()) {
            $ways[] = $way(LoginMethod::Passkey->value, 'local-off', null, true);
        }

        return $ways;
    }

    private function seesInvitations(User $actor): bool
    {
        // The same rule as the start page: InvitationView::listVisibleTo (users.view AND create or revoke).
        $granted = array_values(array_filter(
            [Permission::UsersView, Permission::InvitationsCreate, Permission::InvitationsRevoke],
            fn (Permission $permission): bool => $this->authorizer->allows($actor, null, $permission)->allowed,
        ));

        return InvitationView::listVisibleTo($granted);
    }

    /**
     * One account (User-Detail.dc.html): role, sign-in methods with the
     * provider addresses, the account address with its confirmation state,
     * the latest log entries about it. Task 8a builds the contact section and
     * the entries; invitations (10), second factors (12) and grants (21a)
     * join with their tasks.
     */
    public function show(int $user, #[CurrentUser] User $actor): Response
    {
        // Looked up here, after `can:`: a missing row answers like an existing one to who may not (RouteModelAnswersTest).
        $user = User::query()->findOrFail($user);

        $user->load(['roles:id,name', 'identities']);
        $providerNames = OidcProvider::namesByKey($user->identities->pluck('provider_key'));
        // What this person may do with this account, by the checks the actions run; null without `users.manage`.
        $actions = $this->may($actor, Permission::UsersManage) ? $this->actions->of($actor, $user) : null;

        return Inertia::render('admin/UserDetail', [
            'account' => [
                'id' => $user->id,
                'username' => $user->username,
                'display_name' => $user->display_name,
                'role' => $user->roles->first()?->getAttribute('name'),
                'locked_at' => $user->locked_at?->toIso8601String(),
                'self' => $user->id === $actor->id,
                'password' => $user->hasPassword(),
                'password_off' => $user->password !== null && $user->password_disabled_at !== null,
                'invited_at' => $this->invitedAt($user),
                // Also after the holder has closed its own notice: whoever issued the link sees that it was used.
                'recovered_at' => $this->recoveredAt($user),
                ...$this->rejectedRecovery($user),
            ],
            'actions' => $actions,
            // What the removal takes with it; nothing where the account may not be removed.
            'removal' => $actions !== null && $actions['remove'] === null ? $this->removal->preview($user) : null,
            // How many open invitation links a lock, a recovery or another role would end (ADR-0030).
            'links' => $actions !== null ? $this->linksAtStake($user, $actions['roles']) : null,
            // The ways to sign in a recovery link switches off (ADR-0037).
            'switchedOff' => $actions !== null ? app(DisabledSignIns::class)->count($user) : 0,
            // The roles the account can be given (role and lock are on this page, not on the list; issue #282).
            'roles' => $actions['roles'] ?? [],
            // Why a link did not go out only for who may act on the account's address.
            'email' => AccountEmailState::of($user, $this->policy, $user->id === $actor->id || ($actions !== null && $actions['email'] === null)),
            // As the account sees it on its own page (ADR-0034).
            'mailHold' => WithoutKeyPolicy::holdOn(app(Settings::class), $user->id),
            // Whether the account's own ways work now; an identity carries its own answer.
            'usable' => [
                'password' => $this->methodSettings->enabled(LoginMethod::Password),
                'passkey' => $this->methodSettings->enabled(LoginMethod::Passkey),
            ],
            'identities' => $user->identities->map(fn (Identity $identity) => [
                'id' => $identity->id,
                'method' => $identity->method,
                'provider_key' => $identity->provider_key,
                'name' => $providerNames[$identity->provider_key] ?? null,
                'provider_email' => $identity->email,
                // Switched off by a recovery it signs nobody in (ADR-0037).
                'usable' => $identity->disabled_at === null && $this->loginMethods->identityUsable($identity->method, $identity->provider_key),
                'off' => $identity->disabled_at !== null,
            ])->values()->all(),
            // The log only for who may read it (issue #284), the folders only for who keeps the rules.
            'entries' => $this->may($actor, Permission::AuditView) ? $this->presenter->present(
                AuditPresenter::involving($user)->orderByDesc('id')->limit(self::RECENT_ENTRIES)->get(),
                $actor,
            ) : null,
            'shares' => $this->may($actor, Permission::GrantsManage) ? $this->visibleGrants->of($user) : null,
            // Second factors (task 12, User-Detail.dc.html "Zweiter Faktor (MFA)"):
            // never a secret or a code, the passkeys by name.
            'mfa' => [
                'required' => $this->mfa->requiredFor($user),
                'everybody' => $this->mfa->requiredForEverybody(),
                'totp_at' => $user->two_factor_secret !== null ? $user->two_factor_confirmed_at?->toIso8601String() : null,
                'passkeys' => $user->passkeys()->orderBy('id')->get(['id', 'name', 'created_at', 'disabled_at'])->map(fn ($passkey) => [
                    'id' => (int) $passkey->id,
                    'name' => (string) $passkey->name,
                    'off' => $passkey->getAttribute('disabled_at') !== null,
                    'created_at' => $passkey->created_at?->toIso8601String(),
                ])->values()->all(),
                'recovery' => ['remaining' => $this->codes->remaining($user), 'exists' => $this->codes->exists($user), 'total' => RecoveryCodes::COUNT],
                // Resetting the factor now lets the next sign-in with the new way switch the others off (ADR-0037).
                'waiting' => app(DisabledSignIns::class)->pending($user) !== null,
            ],
        ]);
    }

    /**
     * @param  list<string>  $roles  the roles the account can be given
     * @return array{lock: int, recovery: int, issued: int, roles: array<string, int>}
     */
    private function linksAtStake(User $user, array $roles): array
    {
        $byRole = [];
        foreach (Role::query()->where('guard_name', Roles::GUARD)->whereIn('name', $roles)->get() as $role) {
            $byRole[(string) $role->getAttribute('name')] = $this->invitations->countNoLongerAllowed($user, RoleGuard::permissionsOfRole($role));
        }

        return [
            'lock' => $this->links->endedByLock($user->id)->count(),
            'recovery' => $this->links->recoveryFor($user->id)->count(),
            // Links the account made itself: they end when a recovery link is used.
            'issued' => $this->links->issuedBy($user->id)->count(),
            'roles' => $byRole,
        ];
    }

    private function may(User $actor, Permission $permission): bool
    {
        return $this->authorizer->allows($actor, null, $permission)->allowed;
    }

    private function invitedAt(User $user): ?string
    {
        return Invitation::query()->where('redeemed_by_user_id', $user->id)->whereNotNull('redeemed_at')
            ->where('kind', '!=', InvitationKind::Recovery->value)->orderBy('id')->first()
            ?->redeemed_at?->toIso8601String();
    }

    private function recoveredAt(User $user): ?string
    {
        // From the log, not from the invitation: a link used with a way the account already had is not marked as
        // redeemed, it is revoked (InvitationService::adopt).
        return AuditEntry::query()->where('subject_type', 'user')->where('subject_id', $user->id)
            ->where('action', AuditAction::InvitationRedeemed->value)->where('context->kind', InvitationKind::Recovery->value)
            ->orderByDesc('id')->first()?->occurred_at->toIso8601String();
    }

    /**
     * When "that was not me" last threw a recovery of the account away (ADR-0037), from the log, and whether the
     * advice to reset the factors first still holds: not once the operator has reset what was there then, and not
     * once a later recovery was taken.
     *
     * @return array{recovery_rejected_at: string|null, recovery_reset_advised: bool}
     */
    private function rejectedRecovery(User $user): array
    {
        $rejected = $this->entries($user)->where('action', AuditAction::RecoveryRejected->value)->orderByDesc('id')->first();
        if ($rejected === null) {
            return ['recovery_rejected_at' => null, 'recovery_reset_advised' => false];
        }
        $later = fn (AuditAction $action) => $this->entries($user)->where('action', $action->value)->where('id', '>', $rejected->id);

        // Accepted by its new way, or a later link whose use switched the other ways off at once.
        $taken = $later(AuditAction::RecoveryAccepted)->exists()
            || ($user->recovery_pending === null && $later(AuditAction::InvitationRedeemed)->where('context->kind', InvitationKind::Recovery->value)->exists());
        $reset = $later(AuditAction::FactorReset)->where('outcome', AuditOutcome::Done->value)->exists()
            && ! ($user->two_factor_confirmed_at !== null && $user->two_factor_confirmed_at <= $rejected->occurred_at)
            && ! $user->passkeys()->where('created_at', '<=', $rejected->occurred_at)->exists();

        return ['recovery_rejected_at' => $rejected->occurred_at->toIso8601String(), 'recovery_reset_advised' => ! $taken && ! $reset];
    }

    /** @return Builder<AuditEntry> */
    private function entries(User $user): Builder
    {
        return AuditEntry::query()->where('subject_type', 'user')->where('subject_id', $user->id);
    }

    /**
     * Removes the account for good (issue #284, ADR-0025). The route asks for
     * `users.manage` and a fresh confirmation; AccountRemoval decides the rest.
     */
    public function destroy(Request $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        $username = $user->username;

        try {
            $this->removal->remove($user, $actor);
        } catch (CannotRemoveSelf) {
            return $this->refuse($request, 'cannot_remove_self', 422, 'remove', __('users.cannot_remove_self'));
        } catch (PrivilegeEscalation $e) {
            return $this->refuse($request, 'privilege_escalation', 403, 'remove', $e->getMessage(), $e->permissions);
        } catch (LastOperatorProtected $e) {
            return $this->refuse($request, 'last_operator', 409, 'remove', $e->getMessage());
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['removed' => true]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('users.removed', ['name' => $username])]);

        return to_route('users.index', status: 303);
    }

    /**
     * The operator enters an account address for somebody (task 8a), with a fresh confirmation (route). It
     * counts once its owner opened the link; a confirmed old address stays
     * valid until then and is told about the change. Like every change of an
     * account, it needs the permissions the account holds.
     */
    public function updateEmail(UpdateAccountEmailRequest $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        $valid = $request->validated();
        $by = Actor::user($actor);

        try {
            // The check runs under its locks in the transaction of the change.
            $this->confirmation->request($user, (string) $valid['email'], $by, function () use ($by, $actor, $user): void {
                // The actor's row for update at once: the request locks it that way next (LiveSession), and a share
                // lock raised later lets two requests of one account wait for each other.
                $this->guard->lockAccounts([$user, $actor]);
                $this->guard->lockPermissionsOf($user);
                $this->guard->assertReaches($by, $user);
            });
        } catch (PrivilegeEscalation $e) {
            return $this->refuse($request, 'privilege_escalation', 403, 'email', $e->getMessage(), $e->permissions);
        } catch (EmailEntryDisabled $e) {
            // Also an operator changing their own confirmed address here: that
            // needs the fresh second factor of the own page (task 11).
            $error = $e->reason === 'confirmed_exists' ? 'own_address_needs_confirmation' : 'email_entry_disabled';

            return $this->refuse($request, $error, 409, 'email', $e->getMessage());
        } catch (EmailAlreadyClaimed $e) {
            return $this->refuse($request, 'email_taken', 409, 'email', $e->getMessage());
        } catch (EmailClaimThrottled $e) {
            return $this->refuse($request, 'email_throttled', 429, 'email', $e->getMessage());
        } catch (EmailKeyRequired $e) {
            return $this->refuse($request, 'account_key_required', 409, 'email', $e->getMessage());
        } catch (EmailReservationBlocked $e) {
            return $this->refuse($request, 'email_blocked', 429, 'email', $e->getMessage());
        } catch (EmailKeyUnusable $e) {
            return $this->refuse($request, 'account_key_unusable', 409, 'email', $e->getMessage());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('account.email.link_sent')]);

        return back();
    }

    /** Frees the reserved, unconfirmed address of an account at once (logged). */
    public function releaseEmail(Request $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        $by = Actor::user($actor);

        try {
            $this->confirmation->release($user, $by, function () use ($by, $actor, $user): void {
                $this->guard->lockAccounts([$user], [$actor]);
                $this->guard->lockPermissionsOf($user);
                $this->guard->assertReaches($by, $user);
            });
        } catch (PrivilegeEscalation $e) {
            return $this->refuse($request, 'privilege_escalation', 403, 'email', $e->getMessage(), $e->permissions);
        }

        return back();
    }

    public function updateRole(UpdateUserRoleRequest $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        $validated = $request->validated();
        /** @var Role $role */
        $role = Role::findByName((string) $validated['role'], Roles::GUARD);
        $by = Actor::user($actor);

        try {
            $ended = DB::transaction(function () use ($by, $actor, $user, $role): int {
                // Locks first (the links, the accounts, then the role and the account's
                // permissions), then every check on what is locked, then the change.
                $this->links->hold($this->links->issuedBy($user->id));
                $this->guard->lockAccounts([$user], [$actor]);
                $previous = $user->unsetRelation('roles')->getRoleNames()->values()->all();
                $locked = $this->guard->lockRole($role, forUpdate: false);
                $this->guard->lockPermissionsOf($user);
                // Giving a role needs its permissions; taking one away needs
                // the permissions the account holds now.
                $this->guard->assertMayGive($by, $locked);
                $this->guard->assertReaches($by, $user);
                $this->guard->assertKeepsAnOperator(fn () => $user->syncRoles([$locked]));
                // In the transaction: no change without its entry.
                $this->audit->record(AuditAction::RoleAssigned, $by, $user, ['role' => $locked->name, 'previous' => $previous]);

                return $this->invitations->revokeNoLongerAllowed($user, $by);
            }, 3);
        } catch (PrivilegeEscalation $e) {
            $this->audit->record(AuditAction::RoleAssigned, $by, $user, ['role' => $role->name, 'refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            return $this->refuse($request, 'privilege_escalation', 403, 'role', $e->getMessage(), $e->permissions);
        } catch (LastOperatorProtected $e) {
            $this->audit->record(AuditAction::RoleAssigned, $by, $user, ['role' => $role->name], AuditOutcome::Denied);

            return $this->refuse($request, 'last_operator', 409, 'role', $e->getMessage());
        }

        // A channel the account subscribed to is asked again, with its new permissions.
        $this->live->close($user->id);

        // Back to the page the change was made on (the account page), not to the list; a toast says it was done.
        Inertia::flash('toast', ['type' => 'success', 'message' => self::withRevoked(__('users.role_saved'), $ended)]);

        return back(fallback: route('users.show', $user));
    }

    public function lock(Request $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        if ($user->id === $actor->id) {
            return $this->refuse($request, 'cannot_lock_self', 422, 'lock', __('users.cannot_lock_self'));
        }

        return $this->changeLock($request, $user, $actor, true);
    }

    public function unlock(Request $request, int $user, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $user = User::query()->findOrFail($user);

        return $this->changeLock($request, $user, $actor, false);
    }

    private function changeLock(Request $request, User $user, User $actor, bool $locked): JsonResponse|RedirectResponse
    {
        $by = Actor::user($actor);
        $action = $locked ? AuditAction::UserLocked : AuditAction::UserUnlocked;

        try {
            $ended = DB::transaction(function () use ($by, $actor, $user, $locked, $action): int {
                if ($locked) {
                    $this->containment->hold($user);
                }
                $this->guard->lockAccounts([$user], [$actor]);
                $this->guard->lockPermissionsOf($user);
                // Nobody locks (or unlocks) an account that can do more than they can.
                $this->guard->assertReaches($by, $user);
                if ($locked) {
                    $this->guard->assertKeepsAnOperator(fn () => $user->forceFill(['locked_at' => now()])->save());
                } else {
                    // Unlocking never lowers the number of active operators.
                    $user->forceFill(['locked_at' => null])->save();
                }
                $this->audit->record($action, $by, $user);

                return $locked ? $this->containment->contain($user, $by) : 0;
            }, 3);
        } catch (PrivilegeEscalation $e) {
            $this->audit->record($action, $by, $user, ['refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            return $this->refuse($request, 'privilege_escalation', 403, 'lock', $e->getMessage(), $e->permissions);
        } catch (LastOperatorProtected $e) {
            $this->audit->record($action, $by, $user, [], AuditOutcome::Denied);

            return $this->refuse($request, 'last_operator', 409, 'lock', $e->getMessage());
        }

        // Back to the page the change was made on (the account page), not to the list; a toast says it was done.
        Inertia::flash('toast', ['type' => 'success', 'message' => self::withRevoked(__($locked ? 'users.lock_done' : 'users.unlock_done'), $ended)]);

        return back(fallback: route('users.show', $user));
    }

    private static function withRevoked(string $message, int $links): string
    {
        return $links === 0 ? $message : $message.' '.__('users.links_revoked', ['count' => $links]);
    }
}
