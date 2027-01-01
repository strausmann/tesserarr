// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Forms disable their button while the request runs, and a browser takes the
 * focus from a disabled button: after a refusal the keyboard is at the top of
 * the page again. This gives the focus back when the button can be used
 * again, unless the person, or the page, moved it somewhere else meanwhile.
 * One place for every form (app.ts), so that none has to remember it.
 *
 * Returns the way to stop it.
 */
export function keepFocus(root: Document): () => void {
    let last: HTMLElement | null = null;
    const focused = (event: FocusEvent): void => {
        last = event.target as HTMLElement;
    };
    const elsewhere = (event: Event): void => {
        // A press on an icon or a text inside the remembered button is a press on it.
        if (!last?.contains(event.target as Node)) {
            last = null;
        }
    };
    const observer = new MutationObserver((changes) => {
        const nowhere =
            root.activeElement === null || root.activeElement === root.body;
        if (
            last &&
            nowhere &&
            changes.some((change) => change.target === last) &&
            !(last as HTMLButtonElement).disabled
        ) {
            last.focus({ preventScroll: true });
        }
    });
    root.addEventListener('focusin', focused);
    root.addEventListener('pointerdown', elsewhere, true);
    observer.observe(root, {
        subtree: true,
        attributes: true,
        attributeFilter: ['disabled'],
    });

    return () => {
        root.removeEventListener('focusin', focused);
        root.removeEventListener('pointerdown', elsewhere, true);
        observer.disconnect();
    };
}
