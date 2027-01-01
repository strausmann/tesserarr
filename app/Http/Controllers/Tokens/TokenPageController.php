<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Tokens;

use App\Audit\Actor;
use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Authorization\RoleGuard;
use App\Authorization\TokenPreset;
use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Invitations\OpenLinks;
use App\Models\User;
use App\Support\PageParameter;
use App\Tokens\TokenRevoker;
use App\Tokens\TokenView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The token page (Tokens.dc.html), self-service: the own tokens, which an
 * account can always see and revoke; the form only with `tokens.manage_own`;
 * and
 * with `tokens.manage_all` every token with its owner (admin/Tokens). The
 * form issues through the session API (Api\App\TokenController), so the new
 * token travels in one JSON answer and never in a page, the session or the
 * browser history. The list is shown a page at a time, newest first: every
 * token stays reachable and can be revoked, however many there are.
 */
#[SelfService]
final class TokenPageController extends Controller
{
    public const PER_PAGE = 50;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly RoleGuard $guard,
        private readonly OpenLinks $links,
        private readonly TokenRevoker $revoker,
    ) {}

    public function __invoke(Request $request, #[CurrentUser] User $user): Response
    {
        $all = $this->allows($user, Permission::TokensManageAll);

        // Tokens of accounts only: a satellite's token belongs to the satellite and is managed on its page (task 18).
        $query = PersonalAccessToken::query()->where('tokenable_type', $user->getMorphClass())->orderByDesc('id');
        if (! $all) {
            $query->where('tokenable_id', $user->getKey());
        }
        $total = (clone $query)->count();
        $page = $query->paginate(self::PER_PAGE, ['id', 'tokenable_type', 'tokenable_id', 'name', 'abilities', 'last_used_at', 'expires_at', 'created_at'], page: PageParameter::page($request->query('page'), $total, self::PER_PAGE), total: $total);
        $tokens = $page->getCollection();

        $owners = User::query()
            ->whereIn('id', $tokens->where('tokenable_type', $user->getMorphClass())->pluck('tokenable_id')->unique())
            ->get(['id', 'username', 'display_name'])
            ->keyBy('id');

        $grantable = $this->guard->grantableBy(Actor::user($user), $user);

        $links = $this->links->countByTokens(array_values($tokens->map(fn (PersonalAccessToken $token) => (int) $token->getKey())->all()));
        $mayRevoke = [];
        foreach ($tokens->pluck('tokenable_id')->unique() as $owner) {
            $mayRevoke[(int) $owner] = $this->revoker->mayRevokeInvitations(Actor::user($user), (int) $owner);
        }

        return Inertia::render($all ? 'admin/Tokens' : 'account/Tokens', [
            'tokens' => $tokens->map(fn (PersonalAccessToken $token) => TokenView::of(
                $token,
                $user,
                $owners->get((int) $token->getAttribute('tokenable_id')),
                $mayRevoke[(int) $token->getAttribute('tokenable_id')]
                    ? $links[$token->getAttribute('tokenable_id').':'.$token->getKey()] ?? 0
                    : 0,
            ))->values()->all(),
            'pager' => [
                'page' => $page->currentPage(),
                'newer' => $page->previousPageUrl(),
                'older' => $page->nextPageUrl(),
                'shown' => $page->count(),
                'total' => $total,
            ],
            'grantable' => Permission::values($grantable),
            'administrative' => Permission::values(Permission::administrative()),
            'presets' => array_map(fn (TokenPreset $preset) => [
                'key' => $preset->value,
                'permissions' => Permission::values($preset->permissions()),
                'available' => array_filter($preset->permissions(), fn (Permission $p) => ! in_array($p, $grantable, true)) === [],
            ], TokenPreset::cases()),
            'can' => [
                'issue' => $grantable !== [] && $this->allows($user, Permission::TokensManageOwn),
                'revoke_any' => $all,
                'view_roles' => $this->allows($user, Permission::RolesManage),
            ],
            'base_url' => rtrim((string) config('app.url'), '/').'/api/v1/',
        ]);
    }

    private function allows(User $user, Permission $permission): bool
    {
        return $this->authorizer->allows($user, null, $permission)->allowed;
    }
}
