// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { router as inertia } from '@inertiajs/svelte';
import { tick } from 'svelte';
import { clearRefusals, refusals } from './refusals.svelte';
import { readViewport, scrollToReveal } from './viewport';

/**
 * One place for every refusal of the server (CONTRIBUTING.md, "Web UI: refusals"), so that no page has to remember:
 *
 * - the first refused field (`aria-invalid="true"`, its message tied with `aria-describedby`) of the form or dialog
 *   the request came from gets the focus and is scrolled into sight; an action without a form or a dialog, and a
 *   background request, move no focus, and neither does an answer for a person who has put the focus elsewhere;
 * - an answer for a page the person has left since is dropped;
 * - a message that no part of the page shows goes to the shared refusal place (components/Refusals.svelte);
 * - a message the page shows is announced there if nothing else announces it;
 * - a background request (every reload and poll is one) leaves the messages of the fields alone, and of its own errors
 *   only those that did not stand already are shown.
 *
 * "Shown" is read from the page itself: a visible element carries the message text, or one carries
 * `data-refusal="<key>"` (for a page that words the message itself, from a code). A new page that shows nothing is
 * therefore never silent. In an open dialog only what is in the dialog counts.
 *
 * Inertia visits and forms are handled by `watchRefusals` (app.ts); a request that answers in JSON calls
 * `showRefusal` itself.
 */

/** Keys whose message already has its own notice (a toast, bootstrap/app.php). */
const TOASTED = new Set(['busy']);

const ANNOUNCING =
    '[role="alert"], [role="status"], [aria-live]:not([aria-live="off"])';

const TYPING =
    'input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]), textarea, select';

export type RefusalErrors = Record<string, unknown>;

/** The messages by text: a key may repeat the message of another (`confirmation` and `email`). */
function messagesOf(errors: RefusalErrors): Map<string, string[]> {
    const found = new Map<string, string[]>();
    const add = (key: string, value: unknown): void => {
        if (typeof value === 'string' && value !== '') {
            if (!TOASTED.has(key)) {
                found.set(value, [...(found.get(value) ?? []), key]);
            }
        } else if (typeof value === 'object' && value !== null) {
            for (const [inner, deeper] of Object.entries(value)) {
                add(inner, deeper);
            }
        }
    };
    for (const [key, value] of Object.entries(errors)) {
        add(key, value);
    }

    return found;
}

const normalised = (text: string | null): string =>
    (text ?? '').replace(/\s+/g, ' ').trim();

function visible(element: Element): boolean {
    if (element.closest('[hidden], .sr-only, [data-refusals]')) {
        return false;
    }

    return (
        (
            element as Element & {
                checkVisibility?: (options: object) => boolean;
            }
        ).checkVisibility?.({ visibilityProperty: true }) ?? true
    );
}

/** The innermost visible elements of `root` that carry the message. */
function carriers(root: Element, message: string, keys: string[]): Element[] {
    const marked = keys.flatMap((key) => [
        ...root.querySelectorAll(`[data-refusal~="${CSS.escape(key)}"]`),
    ]);
    const wanted = normalised(message);
    const written = [...root.querySelectorAll('*')].filter(
        (element) =>
            normalised(element.textContent).includes(wanted) &&
            ![...element.children].some((child) =>
                normalised(child.textContent).includes(wanted),
            ),
    );

    return [...marked, ...written].filter(visible);
}

/** The dialog a person is in: the last open modal one. */
function openDialog(): HTMLElement | null {
    const open = [
        ...document.querySelectorAll<HTMLElement>(
            '[role="dialog"][aria-modal="true"]',
        ),
    ].filter(visible);

    return open.at(-1) ?? null;
}

