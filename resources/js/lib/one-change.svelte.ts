// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from '@/lib/i18n';

type Refused = Record<string, string>;
/** The part of the answered page a change reads. */
type Answer = { flash?: { oidc_version?: string } };

export type VisitOptions = {
    preserveScroll: boolean;
    errorBag: string;
    onSuccess: (answer?: Answer) => void;
    onError: (refused: Refused) => void;
    onFinish: () => void;
};

export type Change = {
    /** What the change is made to: a refusal that is not on screen names it. */
    name: string;
    send: (options: VisitOptions) => void;
    /** Asked before sending, e.g. a fresh second factor. */
    proof?: () => Promise<boolean>;
    /** Shows the refusal where the change was made; false when that place is gone. */
    shows: (refused: Refused) => boolean;
    /** With the state the change left, where the server names it. */
    saved?: (version?: string) => void;
    /** Ran when the change is over, or was not sent at all. */
    settled?: () => void;
};

/**
 * One change of a panel at a time. Inertia drops a running visit for a new one, after the server may have saved
 * it, and a change sent before the answer would name a state that is no longer stored. The panel locks its
 * changing controls while `busy`, from the look-up of the confirmation on: with `aria-disabled` and
 * `refuseLocked`, never `disabled`, so that the focus stays where it is (or returns from the dialog).
 */
export function oneChange(errorBag: string) {
    let busy = $state(false);
    let sending = $state(false);

    return {
        get busy(): boolean {
            return busy;
        },
        /** From the request on: the confirmation asked before it is not "saving" yet. */
        get sending(): boolean {
            return sending;
        },
        async commit(change: Change): Promise<void> {
            const settled = change.settled ?? (() => {});
            if (busy) {
                return settled();
            }
            busy = true;
            if (change.proof && !(await change.proof())) {
                busy = false;

                return settled();
            }
            sending = true;
            change.send({
                preserveScroll: true,
                errorBag,
                onSuccess: (answer) =>
                    change.saved?.(answer?.flash?.oidc_version),
                onError: (refused) => {
                    if (!change.shows(refused)) {
                        toast.error(
                            t('oidc.refused_for', {
                                name: change.name,
                                reason: Object.values(refused)[0] ?? '',
                            }),
                        );
                    }
                },
                // Also without an answer: a network error, a server error, or leaving the page.
                onFinish: () => {
                    busy = false;
                    sending = false;
                    settled();
                },
            });
        },
    };
}

/** For `onclickcapture` around locked controls: a click (also by keyboard) on one of them does nothing. */
export function refuseLocked(event: Event): void {
    if ((event.target as Element).closest('[aria-disabled="true"]')) {
        event.preventDefault();
        event.stopPropagation();
    }
}
