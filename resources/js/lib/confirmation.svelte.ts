// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { confirmationState } from './confirmation';
import type { ProofKind, SecurityAction } from './confirmation';

/**
 * The one confirmation dialog of a page (components/account/ConfirmDialog.svelte):
 * ensureConfirmed() resolves with true at once when a fresh proof for the
 * change is there already, otherwise it opens the dialog and resolves with
 * true once the account confirmed, false when the person cancelled.
 */
type Pending = {
    action: SecurityAction;
    label: string;
    kinds: ProofKind[];
    resolve: (confirmed: boolean) => void;
};

let pending = $state<Pending | null>(null);

export async function ensureConfirmed(
    action: SecurityAction,
    label: string,
    lookup = confirmationState,
): Promise<boolean> {
    const state = await lookup(action);
    if (state.confirmed) {
        return true;
    }
    pending?.resolve(false);

    return new Promise((resolve) => {
        pending = { action, label, kinds: state.kinds, resolve };
    });
}

export function currentConfirmation(): Pending | null {
    return pending;
}

export function settleConfirmation(confirmed: boolean): void {
    const open = pending;
    pending = null;
    open?.resolve(confirmed);
}

/**
 * For a submit button whose form needs a fresh proof: every click (also the
 * one of an implicit submission by Enter) asks for the confirmation first,
 * then sends the form with that button as submitter. requestSubmit() fires a
 * submit event and no click, so nothing has to be let through, and a second
 * attempt after a refused one asks again (the server used up the proof). The
 * button is taken before the await: event.currentTarget is null once the click
 * has been dispatched.
 */
export function confirmBeforeSubmit(
    action: SecurityAction,
    label: () => string,
    confirm: typeof ensureConfirmed = ensureConfirmed,
): (event: MouseEvent) => Promise<void> {
    return async (event) => {
        event.preventDefault();
        const submitter = event.currentTarget as HTMLButtonElement;
        const form = submitter.closest('form');
        if (form && (await confirm(action, label()))) {
            form.requestSubmit(submitter);
        }
    };
}
