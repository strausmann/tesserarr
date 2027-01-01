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
 * changing controls while `busy`.
 */
export function oneChange(errorBag: string) {
    let busy = $state(false);
    let asking = false;

    return {
        get busy(): boolean {
            return busy;
        },
        async commit(change: Change): Promise<void> {
            const settled = change.settled ?? (() => {});
            if (busy || asking) {
                return settled();
            }
            if (change.proof) {
                asking = true;
                const proven = await change.proof();
                asking = false;
                if (!proven) {
                    return settled();
                }
            }
            // Only now: the confirmation dialog returns the focus to a control that has to take it.
            busy = true;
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
                    settled();
                },
            });
        },
    };
}
