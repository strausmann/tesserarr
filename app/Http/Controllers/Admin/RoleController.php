<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Authorization\BuiltInRoleImmutable;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleDeletion;
use App\Authorization\RoleGuard;
use App\Authorization\Roles;
use App\Broadcasting\LiveConnections;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireConfirmation;
use App\Http\Middleware\SetLocale;
use App\Identity\Rules\DisplayName;
use App\Invitations\InvitationService;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Normalizer;
use Spatie\Permission\Models\Role;
use Spoofchecker;

/**
 * Roles and permissions (Roles.dc.html): the catalogue per role, own roles
 * between the two built-in ones. The built-in roles are shown, never changed.
 * `satellite.execute` is not offered: only satellite tokens carry it.
 */
final class RoleController extends Controller
{
    use RefusesGuardedChanges;

    private const NAMES_LOCK = 'roles.name';

    /** The catalogue as the page groups it (the groups of the artboard). */
    private const GROUPS = [
        'users' => [Permission::UsersView, Permission::UsersManage, Permission::RolesManage, Permission::InvitationsCreate, Permission::InvitationsRevoke, Permission::LoginMethodsManage],
        'tokens' => [Permission::TokensManageOwn, Permission::TokensManageAll],
        'media' => [Permission::CatalogBrowse, Permission::CatalogViewAll, Permission::SharesManage, Permission::GrantsManage],
        'operations' => [Permission::StatusView, Permission::ConnectionsView, Permission::ConnectionsManage, Permission::SatellitesManage, Permission::AuditView, Permission::SettingsManage],
    ];

    public function __construct(
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
        private readonly RoleDeletion $deletion,
        private readonly LiveConnections $live,
        private readonly InvitationService $invitations,
        private readonly ConfirmationProofs $proofs,
    ) {}

