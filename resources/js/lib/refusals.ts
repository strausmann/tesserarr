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
 *   background request, move no focus;
 * - a message that no part of the page shows goes to the shared refusal place (components/Refusals.svelte);
 * - a message the page shows is announced there if nothing else announces it.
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

/** Whether moving the focus would take a person away from a field they went on to type in. */
function typingElsewhere(origin: Element): boolean {
    const at = document.activeElement;

    return !!at && at.matches(TYPING) && !origin.contains(at);
}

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
): void {
    const messages = messagesOf(errors);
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
        !!origin && !!field && !typingElsewhere(from ?? root) && focus(field);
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
    refusals.scope = dialog?.id ?? null;
    refusals.shown = shown;
    refusals.spoken = [...spoken];

    const first = [...found.values()].find((at) => at.length > 0)?.[0];
    if (moved) {
        const own = [...found.values()]
            .flat()
            .find((element) => describes(field!, [element]));
        if (own) {
            reveal(own, 'nearest');
        }
    } else if (first) {
        reveal(first, 'nearest');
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
    clearRefusals();
    await rendered();
    present(errors, origin, before);
}

type Visit = { id?: string; async?: boolean };

/** Returns the function that stops watching. */
export function watchRefusals(router: Pick<typeof inertia, 'on'>): () => void {
    const listen = (
        type: 'start' | 'error' | 'navigate',
        handler: (event: CustomEvent) => void,
    ): (() => void) =>
        router.on(type, (event) => handler(event as unknown as CustomEvent));

    // The form or dialog the person last sent from; null for a button on the page itself.
    let origin: Element | null = null;
    let before: Before = { announced: new Set() };
    const background = new Set<string>();
    let first = true;
    let shownOn = '';

    const remember = (event: Event): void => {
        const target = event.target as Element | null;
        if (!target?.closest || target.closest('[data-confirming]')) {
            return;
        }
        origin = target.closest('form') ?? target.closest('[role="dialog"]');
    };
    document.addEventListener('submit', remember, true);
    document.addEventListener('click', remember, true);

    // Taken when the visit starts: a person may click elsewhere while it runs.
    let sentFrom: Element | null = null;

    const presentSoon = (errors: RefusalErrors, from: Element | null) => {
        const seen = before;
        shownOn = window.location.pathname;
        void rendered().then(() => present(errors, from, seen));
    };

    const stops = [
        listen('start', (event) => {
            const visit = (event.detail as { visit: Visit }).visit;
            if (visit.async) {
                background.add(visit.id ?? '');

                return;
            }
            before = snapshot();
            sentFrom = origin;
            clearRefusals();
        }),
        listen('error', (event) => {
            const { errors, visitId } = event.detail as {
                errors: RefusalErrors;
                visitId?: string;
            };
            if (!background.has(visitId ?? '')) {
                presentSoon(errors, sentFrom);
            }
        }),
        // The page the browser loaded, e.g. back from a sign-in provider, and leaving a page.
        listen('navigate', (event) => {
            const page = (
                event.detail as { page: { props: { errors?: RefusalErrors } } }
            ).page;
            if (first) {
                first = false;
                presentSoon(page.props.errors ?? {}, null);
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
