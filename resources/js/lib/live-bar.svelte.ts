// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { LiveStatus } from '@/lib/live.svelte';

/**
 * The state of the live connection of the page that is open, for the top bar of a phone (Dashboard-Phone.dc.html,
 * Status-Phone.dc.html show it there). A page reports it through LiveIndicator, the bar of the layout reads it; a page
 * without a live channel reports nothing, and the bar shows nothing.
 *
 * The state belongs to the page that reported it: when that page goes, it is gone, and a page that comes later
 * reports its own. The owner is checked on clearing so that the page being left (which clears after the new one has
 * reported, when the order of the two turns out the other way round) cannot take away the state of the page opened.
 */
const state = $state<{ owner: symbol | null; status: LiveStatus | null }>({
    owner: null,
    status: null,
});

export const liveBar = {
    get status(): LiveStatus | null {
        return state.status;
    },
};

export function reportLive(owner: symbol, status: LiveStatus): void {
    state.owner = owner;
    state.status = status;
}

export function clearLive(owner: symbol): void {
    if (state.owner === owner) {
        state.owner = null;
        state.status = null;
    }
}
