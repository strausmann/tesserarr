// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { SecurityAction } from './confirmation';

/**
 * The one confirmation dialog of a page (components/account/ConfirmDialog.svelte):
 * ensureConfirmed() opens it for a change and resolves with true once the
 * account confirmed it, false when the person cancelled.
 */
type Pending = {
    action: SecurityAction;
    label: string;
    resolve: (confirmed: boolean) => void;
};

let pending = $state<Pending | null>(null);

export function ensureConfirmed(
    action: SecurityAction,
    label: string,
): Promise<boolean> {
    pending?.resolve(false);

    return new Promise((resolve) => {
        pending = { action, label, resolve };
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
