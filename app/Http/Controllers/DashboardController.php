<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Http\SelfService;
use App\Http\Ui\Audience;
use App\Models\User;
use App\Setup\SetupChecklist;
use App\Setup\SetupProgress;
use App\Setup\SetupState;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The operator's start page (Dashboard.dc.html). It needs no permission of
 * its own: each of its sections is filled by the task that builds it and
 * asks for that section's permission. A friend (no administrative
 * permission) is sent to "/", which knows the right home.
 */
#[SelfService]
final class DashboardController extends Controller
{
    public function __construct(
        private readonly SetupChecklist $checklist,
        private readonly SetupState $setup,
    ) {}

    public function __invoke(#[CurrentUser] User $user): Response|RedirectResponse
    {
        $granted = Audience::granted($user);
        if (Audience::fromGranted($granted) !== Audience::Operator) {
            return redirect()->route('home');
        }

        return Inertia::render('Dashboard', ['setup' => $this->card($user, $granted)]);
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
