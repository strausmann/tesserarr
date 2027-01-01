// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * "New version available": the server runs another version than the one this
 * bundle was built for (after Labelyard, frontend/src/app/updates.ts).
 *
 * Every answer of the server names its version in the header
 * `X-Tesserarr-Version` (App\Http\Middleware\AddVersionHeader): Inertia
 * visits and background reloads, the session API under /api/v1/app, errors
 * included. The bundle knows its own version from the build
 * (`__TESSERARR_BUILD_VERSION__`, vite.config.ts); both come from
 * TESSERARR_VERSION. When they differ, the notice appears in the navigation
 * and as a toast. The page never reloads by itself: the user may be typing,
 * and a reload would throw that away. "Reload" reloads; "Later" closes the
 * toast for that version, remembered in localStorage for every tab of the
 * browser, and a newer version opens it again. The box in the navigation
 * stays either way.
 *
 * Inertia reloads the page on the next visit the user starts (its asset
 * version is the same TESSERARR_VERSION), but not on a background request
 * (router.reload is async). The notice covers the time in between. An open
 * tab also asks GET /api/v1/app/version every five minutes, when it becomes
 * visible again and when the browser is back online, so a tab nobody touches
 * learns it too.
 *
 * Answers arrive in any order: a request sent before a restart may be answered
 * after one that already named the new version, and it names the old one. So
 * an answer with the bundle's version does not take a waiting notice down on
 * its own; the tab asks the server again and that fresh answer decides.
 */

import { followDoor } from './door.svelte';
import { notifyRefused } from './refused-request';
import { isReplacedAnswer, notifyReplaced } from './replaced-session';
import { isThrottled, notifyThrottled, retryAfter } from './throttled';

declare const __TESSERARR_BUILD_VERSION__: string | undefined;

export const BUILD_VERSION: string =
    typeof __TESSERARR_BUILD_VERSION__ === 'string'
        ? __TESSERARR_BUILD_VERSION__
        : '0.0.0-dev';

export const VERSION_HEADER = 'x-tesserarr-version';
/** localStorage: the version whose toast was closed with "Later". */
export const DISMISSED_KEY = 'tesserarr.update.dismissed';
export const VERSION_URL = '/api/v1/app/version';
export const VERSION_CHECK_INTERVAL_MS = 5 * 60 * 1000;

export interface UpdateState {
    /** The server runs another version than this bundle. */
    waiting: boolean;
    /** The version the server reported while it differs; null otherwise. */
    version: string | null;
    /** The toast is open (it is closed by "Later" for that version). */
    toastOpen: boolean;
}

export interface UpdateDeps {
    buildVersion: string;
    reload: () => void;
    storage: () => Storage | null;
    /** The version the server names now; null when it cannot be asked. */
    probe: () => Promise<string | null>;
}

function browserStorage(): Storage | null {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

/** The request of the version check: no cookie, so it keeps no sign-in alive (the route has no session either). */
function versionRequest(): RequestInit {
    return { credentials: 'omit', headers: { Accept: 'application/json' } };
}

/** Asks the server which version runs now, without feeding the answer back into a notice. */
async function askServer(): Promise<string | null> {
    try {
        return readVersion(
            (await fetch(VERSION_URL, versionRequest())).headers,
        );
    } catch {
        return null;
    }
}

/** One tab's view of the update; `notice` below is the one the app uses. */
export class UpdateNotice {
    #server = $state<string | null>(null);
    #dismissed = $state<string | null>(null);
    /** Counts the answers that named another version; a confirmation asked before one of them is stale. */
    #differing = 0;
    #confirming = false;
    #again = false;
    readonly #deps: UpdateDeps;

    constructor(deps: Partial<UpdateDeps> = {}) {
        this.#deps = {
            buildVersion: BUILD_VERSION,
            reload: () => window.location.reload(),
            storage: browserStorage,
            probe: askServer,
            ...deps,
        };
        this.#dismissed = this.#readDismissed();
    }

    get state(): UpdateState {
        const waiting = this.#server !== null;

        return {
            waiting,
            version: this.#server,
            toastOpen: waiting && this.#dismissed !== this.#server,
        };
    }

    /**
     * A version the server named. Another one than the bundle's opens the
     * notice. The bundle's own (or none) changes nothing while no notice
     * waits; while one does, the answer may be older than the notice, so the
     * server is asked again before it goes away.
     */
    note(reported: string | null | undefined): void {
        const version = reported?.trim() ?? '';
        if (version === '') {
            return;
        }
        if (this.#saysNothing(version)) {
            return;
        }
        if (
            version !== this.#deps.buildVersion &&
            !this.#namesTheRelease(version)
        ) {
            this.#differing++;
            this.#server = version;

            return;
        }
        if (this.#server !== null) {
            void this.#confirm();
        }
    }

    /** One question at a time; an answer that arrives meanwhile asks once more afterwards. */
    async #confirm(): Promise<void> {
        if (this.#confirming) {
            this.#again = true;

            return;
        }
        this.#confirming = true;
        do {
            this.#again = false;
            const asked = this.#differing;
            const version = (await this.#deps.probe())?.trim() ?? '';
            if (this.#saysNothing(version)) {
                continue;
            }
            if (
                version !== this.#deps.buildVersion &&
                !this.#namesTheRelease(version)
            ) {
                this.note(version);
            } else if (asked === this.#differing) {
                this.#server = null;
            }
        } while (this.#again && this.#server !== null);
        this.#confirming = false;
    }

    /**
     * Whether `version` is the bundle's release named without the commit. A
     * caller who is not signed in is told no commit
     * (App\Http\Middleware\AddVersionHeader), so it is the answer of the
     * version check, which sends no cookie.
     */
    #namesTheRelease(version: string): boolean {
        return (
            !version.includes('+') &&
            this.#deps.buildVersion.includes('+') &&
            version === displayVersion(this.#deps.buildVersion)
        );
    }

    /**
     * Such an answer cannot tell two builds of one release apart: it changes
     * nothing, unless the notice that waits is for another release (a roll
     * back to this one).
     */
    #saysNothing(version: string): boolean {
        return (
            this.#namesTheRelease(version) &&
            (this.#server === null || displayVersion(this.#server) === version)
        );
    }

    /** "Later": close the toast for the version that waits, in every tab. */
    dismiss(): void {
        if (this.#server === null) {
            return;
        }
        this.#dismissed = this.#server;
        try {
            this.#deps.storage()?.setItem(DISMISSED_KEY, this.#server);
        } catch {
            // Blocked storage: "Later" holds for this tab only.
        }
    }

    /** Another tab closed the toast (the `storage` event). */
    syncDismissed(): void {
        this.#dismissed = this.#readDismissed();
    }

    /** "Reload": only when the user asks for it. */
    reload(): void {
        this.#deps.reload();
    }

    #readDismissed(): string | null {
        try {
            return this.#deps.storage()?.getItem(DISMISSED_KEY) ?? null;
        } catch {
            return null;
        }
    }
}

