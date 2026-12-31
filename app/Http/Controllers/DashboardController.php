<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Audit\AuditPresenter;
use App\Authorization\Permission;
use App\Http\SelfService;
use App\Http\Ui\Audience;
use App\Invitations\InvitationView;
use App\Models\User;
use App\Setup\SetupChecklist;
use App\Setup\SetupProgress;
use App\Setup\SetupState;
use App\Status\StatusOverview;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The operator's start page (Dashboard.dc.html). It needs no permission of
 * its own: each of its sections asks for its permission, on the server: the health
 * of the satellites and connections needs `status.view`, the open invitations `users.view` and (`invitations.create`
 * or `invitations.revoke`), the same rule as the users page (InvitationView::listVisibleTo), the latest log entries
 * `audit.view`.
 * The sections read what the other pages read (StatusOverview, InvitationView, AuditPresenter). A friend (no administrative
 * permission) is sent to "/", which knows the right home.
 */
#[SelfService]
final class DashboardController extends Controller
{
    /** How many invitations and log entries the start page lists; the full lists are one link away. */
    private const LISTED = 5;

    public function __construct(
        private readonly SetupChecklist $checklist,
        private readonly SetupState $setup,
    ) {}

    public function __invoke(#[CurrentUser] User $user, AuditPresenter $presenter): Response|RedirectResponse
    {
        $granted = Audience::granted($user);
        if (Audience::fromGranted($granted) !== Audience::Operator) {
            return redirect()->route('home');
        }

        $props = ['setup' => $this->card($user, $granted)];

        // Each section is delivered only to an account that holds its permission (the server decides, the page only
        // draws what it got): without it the prop is not there at all, so no count and no name travels. Each is a
        // closure, so a live reload of one section computes that one only.
        $has = fn (Permission $permission): bool => in_array($permission, $granted, true);
        if ($has(Permission::StatusView)) {
            $props['health'] = static fn (): array => StatusOverview::health(now());
        }
        // The same question the users page asks (InvitationView::listVisibleTo): notes, recipients and creators are
        // for whoever may open the users page; with `invitations.create` alone the prop is not there at all.
        if (InvitationView::listVisibleTo($granted)) {
            $props['invitations'] = static function (): array {
                $open = InvitationView::open();

                return [
                    'total' => count($open),
                    'items' => array_slice($open, 0, self::LISTED),
                ];
            };
        }
        if ($has(Permission::AuditView)) {
            // The same presenter as the audit log page: names by current account, never an address, no context.
            $props['audit'] = fn (): array => array_map(
                static fn (array $entry): array => Arr::except($entry, ['context']),
                $presenter->present(AuditEntry::query()->orderByDesc('id')->limit(self::LISTED)->get(), $user),
            );
        }

        return Inertia::render('Dashboard', $props);
    }

    /**
     * The setup card: the progress and the next step, or null when it is not
     * to be shown (no right to change settings, hidden, or nothing required
     * is open any more).
     *
     * @param  list<Permission>  $granted
     * @return array{done: int, total: int, next: string|null, href: string}|null
     */
    private function card(User $user, array $granted): ?array
    {
        if (! in_array(Permission::SettingsManage, $granted, true) || $this->setup->dismissed()) {
            return null;
        }

        $progress = SetupProgress::of($this->checklist->forActor(Actor::user($user)));
        if ($progress->complete) {
            return null;
        }

        return [...$progress->toArray(), 'next' => $progress->next?->value, 'href' => '/first-run'];
    }
}