    public function index(#[CurrentUser] User $actor): Response
    {
        $roles = Role::query()->where('guard_name', Roles::GUARD)->with('permissions:id,name')->get()
            ->sortBy(fn (Role $role) => match ((string) $role->getAttribute('name')) {
                Roles::OPERATOR => '0',
                Roles::USER => '2',
                default => '1'.mb_strtolower((string) $role->getAttribute('name')),
            })->values();

        $members = DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())
            ->selectRaw('role_id, count(*) as members')->groupBy('role_id')->pluck('members', 'role_id');

        return Inertia::render('admin/Roles', [
            'groups' => array_map(fn (string $key, array $permissions) => [
                'key' => $key,
                'permissions' => Permission::values($permissions),
            ], array_keys(self::GROUPS), array_values(self::GROUPS)),
            'roles' => $roles->map(fn (Role $role) => [
                'id' => $role->getKey(),
                'name' => $role->getAttribute('name'),
                'built_in' => Roles::isBuiltIn((string) $role->getAttribute('name')),
                'permissions' => Permission::values(RoleGuard::permissionsOfRole($role)),
                'members' => (int) ($members[$role->getKey()] ?? 0),
                // Open invitation links its members issued: a change or the deletion may end some (ADR-0030).
                'open_links' => $this->invitations->countLinksOfRole($role),
            ])->all(),
            'grantable' => Permission::values($this->guard->grantableBy(Actor::user($actor))),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $actor): \Symfony\Component\HttpFoundation\Response
    {
        // Checked and stored in one form, so that two names never differ only in what nobody can see.
        if (is_string($request->input('name'))) {
            $request->merge(['name' => self::normalisedName($request->string('name')->toString())]);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:64', new DisplayName, $this->newRoleName()],
            ...$this->permissionRules(),
        ]);
        $permissions = Permission::ordered(Permission::fromValues($validated['permissions'] ?? []));
        $name = (string) $validated['name'];
        $by = Actor::user($actor);
        // A new role with administrative permissions needs a fresh second factor (ADR-0030).
        if (array_intersect(Permission::values($permissions), Permission::values(Permission::administrative())) !== []
            && $this->proofs->consume($request->session(), $actor, SecurityAction::ChangeRole) === null) {
            return RequireConfirmation::refusal($request, SecurityAction::ChangeRole);
        }

        try {
            $role = DB::transaction(function () use ($by, $actor, $name, $permissions): Role {
                // Two creations at once would each pass the check of the name above before either role exists,
                // and the unique index knows no look-alike: checked again under one lock, held until the commit.
                DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::NAMES_LOCK]);
                Validator::make(['name' => $name], ['name' => [$this->newRoleName()]])->validate();

                // The check after the locks on the actor's permissions (RoleGuard).
                $this->guard->lockAccounts([], [$actor]);
                $this->guard->assertCanGrant($by, $permissions);
                /** @var Role $role */
                $role = Role::create(['name' => $name, 'guard_name' => Roles::GUARD]);
                $role->syncPermissions(Permission::values($permissions));
                $this->audit->record(AuditAction::RoleCreated, $by, $role, ['role' => $name, 'permissions' => Permission::values($permissions)]);

                return $role;
            }, 3);
        } catch (PrivilegeEscalation $e) {
            $this->audit->record(AuditAction::RoleCreated, $by, null, ['role' => $name, 'refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            return $this->refuse($request, 'privilege_escalation', 403, 'permissions', $e->getMessage(), $e->permissions);
        } catch (UniqueConstraintViolationException) {
            // Two roles of the same name at once: the index on lower(name) keeps one.
            throw ValidationException::withMessages(['name' => __('validation.role.taken')]);
        }

        return to_route('roles.index');
    }

    public function update(Request $request, int $role, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        // Looked up here, after `can:`: a missing row answers like an existing one to who may not (RouteModelAnswersTest).
        $role = Role::query()->findOrFail($role);

        $by = Actor::user($actor);
        $name = (string) $role->getAttribute('name');

        $validated = $request->validate($this->permissionRules());
        $after = Permission::ordered(Permission::fromValues($validated['permissions'] ?? []));

        try {
            [$lost, $ended] = DB::transaction(function () use ($by, $actor, $role, $after, $name): array {
                // Every check after the locks (the actor's account, then the
                // role), on the role as it is now.
                // Members whose open invitation links the change may end: their links first, then their
                // accounts with the actor's (ADR-0025 order).
                $issuers = $this->invitations->holdLinksOfRole($role);
                $this->guard->lockAccounts([], [$actor, ...$issuers]);
                $locked = $this->guard->lockRole($role, forUpdate: true);
                $before = RoleGuard::permissionsOfRole($locked);
                // Removing a permission needs it as much as adding one.
                $this->guard->assertMayChangePermissions($by, $locked);
                $this->guard->assertCanGrant($by, $after);
                $locked->syncPermissions(Permission::values($after));
                // In the transaction: no change without its entry.
                $this->audit->record(AuditAction::RoleChanged, $by, $locked, [
                    'role' => $name,
                    'added' => Permission::values(array_values(array_diff_key(self::keyed($after), self::keyed($before)))),
                    'removed' => Permission::values(array_values(array_diff_key(self::keyed($before), self::keyed($after)))),
                ]);

                $ended = $this->invitations->revokeNoLongerAllowedOfRole($locked, $by);

                return [array_diff_key(self::keyed($before), self::keyed($after)) !== [], $ended];
            }, 3);
        } catch (BuiltInRoleImmutable $e) {
            $this->audit->record(AuditAction::RoleChanged, $by, $role, ['role' => $name], AuditOutcome::Denied);

            return $this->refuse($request, 'built_in_role_immutable', 422, 'permissions', $e->getMessage());
        } catch (PrivilegeEscalation $e) {
            $this->audit->record(AuditAction::RoleChanged, $by, $role, ['role' => $name, 'refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            return $this->refuse($request, 'privilege_escalation', 403, 'permissions', $e->getMessage(), $e->permissions);
        }

        // What a member has open ends with the permission (ADR-0025): the pages still allowed subscribe again.
        if ($lost) {
            $members = DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())->where('role_id', $role->getKey())->pluck('model_id');
            $this->live->closeAll(array_values(array_map(intval(...), $members->all())));
        }
        if ($ended > 0) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('users.links_revoked', ['count' => $ended])]);
        }