export const notice = new UpdateNotice();

export function noteServerVersion(reported: string | null): void {
    notice.note(reported);
}

export function updateState(): UpdateState {
    return notice.state;
}

export function dismissForVersion(): void {
    notice.dismiss();
}

/**
 * The version to show for a build: without the `+<commit>` a published image
 * adds (two builds under the rolling tag `dev` differ by it, but "dev" is
 * what the user knows).
 */
export function displayVersion(build: string | null): string {
    return (build ?? '').split('+')[0];
}

type HeaderBag = Headers | Record<string, string | undefined> | undefined;

/** The version an answer names (fetch `Headers` or Inertia's lower-case record). */
export function readVersion(headers: HeaderBag): string | null {
    if (!headers) {
        return null;
    }
    if (typeof (headers as Headers).get === 'function') {
        return (headers as Headers).get(VERSION_HEADER);
    }
    const record = headers as Record<string, string | undefined>;

    return record[VERSION_HEADER] ?? null;
}

/** The part of Inertia's `http` the watch hooks into. */
export interface InertiaHttp {
    onResponse: (
        handler: <R extends { headers: Record<string, string> }>(
            response: R,
        ) => R,
    ) => () => void;
    onError: (handler: (error: unknown) => void) => () => void;
}

/**
 * Reads the version from every Inertia answer: visits, `router.reload`
 * and the 409 of an outdated background reload (an error for Inertia).
 */
export function watchInertia(
    http: InertiaHttp,
    target: UpdateNotice = notice,
): () => void {
    const offResponse = http.onResponse((response) => {
        target.note(readVersion(response.headers));

        return response;
    });
    const offError = http.onError((error) => {
        const response = (
            error as { response?: { headers?: Record<string, string> } }
        )?.response;
        target.note(readVersion(response?.headers));
    });

    return () => {
        offResponse();
        offError();
    };
}

/**
 * `fetch` for the session API that reads the version of every answer, errors included, and tells a 429 (the
 * rate limit) from a fault (lib/throttled.ts). The answer goes on to the caller unchanged.
 */
export async function appFetch(
    input: RequestInfo | URL,
    init?: RequestInit,
    target: UpdateNotice = notice,
    /** False where the caller shows the message in a place of its own (see lib/throttled.ts). */
    notify: boolean = true,
): Promise<Response> {
    const response = await fetch(input, init);
    target.note(readVersion(response.headers));
    await followDoor(response);
    // Said whatever `notify` is: no flow has words of its own for it.
    await notifyRefused(response);
    if (notify && isThrottled(response.status)) {
        notifyThrottled(retryAfter(response.headers));
    }
    // Something somebody did, refused twice (lib/replaced-session.ts); a read stays quiet.
    if (
        notify &&
        (init?.method ?? 'GET') !== 'GET' &&
        isReplacedAnswer(response)
    ) {
        notifyReplaced();
    }

    return response;
}

/** Asks the server for its version once; an unreachable server changes nothing. */
export async function checkVersion(
    target: UpdateNotice = notice,
): Promise<void> {
    try {
        await appFetch(VERSION_URL, versionRequest(), target);
    } catch {
        // Offline or the server restarts: ask again later.
    }
}

/**
 * Asks every five minutes, when the tab becomes visible and when the browser
 * is online again; follows "Later" of other tabs. Returns the stop function.
 */
export function startVersionChecks(
    target: UpdateNotice = notice,
    interval: number = VERSION_CHECK_INTERVAL_MS,
): () => void {
    const check = () => void checkVersion(target);
    const onVisible = () => {
        if (document.visibilityState === 'visible') {
            check();
        }
    };
    const onStorage = (event: StorageEvent) => {
        if (event.key === DISMISSED_KEY || event.key === null) {
            target.syncDismissed();
        }
    };
    const timer = setInterval(check, interval);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('online', check);
    window.addEventListener('storage', onStorage);

    return () => {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
        window.removeEventListener('online', check);
        window.removeEventListener('storage', onStorage);
    };
}
