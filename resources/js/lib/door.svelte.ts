// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The door (App\Mfa\EnsureMfaSatisfied) on a page that is already open: once
 * the account owes its second factor (one was set up elsewhere, or after an
 * update), the server answers 403 `mfa_required` to the session API and to the
 * forms and background reloads of Inertia. The page is never left by itself:
 * a dialog (components/DoorDialog.svelte) says what is missing, what was typed
 * stays, and "Continue" loads the same page anew, which leads to the factor
 * and back.
 */
export type Step = 'challenge' | 'enroll';

/** `next`: what the dialog asks for, null while it is closed. */
export const door = $state<{ next: Step | null }>({ next: null });

export const doorPage = { path: (): string => window.location.pathname };

/** Pages that are the way to the factor, or hold the proof of a link in memory: no dialog there. */
const STAY = /^\/(mfa\/|invite|email\/confirm)/;

/** The page the dialog was opened on: once per page, so requests in the background do not open it again. */
let openedOn: string | null = null;

export function closeDoor(): void {
    door.next = null;
}

/** For the tests. */
export function resetDoor(): void {
    door.next = null;
    openedOn = null;
}

function stepOf(body: unknown): Step | null {
    let data = body;
    if (typeof data === 'string') {
        try {
            data = JSON.parse(data) as unknown;
        } catch {
            return null;
        }
    }
    const { error, next } = (data ?? {}) as {
        error?: unknown;
        next?: unknown;
    };

    return error === 'mfa_required' &&
        (next === 'challenge' || next === 'enroll')
        ? next
        : null;
}

function ask(next: Step): void {
    const path = doorPage.path();
    if (STAY.test(path) || openedOn === path) {
        return;
    }
    openedOn = path;
    door.next = next;
}

/** An answer of the session API (appFetch); the caller still gets it unread. */
export async function followDoor(response: Response): Promise<void> {
    if (response.status !== 403) {
        return;
    }
    let body = '';
    try {
        body = await response.clone().text();
    } catch {
        return;
    }
    const next = stepOf(body);
    if (next !== null) {
        ask(next);
    }
}

/** The part of Inertia's `router` that `watchDoor` uses. */
export interface DoorSource {
    on: (
        event: 'httpException',
        handler: (
            event: CustomEvent<{
                response: { status?: number; data?: unknown };
            }>,
        ) => void,
    ) => () => void;
}

/** The same for a form or reload of Inertia, whose error window stays closed. */
export function watchDoor(router: DoorSource): () => void {
    return router.on('httpException', (event) => {
        const response = event.detail?.response;
        const next = response?.status === 403 ? stepOf(response.data) : null;
        if (next !== null) {
            event.preventDefault();
            ask(next);
        }
    });
}