        return to_route('roles.index');
    }

    /**
     * Deletes an own role; its members get the role "user" (RoleDeletion).
     */
    public function destroy(Request $request, int $role, #[CurrentUser] User $actor): JsonResponse|RedirectResponse
    {
        $role = Role::query()->findOrFail($role);

        $by = Actor::user($actor);
        $name = (string) $role->getAttribute('name');

        try {
            $this->deletion->delete($by, $role);
        } catch (BuiltInRoleImmutable $e) {
            $this->audit->record(AuditAction::RoleDeleted, $by, $role, ['role' => $name], AuditOutcome::Denied);

            return $this->refuse($request, 'built_in_role_immutable', 422, 'role', $e->getMessage());
        } catch (PrivilegeEscalation $e) {
            $this->audit->record(AuditAction::RoleDeleted, $by, $role, ['role' => $name, 'refused' => Permission::values($e->permissions)], AuditOutcome::Denied);

            return $this->refuse($request, 'privilege_escalation', 403, 'role', $e->getMessage(), $e->permissions);
        }

        return to_route('roles.index');
    }

    /** @return array<string, list<mixed>> */
    private function permissionRules(): array
    {
        return [
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(Permission::values(Permission::assignableToUsers()))],
        ];
    }

    /** A name no role has yet (compared without case), no built-in name, and none that looks like one of those. */
    private function newRoleName(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $name = (string) $value;
            if (Roles::isBuiltIn($name) || Role::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
                $fail('validation.role.taken')->translate();

                return;
            }
            $like = self::lookAlikeOf($name, self::takenRoleNames());
            if ($like !== null) {
                $fail('validation.role.confusable')->translate(['name' => $like]);
            }
        };
    }

    /**
     * The names a new role must not be taken for: every role, and for a built-in one also what the interface
     * shows for it, in every language.
     *
     * @return list<string>
     */
    private static function takenRoleNames(): array
    {
        $names = array_values(Role::query()->orderBy('id')->pluck('name')->map(fn ($name): string => (string) $name)->all());
        foreach (Roles::builtIn() as $builtIn) {
            $names[] = $builtIn;
            foreach (SetLocale::SUPPORTED as $locale) {
                $names[] = (string) trans('roles.name.'.$builtIn, [], $locale);
            }
        }

        return $names;
    }

    /**
     * The first of $taken that a person can take for $name, or null: the same without case, or one of ICU's
     * confusables (a Cyrillic letter for a Latin one, a digit for a letter). The check of ICU knows no case
     * folding and ext-intl offers no skeleton to fold, so both names are compared in every usual writing: as
     * given, lower, upper, a capital first letter and capitals on every word.
     *
     * @param  list<string>  $taken
     */
    private static function lookAlikeOf(string $name, array $taken): ?string
    {
        $checker = new Spoofchecker;
        $writings = self::writingsOf($name);
        foreach ($taken as $other) {
            foreach (self::writingsOf($other) as $theirs) {
                foreach ($writings as $mine) {
                    if ($mine === $theirs || $checker->areConfusable($mine, $theirs)) {
                        return $other;
                    }
                }
            }
        }

        return null;
    }

    /** NFKC, every run of white space one space, none at the ends. */
    private static function normalisedName(string $name): string
    {
        $form = Normalizer::normalize($name, Normalizer::FORM_KC);
        $name = $form === false ? $name : $form;

        return trim(preg_replace('/[\\s\\p{Z}]+/u', ' ', $name) ?? $name);
    }

    /** @return list<string> */
    private static function writingsOf(string $name): array
    {
        $name = self::normalisedName($name);
        $lower = mb_strtolower($name);

        return array_values(array_unique([
            $name,
            $lower,
            mb_strtoupper($name),
            mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1),
            mb_convert_case($name, MB_CASE_TITLE),
        ]));
    }

    /**
     * @param  list<Permission>  $permissions
     * @return array<string, Permission>
     */
    private static function keyed(array $permissions): array
    {
        return array_combine(Permission::values($permissions), $permissions);
    }
}
