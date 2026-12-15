// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ConnectionRow } from './connections';

/**
 * The setup checklist in the interface (Setup.dc.html, Dashboard.dc.html,
 * task 22a). The server reads every state from the real state of the
 * instance; this file only arranges what it sends: the position in the
 * list, the neighbours of a step, the way back from the page a step opens.
 */

export type StepName =
    | 'second_factor'
    | 'mail'
    | 'plex'
    | 'satellite'
    | 'media_share'
    | 'syncthing'
    | 'grants'
    | 'first_invite';

export type StepState = 'done' | 'open' | 'skipped' | 'not_applicable';

export type StepRow = {
    step: StepName;
    state: StepState;
    required: boolean;
    /** The page that does the step, a path of this application. */
    href: string;
    /** Whether the account may do the step (the permissions of that page). */
    allowed: boolean;
    needs: string[];
    /** The connection a Plex or Syncthing step shows; null when there is none or the account may not see it. */
    connection: ConnectionRow | null;
};

/** What the card on the start page shows. */
export type CardData = {
    done: number;
    total: number;
    next: StepName | null;
    href: string;
};

export type Progress = { done: number; total: number };

/** The wizard, and where a page of a step sends the browser back to once it has saved. */
export const WIZARD = '/first-run';

/** The page of a step with the way back to the wizard (`?return=`, server side ReturnPath). */
export function withReturn(href: string): string {
    return `${href}${href.includes('?') ? '&' : '?'}return=${encodeURIComponent(WIZARD)}`;
}

/** The wizard at a step. */
export function stepHref(step: StepName): string {
    return `${WIZARD}?step=${step}`;
}

/** The steps that apply to this instance, in the order of the wizard. */
export function applicable(steps: StepRow[]): StepRow[] {
    return steps.filter((s) => s.state !== 'not_applicable');
}

/** "Step 3 of 7": the place of `current` among the steps that apply; null when it is none of them. */
export function positionOf(
    steps: StepRow[],
    current: StepName | null,
): { index: number; total: number } | null {
    const list = applicable(steps);
    const at = list.findIndex((s) => s.step === current);

    return at < 0 ? null : { index: at + 1, total: list.length };
}

/** The steps before and after `current` among those that apply. */
export function neighbours(
    steps: StepRow[],
    current: StepName | null,
): { previous: StepName | null; next: StepName | null } {
    const list = applicable(steps);
    const at = list.findIndex((s) => s.step === current);
    if (at < 0) {
        return { previous: null, next: null };
    }

    return {
        previous: list[at - 1]?.step ?? null,
        next: list[at + 1]?.step ?? null,
    };
}

/** A step is skipped only when it is optional, still open and the account may do it. */
export function canSkip(row: StepRow): boolean {
    return !row.required && row.state === 'open' && row.allowed;
}

/** Whole percent of the steps handled, for the width of a bar; 0 when nothing applies. */
export function percent(progress: Progress): number {
    return progress.total <= 0
        ? 0
        : Math.min(
              100,
              Math.max(0, Math.round((progress.done / progress.total) * 100)),
          );
}

/** The shape that goes with a state (never colour alone). */
export function shapeOfState(state: StepState): 'ok' | 'warn' | 'none' {
    return state === 'done' ? 'ok' : state === 'skipped' ? 'warn' : 'none';
}
