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
