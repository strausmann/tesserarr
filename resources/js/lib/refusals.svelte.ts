// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * What the shared refusal places (components/Refusals.svelte) show, for lib/refusals.ts. One place is on screen per
 * layout and one in each open dialog; `scope` names the one that has the messages (null: the page).
 */
export const refusals = $state({
    scope: null as string | null,
    /** Messages no part of the page shows: visible and announced. */
    shown: [] as string[],
    /** Messages the page shows but does not announce: announced only. */
    spoken: [] as string[],
});

export function clearRefusals(): void {
    refusals.scope = null;
    refusals.shown = [];
    refusals.spoken = [];
}
