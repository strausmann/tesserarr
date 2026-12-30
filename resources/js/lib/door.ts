// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The door (App\Mfa\EnsureMfaSatisfied) on a page that is already open: the
 * session API answers 403 `mfa_required` once the account owes its second
 * factor (one was set up elsewhere, or after an update). An Inertia visit is
 * redirected by the server; a request through `appFetch` is not, so the page
 * is sent to the way to the factor here, for every caller.
 */
export const door = {
    path: (): string => window.location.pathname,
    open: (path: string): void => window.location.assign(path),
};

/** Pages that are the way to the factor, or hold the proof of a link in memory: never left from here. */
const STAY = /^\/(mfa\/|invite|email\/confirm)/;

export async function followDoor(response: Response): Promise<void> {
    if (response.status !== 403 || STAY.test(door.path())) {
        return;
    }
    let body: { error?: unknown; next?: unknown } | null;
    try {
        body = (await response.clone().json()) as typeof body;
    } catch {
        return;
    }
    if (
        body?.error === 'mfa_required' &&
        (body.next === 'challenge' || body.next === 'enroll')
    ) {
        door.open(`/mfa/${body.next}`);
    }
}
