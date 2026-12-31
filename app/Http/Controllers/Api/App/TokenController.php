<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\TokenPreset;
use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Models\User;
use App\Tokens\InvalidTokenRequest;
use App\Tokens\TokenIssuer;
use App\Tokens\TokenRevoker;
use App\Tokens\TokenView;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Issuing and revoking tokens from the interface (session path).
 *
 * Issuing (`tokens.manage_own`, behind a fresh password confirmation, K13)
 * always issues for the signed-in account. The answer carries the token once,
 * with `Cache-Control: no-store`; it is not flashed, not stored in the
 * session and not logged.
 */
final class TokenController extends Controller
{
    /** The expiry choices of the form, in days; `never` for none. */
    public const EXPIRY_CHOICES = ['30', '90', '365', 'never'];

    public function __construct(
        private readonly TokenIssuer $issuer,
        private readonly TokenRevoker $revoker,
    ) {}

    public function store(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:'.TokenIssuer::NAME_MAX],
            'preset' => ['nullable', 'string', Rule::enum(TokenPreset::class)],
            'permissions' => ['required_without:preset', 'array', 'max:'.count(Permission::cases())],
            'permissions.*' => ['string', Rule::enum(Permission::class)],
            'expires' => ['required', 'string', Rule::in(self::EXPIRY_CHOICES)],
        ]);

        /** @var list<string> $chosen */
        $chosen = array_values($validated['permissions'] ?? []);
        $permissions = $chosen !== []
            ? Permission::fromValues($chosen)
            : TokenPreset::from((string) $validated['preset'])->permissions();

        $expires = (string) $validated['expires'];
        $expiresAt = $expires === 'never' ? null : CarbonImmutable::now()->addDays((int) $expires);

        try {
            $new = $this->issuer->issue($user, Actor::user($user), (string) $validated['name'], $permissions, $expiresAt);
        } catch (PrivilegeEscalation $refused) {
            return response()->json([
                'message' => 'privilege_escalation',
                'refused' => Permission::values($refused->permissions),
            ], 403);
        } catch (InvalidTokenRequest $invalid) {
            throw ValidationException::withMessages([
                $invalid->reason === InvalidTokenRequest::EXPIRY ? 'expires' : $invalid->reason => __('tokens.invalid.'.$invalid->reason),
            ]);
        }

        app(SignInReview::class)->adopt($user, $request->session(), 'token', (int) $new->accessToken->getKey());

        return response()->json([
            'token' => TokenView::of($new->accessToken, $user),
            'plain_text' => $new->plainTextToken,
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    /**
     * Revokes one of the own tokens; another account's is 404. Self-service:
     * an account can always revoke its own tokens, also after it lost
     * `tokens.manage_own` (Spec 9.5, "revocable at any time").
     */
    #[SelfService]
    public function destroy(Request $request, int $token, #[CurrentUser] User $user): Response|JsonResponse
    {
        $found = PersonalAccessToken::query()
            ->whereKey($token)
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->first();

        if ($found !== null && ! app(SignInReview::class)->allows($user, $request->session())) {
            return self::reviewOpen();
        }

        return $this->revoke($found, $user, $request->boolean('revoke_invitations'));
    }

    /** Revokes any token of an account (`tokens.manage_all`); a satellite's token is revoked with its satellite. */
    public function destroyAny(Request $request, int $token, #[CurrentUser] User $user): Response|JsonResponse
    {
        $found = PersonalAccessToken::query()->where('tokenable_type', $user->getMorphClass())->find($token);
        // An own token stays as protected through this door.
        if ($found !== null && (int) $found->tokenable_id === (int) $user->getKey() && ! app(SignInReview::class)->allows($user, $request->session())) {
            return self::reviewOpen();
        }

        return $this->revoke($found, $user, $request->boolean('revoke_invitations'));
    }

    private static function reviewOpen(): JsonResponse
    {
        return response()->json(['message' => __('account.review.locked')], 403);
    }

    private function revoke(?PersonalAccessToken $token, User $user, bool $withInvitations): Response|JsonResponse
    {
        if ($token === null) {
            abort(404);
        }

        try {
            $this->revoker->revoke($token, Actor::user($user), $withInvitations);
        } catch (PrivilegeEscalation $refused) {
            return response()->json(['message' => 'privilege_escalation', 'refused' => Permission::values($refused->permissions)], 403);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        return response()->noContent();
    }
}
