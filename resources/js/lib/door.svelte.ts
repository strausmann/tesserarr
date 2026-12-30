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

/** The page the dialog was opened on: a request in the background opens it once per page, not again. */
let openedOn: string | null = null;

/** What a page without the dialog does instead (the redeem page shows the choice itself). */
const elsewhere = new Set<(next: Step) => void>();

export function onStay(listener: (next: Step) => void): () => void {
    elsewhere.add(listener);

    return () => void elsewhere.delete(listener);
}

export function closeDoor(): void {
    door.next = null;
}

/** For the tests. */
export function resetDoor(): void {
    door.next = null;
    openedOn = null;
}

type Refusal = { next: Step; background: boolean };

function refusalOf(body: unknown): Refusal | null {
    let data = body;
    if (typeof data === 'string') {
        try {
            data = JSON.parse(data) as unknown;
        } catch {
            return null;
        }
    }
    const { error, next, background } = (data ?? {}) as {
        error?: unknown;
        next?: unknown;
        background?: unknown;
    };

    return error === 'mfa_required' &&
        (next === 'challenge' || next === 'enroll')
        ? { next, background: background === true }
        : null;
}

/** What somebody pressed asks every time; a request in the background only once per page. */
function ask({ next, background }: Refusal): void {
    const path = doorPage.path();
    if (STAY.test(path)) {
        elsewhere.forEach((listener) => listener(next));

        return;
    }
    if (background && openedOn === path) {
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
    const refusal = refusalOf(body);
    if (refusal !== null) {
        ask(refusal);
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
        const refusal =
            response?.status === 403 ? refusalOf(response.data) : null;
        if (refusal !== null) {
            event.preventDefault();
            ask(refusal);
        }
    });
}