function describers(field: Element): string[] {
    return (field.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter(Boolean);
}

/** Whether `field` is described by one of `elements` (or by an element around one of them). */
function describes(field: Element, elements: Element[]): boolean {
    return describers(field).some((id) => {
        const description = document.getElementById(id);

        return elements.some((element) => description?.contains(element));
    });
}

function reveal(element: Element, block: 'center' | 'nearest'): void {
    element.scrollIntoView?.({ block });
    if (element.closest('[role="dialog"]')) {
        return;
    }
    // The on-screen keyboard of iOS covers the page without shrinking it.
    const box = element.getBoundingClientRect();
    const by = box.height > 0 ? scrollToReveal(box, readViewport()) : 0;
    if (by !== 0) {
        window.scrollBy?.(0, by);
    }
}

/** What takes the focus for a refused field: itself, or for a group of choices its chosen one. */
function focusable(field: HTMLElement): HTMLElement {
    // Two searches: a list of selectors would take whichever comes first in the group, not the chosen one.
    return field.matches('input, select, textarea, button, [tabindex]')
        ? field
        : (field.querySelector<HTMLElement>('[tabindex="0"]') ??
              field.querySelector<HTMLElement>('input, button') ??
              field);
}

/** Whether the field took the focus: a disabled one does not, and its message is then read out from here. */
function focus(field: HTMLElement): boolean {
    const target = focusable(field);
    // A field that has the focus already reads its message again only when it is entered again.
    if (document.activeElement === target) {
        target.blur();
    }
    target.focus({ preventScroll: true });

    return document.activeElement === target;
}

/**
 * What a person sent with: where they were, what had the focus and what they pressed. Kept per form and dialog, and
 * for the last send.
 */
type Send = {
    order: number;
    path: string;
    held: Element | null;
    pressed: Element | null;
};

const PRESSABLE = 'button, [type="submit"], [role="button"]';
const sends = new WeakMap<Element, Send>();
let sendCount = 0;

/** The later of the sends of the form and of the dialog around it: a dialog's buttons may stand outside its form. */
function sendOf(origin: Element | null): Send | null {
    const dialog = origin?.closest('[role="dialog"]') ?? null;

    return (
        [origin, dialog]
            .map((at) => (at ? sends.get(at) : undefined))
            .filter((send): send is Send => !!send)
            .sort((a, b) => b.order - a.order)[0] ?? null
    );
}

/** Whether moving the focus would take it from where a person has put it since they sent. */
function movedElsewhere(origin: Element, send: Send | null): boolean {
    const at = document.activeElement;
    if (!at || at === document.body) {
        return false;
    }
    if (!send) {
        return at.matches(TYPING) && !origin.contains(at);
    }

    // A dialog takes the focus itself when what had it is disabled for the while.
    return (
        at !== send.held &&
        at !== send.pressed &&
        !at.matches('[role="dialog"]')
    );
}

/** Where the last presented answer came from, for the way back from the shared place. */
let answered: { origin: Element | null; send: Send | null } = {
    origin: null,
    send: null,
};

type Before = { announced: Set<string> };

/** The texts that stood in a live region already: they are not read out again when they stay. */
function snapshot(): Before {
    return {
        announced: new Set(
            [...document.querySelectorAll(ANNOUNCING)]
                .filter((region) => !region.closest('[data-refusals]'))
                .map((region) => normalised(region.textContent))
                .filter(Boolean),
        ),
    };
}

function present(
    errors: RefusalErrors,
    origin: Element | null,
    before: Before,
    send: Send | null,
    background = false,
    standing: ReadonlySet<string> = new Set(),
): void {
    const messages = messagesOf(errors);
    for (const message of standing) {
        messages.delete(message);
    }
    if (messages.size === 0) {
        return;
    }
    const dialog = openDialog();
    const root = dialog ?? document.body;
    const from = origin?.isConnected && root.contains(origin) ? origin : null;

    const found = new Map(
        [...messages].map(([message, keys]) => [
            message,
            carriers(root, message, keys),
        ]),
    );
    const invalid = [
        ...root.querySelectorAll<HTMLElement>('[aria-invalid="true"]'),
    ].filter(visible);
    // Only a field of the form or dialog that was sent; any refused one where the page has drawn that anew.
    const candidates = origin?.isConnected
        ? invalid.filter((one) => from?.contains(one))
        : invalid;
    const field =
        candidates.find((one) =>
            [...found.values()].some((at) => describes(one, at)),
        ) ??
        (from ? candidates[0] : undefined) ??
        null;
    const moved =
        !!origin &&
        !!field &&
        !movedElsewhere(from ?? root, send) &&
        focus(field);
    if (moved) {
        reveal(field!, 'center');
    }

    const shown: string[] = [];
    const spoken = new Set<string>();
    for (const [message, elements] of found) {
        if (elements.length === 0) {
            shown.push(message);

            continue;
        }
        const announced = elements.some((element) => {
            const region = element.closest(ANNOUNCING);

            return (
                (region &&
                    !before.announced.has(normalised(region.textContent))) ||
                // The focused field reads its own description; the other refused fields are not entered.
                (moved && describes(field!, [element]))
            );
        });
        if (!announced) {
            // A message the page words itself (data-refusal) is read out in the page's words, not as the code.
            const words = normalised(elements[0]!.textContent);
            spoken.add(words.includes(normalised(message)) ? message : words);
        }
    }
    const scope = dialog?.id ?? null;
    // Nobody sent a background request: what is on show stays.
    const kept = background && refusals.scope === scope ? refusals.shown : [];
    refusals.scope = scope;
    refusals.shown = [...new Set([...kept, ...shown])];
    refusals.spoken = [...spoken];
    if (!background) {
        answered = { origin, send };
    }

    const first = [...found.values()].find((at) => at.length > 0)?.[0];
    if (moved) {
        const own = [...found.values()]
            .flat()
            .find((element) => describes(field!, [element]));
        if (own) {
            reveal(own, 'nearest');
            // On a short screen both do not fit: what has the focus stays in sight, clear of the bar at the top.
            reveal(focusable(field!), 'nearest');
        }
    } else if (first && !(background && isTyping())) {
        reveal(first, 'nearest');
    }
}

function isTyping(): boolean {
    return !!document.activeElement?.matches(TYPING);
}

/**
 * The way back from the shared place, whose dismiss button goes with its messages: the refused field of what was sent,
 * else what sent it, else the dialog (which hears Escape), else the heading of the page.
 */
export function dismissRefusals(place: Element): void {
    const dialog = place.closest<HTMLElement>('[role="dialog"]');
    const root = dialog ?? document.body;
    const { origin, send } = answered;
    const from = origin && root.contains(origin) ? origin : null;
    const candidates = [
        from?.querySelector('[aria-invalid="true"]'),
        send?.pressed,
        send?.held,
        from?.querySelector(
            'input:not([type=hidden]), select, textarea, button',
        ),
        dialog,
        root.querySelector('main h1'),
        root.querySelector('main'),
    ];
    clearRefusals();
    for (const candidate of candidates) {
        if (
            !(candidate instanceof HTMLElement) ||
            candidate === document.body ||
            !root.contains(candidate) ||
            !visible(candidate)
        ) {
            continue;
        }
        if (candidate !== dialog && candidate.matches('main, h1')) {
            candidate.tabIndex = -1;
        }
        if (focus(candidate)) {
            return;
        }
    }
}

/** Waits until the page shows the answer: after the callbacks of the request, and Svelte's update. */
async function rendered(): Promise<void> {
    await new Promise((resolve) => setTimeout(resolve, 0));
    await tick();
}

/**
 * For a request that does not go through Inertia (a JSON answer): call after the page has the messages in its state,
 * with the form or dialog the person sent from.
 */
export async function showRefusal(
    errors: RefusalErrors,
    origin: Element | null,
): Promise<void> {
    const before = snapshot();
    const send = sendOf(origin);
    // The person went on to another page, where this answer has no meaning and what is on show stays. A dialog closed
    // on the same page is answered in the shared place.
    const left = (): boolean =>
        !!send &&
        !origin?.isConnected &&
        send.path !== window.location.pathname;
    if (left()) {
        return;
    }
    clearRefusals();
    await rendered();
    // The page may be left while the answer is being drawn.
    if (!left()) {
        present(errors, origin, before, send);
    }
}

type Visit = { id?: string; async?: boolean; preserveErrors?: boolean };

type PageErrors = { props: { errors?: RefusalErrors } };

/** Returns the function that stops watching. */
export function watchRefusals(router: Pick<typeof inertia, 'on'>): () => void {
    const listen = (
        type:
            | 'before'
            | 'start'
            | 'error'
            | 'finish'
            | 'navigate'
            | 'beforeUpdate',
        handler: (event: CustomEvent) => void,
    ): (() => void) =>
        router.on(type, (event) => handler(event as unknown as CustomEvent));

    // The form or dialog the person last sent from; null for a button on the page itself.
    let origin: Element | null = null;
    let lastSend: Send | null = null;
    let before: Before = { announced: new Set() };
    const background = new Map<string, { before: Before; path: string }>();
    let first = true;
    let shownOn = '';
    // The messages of the page on show, and of the one before it: what a background answer only carries along.
    let onPage = new Set<string>();
    let stood = new Set<string>();
    const note = (errors: RefusalErrors = {}): void => {
        stood = onPage;
        onPage = new Set(messagesOf(errors).keys());
    };

    const remember = (event: Event): void => {
        const target = event.target as Element | null;
        if (!target?.closest) {
            return;
        }
        const pressed =
            event.type === 'submit'
                ? ((event as SubmitEvent).submitter ?? null)
                : target.closest(PRESSABLE);
        const confirming = !!target.closest('[data-confirming]');
        if (event.type === 'submit' || pressed) {
            const send: Send = {
                order: ++sendCount,
                path: window.location.pathname,
                held: document.activeElement,
                pressed,
            };
            for (const at of [
                target.closest('form'),
                target.closest('[role="dialog"]'),
            ]) {
                if (at) {
                    sends.set(at, send);
                }
            }
            if (!confirming) {
                lastSend = send;
            }
        }
        if (!confirming) {
            origin =
                target.closest('form') ?? target.closest('[role="dialog"]');
        }
    };
    document.addEventListener('submit', remember, true);
    document.addEventListener('click', remember, true);

    // Taken when the visit starts: a person may click elsewhere while it runs.
    let sentFrom: Element | null = null;
    let sentWith: Send | null = null;

    const presentSoon = (
        errors: RefusalErrors,
        from: Element | null,
        send: Send | null,
        seen: Before,
        quiet = false,
    ) => {
        shownOn = window.location.pathname;
        const carried = quiet ? stood : undefined;
        void rendered().then(() =>
            present(errors, from, seen, send, quiet, carried),
        );
    };

    const stops = [
        // A reload or poll is nobody's form: it keeps the messages the fields stand with (Inertia would drop them).
        listen('before', (event) => {
            const visit = (event.detail as { visit: Visit }).visit;
            if (visit.async) {
                visit.preserveErrors = true;
            }
        }),
        listen('beforeUpdate', (event) =>
            note((event.detail as { page: PageErrors }).page.props.errors),
        ),
        listen('finish', (event) => {
            background.delete(
                (event.detail as { visit: Visit }).visit.id ?? '',
            );
        }),
        listen('start', (event) => {
            const visit = (event.detail as { visit: Visit }).visit;
            if (visit.async) {
                background.set(visit.id ?? '', {
                    before: snapshot(),
                    path: window.location.pathname,
                });

                return;
            }
            before = snapshot();
            sentFrom = origin;
            sentWith = lastSend;
            clearRefusals();
        }),
        listen('error', (event) => {
            const { errors, visitId } = event.detail as {
                errors: RefusalErrors;
                visitId?: string;
            };
            const quiet = background.get(visitId ?? '');
            if (!quiet) {
                presentSoon(errors, sentFrom, sentWith, before);
            } else if (quiet.path === window.location.pathname) {
                presentSoon(errors, null, null, quiet.before, true);
            }
        }),
        // The page the browser loaded, e.g. back from a sign-in provider, and leaving a page.
        listen('navigate', (event) => {
            const page = (event.detail as { page: PageErrors }).page;
            if (first) {
                first = false;
                note(page.props.errors);
                presentSoon(page.props.errors ?? {}, null, null, before);
            } else if (window.location.pathname !== shownOn) {
                clearRefusals();
            }
        }),
    ];

    return () => {
        stops.forEach((stop) => stop());
        document.removeEventListener('submit', remember, true);
        document.removeEventListener('click', remember, true);
    };
}
