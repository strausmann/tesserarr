// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { untrack } from 'svelte';
import type { Lookup } from '@/lib/search.svelte';

/** One hit of the phone search: a name, a kind next to it (optional) and a line below. */
export type SearchResult = {
    key: string;
    name: string;
    tag?: string;
    sub: string;
    /** The hit leads nowhere for this account: it is information, not a button. */
    inert?: boolean;
};

/**
 * What a page lets the magnifier of the top bar search (Catalog-Phone.dc.html, Status-Phone.dc.html). The page owns
 * what is searched and what a hit does; the bar owns the magnifier and the dialog.
 */
export type SearchSource = {
    /** Accessible name of the dialog and of its field ("Search the titles"). */
    label: string;
    /** The sentence the dialog says before a query is typed ("Type a title …"). */
    hint: string;
    /** What the empty field says it takes. */
    placeholder?: string;
    /** Characters a query needs at least; fewer are not asked. */
    minLength?: number;
    lookup: Lookup<SearchResult>;
    onpick: (result: SearchResult) => void;
};

/**
 * The search of the page that is open, for the top bar of a phone. The same pattern as the live sign (live-bar): a
 * page reports it, the bar reads it, a page without a search reports nothing and the bar shows no magnifier. The
 * state belongs to the page that reported it; the owner is checked on clearing so that the page being left cannot
 * take away the search of the page opened.
 */
const state = $state<{ owner: symbol | null; source: SearchSource | null }>({
    owner: null,
    source: null,
});

export const searchBar = {
    get source(): SearchSource | null {
        return state.source;
    },
    /** Names the owner: a new page gets a new dialog (and a new query), also when the old one stayed mounted. */
    get owner(): symbol | null {
        return state.owner;
    },
};

export function reportSearch(owner: symbol, source: SearchSource): void {
    state.owner = owner;
    state.source = source;
}

/**
 * Called while a page initialises: reports its search to the bar and takes it back when the page goes. The source is
 * read once; what it searches it reads when asked (`lookup` sees the current props of the page).
 */
export function useSearch(source: () => SearchSource): void {
    const owner = Symbol('search');
    $effect(() => {
        reportSearch(owner, untrack(source));

        return () => clearSearch(owner);
    });
}

export function clearSearch(owner: symbol): void {
    if (state.owner === owner) {
        state.owner = null;
        state.source = null;
    }
}
