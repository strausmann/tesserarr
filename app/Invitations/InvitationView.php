<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * An invitation as the interface shows it: field by field, never the model,
 * and never its hash.
 */
final class InvitationView
{
    /**
     * Who may see the list of open invitations, with its notes, recipients and creators: an account that may open the
     * users page (`users.view`) AND may make or revoke invitations. The one question every page that shows the list
     * asks (the users page, the start page), so the two cannot drift apart. The prop is left out entirely for
     * everybody else, not sent empty.
     *
     * @param  list<Permission>  $granted  the permissions of the viewer (Audience::granted)
     */
    public static function listVisibleTo(array $granted): bool
    {
        return in_array(Permission::UsersView, $granted, true)
            && (in_array(Permission::InvitationsCreate, $granted, true) || in_array(Permission::InvitationsRevoke, $granted, true));
    }

    /**
     * The invitation in the answer to whoever just issued it. The name of the account is for whoever may see
     * accounts: the id of a recovery was theirs to give, the name is not theirs to learn.
     *
     * @param  list<Permission>  $granted  the permissions of the issuer (Audience::granted)
     * @return array<string, mixed>
     */
    public static function answer(Invitation $invitation, array $granted): array
    {
        $view = self::of($invitation);

        return in_array(Permission::UsersView, $granted, true) ? $view : [...$view, 'for_user' => null];
    }

    /**
     * @param  Collection<int, string>|null  $names  shown names of the creators, by id (read when null)
     * @return array{id: int, kind: string, note: string|null, expires_at: string, created_at: string|null, created_by: string|null, via: string, for_user: string|null}
     */
    public static function of(Invitation $invitation, ?Collection $names = null): array
    {
        $by = $invitation->created_by_actor;
        $names ??= self::names(collect([$invitation]));
        $creatorId = in_array($by['type'], [Actor::USER, Actor::TOKEN], true) ? $by['id'] : null;

        return [
            'id' => (int) $invitation->id,
            'kind' => $invitation->kind->value,
            'note' => $invitation->note,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
            'created_by' => $creatorId === null ? null : (string) ($names[$creatorId] ?? '#'.$creatorId),
            'via' => match ($by['type']) {
                Actor::CLI => 'cli',
                Actor::TOKEN => 'api',
                default => 'ui',
            },
            'for_user' => $invitation->forUser?->username,
        ];
    }

    /**
     * The open invitations, newest first.
     *
     * @return list<array{id: int, kind: string, note: string|null, expires_at: string, created_at: string|null, created_by: string|null, via: string, for_user: string|null}>
     */
    public static function open(): array
    {
        $invitations = Invitation::query()->open()->with('forUser:id,username')->orderByDesc('id')->get();
        $names = self::names($invitations);

        return array_values($invitations->map(fn (Invitation $i) => self::of($i, $names))->all());
    }

    /**
     * @param  Collection<int, Invitation>  $invitations
     * @return Collection<int, string> shown names of the creators, by id
     */
    private static function names(Collection $invitations): Collection
    {
        $ids = $invitations->map(fn (Invitation $i) => $i->created_by_actor['id'] ?? null)->filter()->unique()->values();

        return User::query()->whereIn('id', $ids)->get(['id', 'username', 'display_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => $u->shownName()]);
    }
}
