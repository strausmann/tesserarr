<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionView;
use App\Http\Ui\Audience;
use App\Models\User;
use App\Setup\SetupChecklist;
use App\Setup\SetupProgress;
use App\Setup\SetupState;
use App\Setup\SetupStep;
use App\Setup\StepNotSkippable;
use App\Setup\StepState;
use App\Setup\StepStatus;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The guided setup (task 22a, Setup.dc.html, Setup-Phone.dc.html): a step list
 * of what the first run still lacks, one step at a time. Every step opens or
 * embeds a page that exists anyway; there is no right of its own and no
 * endpoint that sets something up here. The routes need `settings.manage`
 * (the setup is the operator's), and each step asks for the permissions of
 * the page it opens (SetupStep::permissions) before it is offered.
 *
 * What is open, done or skipped is read each time (SetupChecklist); the
 * wizard resumes at the first open step, which is also where "Continue" of the
 * card on the start page leads.
 */
final class SetupController extends Controller
{
    public function __construct(
        private readonly SetupChecklist $checklist,
        private readonly SetupState $state,
    ) {}

    public function show(Request $request, #[CurrentUser] User $user): Response
    {
        $statuses = $this->checklist->forActor(Actor::user($user));
        $progress = SetupProgress::of($statuses);

        // Seen complete (or not any more): a note for the operator, never read to decide a step.
        $this->state->recordCompletion($progress->complete);

        return Inertia::render('setup/Wizard', [
            'steps' => array_map(fn (StepStatus $status) => $this->row($status), $statuses),
            'current' => $this->current($request->query('step'), $statuses, $progress)?->value,
            'progress' => $progress->toArray(),
            'complete' => $progress->complete,
            'dismissed' => $this->state->dismissed(),
            // The Plex servers whose libraries the media share step can offer (task 22b): only those that answered.
            'plex_connections' => $this->plexConnections($user),
        ]);
    }

    /** Skips an optional step; a required one is refused. */
    public function skip(string $step, #[CurrentUser] User $user): RedirectResponse
    {
        $parsed = SetupStep::tryFrom($step) ?? abort(404);

        // The page the step opens needs these: skipping is no way around them.
        $granted = Permission::values(Audience::granted($user));
        abort_unless(array_diff(Permission::values($parsed->permissions()), $granted) === [], 403);

        try {
            $this->state->skip($parsed, Actor::user($user));
        } catch (StepNotSkippable) {
            abort(422, 'step_not_skippable');
        }

        return redirect()->route('setup.wizard');
    }

    public function dismiss(#[CurrentUser] User $user): RedirectResponse
    {
        $this->state->dismiss(Actor::user($user));

        return back();
    }

    public function restore(#[CurrentUser] User $user): RedirectResponse
    {
        $this->state->restore(Actor::user($user));

        return back();
    }

    /**
     * The step to show: the one asked for when it applies, else the first
     * open step the account can do, else the first open one; none when
     * everything is handled.
     *
     * @param  list<StepStatus>  $statuses
     */
    private function current(mixed $asked, array $statuses, SetupProgress $progress): ?SetupStep
    {
        $step = is_string($asked) ? SetupStep::tryFrom($asked) : null;
        foreach ($statuses as $status) {
            if ($status->step === $step && $status->state !== StepState::NotApplicable) {
                return $step;
            }
        }

        return $progress->next;
    }

    /** @return array<string, mixed> */
    private function row(StepStatus $status): array
    {
        $kind = match ($status->step) {
            SetupStep::Plex => ConnectionKind::Plex,
            SetupStep::Syncthing => ConnectionKind::Syncthing,
            default => null,
        };
        // The connection a step shows is the page of the connection, behind its permission.
        $connection = $kind !== null && $status->allowed ? $this->checklist->connectionOf($kind) : null;

        return [
            ...$status->toArray(),
            'allowed' => $status->allowed,
            'needs' => Permission::values($this->checklist->permissionsFor($status->step)),
            'connection' => $connection === null ? null : ConnectionView::row($connection),
        ];
    }

    /** @return list<array{id: int, slug: string, name: string}> */
    private function plexConnections(User $user): array
    {
        $granted = Permission::values(Audience::granted($user));
        if (! in_array(Permission::SharesManage->value, $granted, true)) {
            return [];
        }

        $answering = [];
        foreach (Connection::query()->where('kind', ConnectionKind::Plex->value)->orderBy('name')->get() as $connection) {
            if ($connection->lastState() === 'ok') {
                $answering[] = ['id' => (int) $connection->id, 'slug' => (string) $connection->slug, 'name' => (string) $connection->name];
            }
        }

        return $answering;
    }
}
