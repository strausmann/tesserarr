// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { router as inertia } from '@inertiajs/svelte';
import { toast } from 'svelte-sonner';
import { t } from './i18n';

/**
 * Holds back a change that is on its way already: Enter and then a click on the same button must send once. Inertia
 * would cancel the first visit for the second, and the refusal the server flashed for the first is used up by a
 * redirect nobody sees: the second answer comes without errors and the dialog closes as if it had worked.
 *
 * A request without an answer must not hold the change back for good, nor say nothing:
 *
 * - a dialog opened anew cancels what was sent from it before, so that a late answer neither closes nor changes it and
 *   the change can be sent again (`dialogOpened`, components/ui/Dialog.svelte);
 * - a second press that comes long after the first says that the change is still being sent.
 */
type Visit = {
    id?: string;
    method: string;
    url: URL | string;
    data: unknown;
    async?: boolean;
};

type Running = { key: string | null; dialog: string; since: number };

/** From here on a press that is held back is said out loud: Enter and a click, or a double click, are not. */
const STILL_SENDING_MS = 1000;

/** What makes two visits the same, or null for one that is never held back. */
function sameness(visit: Visit): string | null {
    return visit.data instanceof FormData
        ? null
        : JSON.stringify([visit.method, String(visit.url), visit.data]);
}

/** A change a person sent: not a page asked for, not a reload or poll in the background. */
const isChange = (visit: Visit): boolean =>
    !visit.async && visit.method !== 'get';

/** The id of the dialog a person is in: the last open modal one. */
const topDialog = (): string =>
    [...document.querySelectorAll('[role="dialog"][aria-modal="true"]')].at(-1)
        ?.id ?? '';

let opened: (dialog: string) => void = () => {};

/** A dialog is opened: what an earlier opening of it sent and got no answer for is given up. */
export function dialogOpened(dialog: string): void {
    opened(dialog);
}

/** Returns the function that stops watching. */
export function watchDoubleSends(
    router: Pick<typeof inertia, 'on' | 'cancelAll'>,
): () => void {
    const listen = (
        type: 'before' | 'start' | 'finish',
        handler: (visit: Visit) => boolean | void,
    ): (() => void) =>
        router.on(type, (event) =>
            handler(
                (event as unknown as CustomEvent<{ visit: Visit }>).detail
                    .visit,
            ),
        );
    const running = new Map<string, Running>();

    opened = (dialog) => {
        const left = [...running].filter(([, one]) => one.dialog === dialog);
        if (left.length === 0) {
            return;
        }
        left.forEach(([id]) => running.delete(id));
        // Not on its way any more, so no longer said to be.
        toast.dismiss('still-sending');
        router.cancelAll({ async: false, prefetch: false });
        // The server may have it already: said, not swallowed.
        toast.info(t('request.given_up'), { id: 'request-given-up' });
    };

    const stops = [
        listen('before', (visit) => {
            const key = isChange(visit) ? sameness(visit) : null;
            const first = [...running.values()].find(
                (one) => key !== null && one.key === key,
            );
            if (!first) {
                return true;
            }
            if (Date.now() - first.since >= STILL_SENDING_MS) {
                toast.info(t('request.still_sending'), {
                    id: 'still-sending',
                });
            }

            return false;
        }),
        listen('start', (visit) => {
            if (isChange(visit)) {
                running.set(visit.id ?? '', {
                    key: sameness(visit),
                    dialog: topDialog(),
                    since: Date.now(),
                });
            }
        }),
        listen('finish', (visit) => {
            if (running.delete(visit.id ?? '')) {
                toast.dismiss('still-sending');
            }
        }),
    ];

    return () => {
        opened = () => {};
        stops.forEach((stop) => stop());
    };
}
