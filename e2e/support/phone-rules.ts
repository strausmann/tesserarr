// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

// The phone rules of the UI gate (issue #282, issue #15). They run on every view at the width of a phone, in a
// browser with touch emulation, and they measure what a person would see and touch:
//   - no page and no table scrolls sideways;
//   - no word is broken in the middle when it would fit on a line of its own;
//   - every input, select and text area has a font of 16 px or more (iOS zooms into smaller ones);
//   - every touch target is 44 px each way (a link inside running text is the one exception);
//   - no translation key is shown instead of its text;
//   - a dialog has space between its frame and its content (checked where dialogs open, e2e/keyboard.spec.ts).
// Each rule has a page built to fail it (e2e/fixtures/phone-*.html, e2e/ui-gate.spec.ts), so a rule that stops
// measuring is noticed.

/** The widest screen the phone rules apply to. */
export const PHONE_MAX_WIDTH = 430;

/** The smallest touch target in px, each way (WCAG 2.5.5 and the platform guidelines). */
export const TOUCH_TARGET = 44;

/** The smallest font of an input in px: below it iOS Safari zooms into the page when the field gets the focus. */
export const INPUT_FONT = 16;

/** The space in px a dialog keeps between its frame and what it shows. */
export const DIALOG_INSET = 12;

/** The keys of the translation file: a key on the screen is an untranslated text. */
export const translationKeys: string[] = Object.keys(
    JSON.parse(
        readFileSync(
            fileURLToPath(new URL('../../lang/en.json', import.meta.url)),
            'utf8',
        ),
    ) as Record<string, string>,
);

export type PhoneFindings = {
    touch: boolean;
    /** The page itself scrolls sideways (the document is wider than the window), with the boxes that reach out. */
    page: string[];
    inner: string[];
    /** Text squeezed into a column of a few characters. */
    crushed: string[];
    /** Text that a box cuts off (overflow hidden or clipped) without a way to read it. */
    clipped: string[];
    broken: string[];
    inputs: string[];
    targets: string[];
    keys: string[];
};

/** Measures the page against the phone rules; a finding is a short description of one element or word. */
export async function measurePhone(
    page: Page,
    keys: string[] = translationKeys,
): Promise<PhoneFindings> {
    return page.evaluate(
        ({ keys, target, inputFont }) => {
            const describe = (el: Element): string => {
                const name = (
                    el.getAttribute('aria-label') ??
                    el.getAttribute('title') ??
                    el.textContent ??
                    ''
                )
                    .replace(/\s+/g, ' ')
                    .trim()
                    .slice(0, 40);

                return `${el.tagName.toLowerCase()} "${name}"`;
            };
            const visible = (el: Element): boolean => {
                const style = getComputedStyle(el);

                return (
                    style.visibility !== 'hidden' &&
                    style.display !== 'none' &&
                    el.getClientRects().length > 0
                );
            };
            // sr-only text and the skip link at rest: a box of a pixel, clipped away.
            const hiddenAway = (el: Element): boolean => {
                const box = el.getBoundingClientRect();

                return box.width <= 1 || box.height <= 1;
            };

            // 0. The page itself does not scroll sideways: no box reaches beyond the window. The finding names the
            // innermost boxes that reach out (a select that grows with its longest option, a name without a break).
            const page: string[] = [];
            const windowWidth = document.documentElement.clientWidth;
            if (document.documentElement.scrollWidth > windowWidth + 1) {
                const cutAbove = (el: Element): boolean => {
                    for (
                        let p = el.parentElement;
                        p && p !== document.body;
                        p = p.parentElement
                    ) {
                        if (getComputedStyle(p).overflowX !== 'visible') {
                            return true;
                        }
                    }

                    return false;
                };
                const reaching = [
                    ...document.body.querySelectorAll<HTMLElement>('*'),
                ].filter(
                    (el) =>
                        visible(el) &&
                        !hiddenAway(el) &&
                        el.getBoundingClientRect().right > windowWidth + 1 &&
                        !cutAbove(el),
                );
                const innermost = reaching.filter(
                    (el) =>
                        !reaching.some(
                            (other) => el !== other && el.contains(other),
                        ),
                );
                page.push(
                    `the page scrolls sideways: ${document.documentElement.scrollWidth}px of ${windowWidth}px`,
                    ...innermost
                        .slice(0, 5)
                        .map(
                            (el) =>
                                `${describe(el)} reaches ${Math.round(el.getBoundingClientRect().right)}px`,
                        ),
                );
            }

            // 1. No table, list or other box scrolls sideways inside the page.
            const inner: string[] = [];
            for (const el of document.querySelectorAll<HTMLElement>('*')) {
                const style = getComputedStyle(el);
                if (
                    ['auto', 'scroll'].includes(style.overflowX) &&
                    el.scrollWidth > el.clientWidth + 1 &&
                    visible(el)
                ) {
                    inner.push(
                        `${describe(el)} scrolls sideways (${el.scrollWidth}px of ${el.clientWidth}px)`,
                    );
                }
            }

            // 1b. A box that cuts its content off (overflow hidden or clipped) hides what a person should read.
            // Sideways (overflow-x), downwards (max-height with overflow, a line clamp) and by shape (clip-path).
            const clipped: string[] = [];
            for (const el of document.querySelectorAll<HTMLElement>('body *')) {
                const style = getComputedStyle(el);
                if (
                    !visible(el) ||
                    hiddenAway(el) ||
                    (el.textContent ?? '').trim() === ''
                ) {
                    continue;
                }
                const cutting = (axis: string) =>
                    ['hidden', 'clip'].includes(axis);
                const clamp = style.getPropertyValue('-webkit-line-clamp');
                const clamped = clamp !== '' && clamp !== 'none';
                if (
                    cutting(style.overflowX) &&
                    el.scrollWidth > el.clientWidth + 1
                ) {
                    clipped.push(
                        `${describe(el)} cuts off ${el.scrollWidth - el.clientWidth}px of its content`,
                    );
                } else if (
                    (cutting(style.overflowY) || clamped) &&
                    el.scrollHeight > el.clientHeight + 1 &&
                    // A box that is meant to be closed (a folded block, a menu that slides in) has no height to cut.
                    el.clientHeight > 0
                ) {
                    clipped.push(
                        `${describe(el)} cuts off ${el.scrollHeight - el.clientHeight}px of its content at the bottom`,
                    );
                } else if (style.clipPath !== 'none') {
                    clipped.push(
                        `${describe(el)} is cut to a shape (clip-path)`,
                    );
                }
            }

            // 2. No word is broken in the middle although it would have fitted on a line.
            const broken: string[] = [];
            const crushed: string[] = [];
            const walker = document.createTreeWalker(
                document.body,
                NodeFilter.SHOW_TEXT,
            );
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                const text = node.textContent ?? '';
                const host = node.parentElement;
                if (
                    !host ||
                    !text.trim() ||
                    ['SCRIPT', 'STYLE', 'NOSCRIPT'].includes(host.tagName) ||
                    !visible(host)
                ) {
                    continue;
                }
                let block: HTMLElement | null = host;
                while (block && getComputedStyle(block).display === 'inline') {
                    block = block.parentElement;
                }
                const room = block
                    ? block.clientWidth -
                      parseFloat(getComputedStyle(block).paddingLeft) -
                      parseFloat(getComputedStyle(block).paddingRight)
                    : 0;
                // A column too narrow for a text cannot show it ("erreic / hbar"): the value is there and nobody can
                // read it. Measured by what happens to the text, not by a width: a text of 16 characters or more that
                // runs over three lines or more with fewer than 12 characters on a line is squeezed, at 44 px as well
                // as at 80 px. Text for the screen reader only (a box of a pixel) is not a column nobody can read.
                const trimmed = text.trim();
                if (
                    block &&
                    trimmed.length >= 16 &&
                    block.getBoundingClientRect().height > 2
                ) {
                    const whole = document.createRange();
                    whole.selectNodeContents(node);
                    const rows = new Set(
                        [...whole.getClientRects()]
                            .filter((r) => r.width > 0)
                            .map((r) => Math.round(r.top)),
                    );
                    // How many characters of this very text and font the column holds: its width over the width one
                    // character of this text takes. A long word that cannot share a line makes lines short in a
                    // column that is wide enough ("Passkey-Nutzerkennung" in 166 px), and that is not a squeezed one.
                    const natural = [...whole.getClientRects()].reduce(
                        (sum, r) => sum + r.width,
                        0,
                    );
                    const capacity = room / (natural / trimmed.length);
                    if (rows.size >= 3 && capacity < 11) {
                        const note = `"${trimmed.slice(0, 30)}" in ${describe(block)} is squeezed into ${rows.size} lines of about ${Math.round(trimmed.length / rows.size)} characters (a column of ${Math.round(room)}px)`;
                        if (!crushed.includes(note)) {
                            crushed.push(note);
                        }
                    }
                }
                // A word is a run of letters and digits: a browser may break a line at a hyphen, a slash, a bar, an
                // equals sign and so on, and a break there is no break in the middle of a word ("Token-Seite.").
                // A whole token (up to a space) that is longer than the line has to be broken somewhere: nothing in it
                // is a defect.
                const widthOf = (from: number, to: number): number => {
                    const whole = document.createRange();
                    whole.setStart(node, from);
                    whole.setEnd(node, to);

                    return [...whole.getClientRects()].reduce(
                        (sum, r) => sum + r.width,
                        0,
                    );
                };
                for (const word of text.matchAll(/[\p{L}\p{N}]+/gu)) {
                    const token = [...text.matchAll(/\S+/g)].find(
                        (t) =>
                            (t.index ?? 0) <= (word.index ?? 0) &&
                            (t.index ?? 0) + t[0].length > (word.index ?? 0),
                    );
                    if (
                        token &&
                        widthOf(
                            token.index ?? 0,
                            (token.index ?? 0) + token[0].length,
                        ) > room
                    ) {
                        continue;
                    }
                    const range = document.createRange();
                    range.setStart(node, word.index ?? 0);
                    range.setEnd(node, (word.index ?? 0) + word[0].length);
                    const parts = [...range.getClientRects()].filter(
                        (r) => r.width > 0,
                    );
                    if (parts.length < 2) {
                        continue;
                    }
                    const lines = new Set(parts.map((r) => Math.round(r.top)));
                    const natural = parts.reduce((sum, r) => sum + r.width, 0);
                    if (lines.size > 1 && natural <= room) {
                        broken.push(
                            `"${word[0]}" in ${describe(host)} is broken over ${lines.size} lines (${Math.round(natural)}px would fit in ${Math.round(room)}px)`,
                        );
                    }
                }
            }

            // 3. Every input is 16 px or more.
            const inputs: string[] = [];
            for (const el of document.querySelectorAll<HTMLElement>(
                'input, select, textarea',
            )) {
                const type = (el as HTMLInputElement).type;
                if (
                    [
                        'checkbox',
                        'radio',
                        'hidden',
                        'submit',
                        'button',
                        'range',
                        'file',
                        'color',
                        'image',
                    ].includes(type) ||
                    !visible(el) ||
                    hiddenAway(el)
                ) {
                    continue;
                }
                const size = parseFloat(getComputedStyle(el).fontSize);
                if (size < inputFont) {
                    inputs.push(`${describe(el)} has a font of ${size}px`);
                }
            }

            // 4. Every touch target is 44 px each way.
            const targets: string[] = [];
            const selector =
                'a[href], button, input:not([type="hidden"]), select, textarea, summary, [role="button"], [role="menuitem"], [role="tab"], [role="switch"], [role="link"]';
            for (const el of document.querySelectorAll<HTMLElement>(selector)) {
                if (!visible(el) || hiddenAway(el)) {
                    continue;
                }
                // A link in running text is as big as its words: the one thing that may be smaller.
                if (
                    el.tagName === 'A' &&
                    getComputedStyle(el).display === 'inline'
                ) {
                    const around = el.parentElement?.textContent ?? '';
                    if (
                        around.replace(el.textContent ?? '', '').trim() !== ''
                    ) {
                        continue;
                    }
                }
                // The name of a row that is a link has the chevron of the row beside it for the same place: a target
                // of 44 px for the thumb (DataList), so the words need not be as big.
                if (
                    el.tagName === 'A' &&
                    el.getAttribute('tabindex') !== '-1'
                ) {
                    const row = el.closest('li, tr');
                    const twin = row
                        ? [
                              ...row.querySelectorAll<HTMLElement>(
                                  'a[tabindex="-1"]',
                              ),
                          ].find(
                              (other) =>
                                  other.getAttribute('href') ===
                                      el.getAttribute('href') &&
                                  other.getBoundingClientRect().width >=
                                      target - 0.5 &&
                                  other.getBoundingClientRect().height >=
                                      target - 0.5,
                          )
                        : undefined;
                    if (twin) {
                        continue;
                    }
                }
                // A checkbox or radio button is touched through its label.
                const input = el as HTMLInputElement;
                const boxed =
                    ['checkbox', 'radio'].includes(input.type) &&
                    input.closest('label')
                        ? (input.closest('label') as HTMLElement)
                        : el;
                const box = boxed.getBoundingClientRect();
                if (box.width < target - 0.5 || box.height < target - 0.5) {
                    targets.push(
                        `${describe(el)} is ${Math.round(box.width)}x${Math.round(box.height)}px`,
                    );
                }
            }

            // 5. No translation key stands where a text should. A key is recognised by its shape (a name of the
            // translation file, then dotted words), not by being in the file: a text that is missing there is the very
            // case this rule exists for.
            // Not "a name of a namespace the file knows": a new namespace ("newfeature.title") that was never
            // written has no entry to be known by. The shape alone decides: lower-case words joined by dots, two
            // parts or more, the first one a letter ("users.never_written_text", "a.b.c"). A file name or an address
            // has this shape too, and where one is meant it stands in a technical name (`.tr-code`, code, pre).
            const known = new Set(keys);
            // Two host names of Plex have the shape of a key and stand in running text; exactly these two, not a pattern.
            const hosts = new Set(['app.plex.tv', 'plex.tv']);
            const keyShaped = (token: string): boolean =>
                known.has(token) ||
                (!hosts.has(token) &&
                    /^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/.test(token));
            const shown: string[] = [];
            const words = (value: string | null) =>
                (value ?? '')
                    .split(/[\s,;()"“”„‚‘’]+/)
                    .map((word) => word.replace(/[.:!?]+$/, ''))
                    .filter(Boolean);
            const texts = document.createTreeWalker(
                document.body,
                NodeFilter.SHOW_TEXT,
            );
            for (let node = texts.nextNode(); node; node = texts.nextNode()) {
                const host = node.parentElement;
                // Code, file names and identifiers are shown as they are written; a visible text is not.
                if (
                    !host ||
                    !visible(host) ||
                    ['SCRIPT', 'STYLE', 'NOSCRIPT'].includes(host.tagName) ||
                    host.closest('.tr-code, kbd, pre, samp')
                ) {
                    continue;
                }
                for (const token of words(node.textContent)) {
                    if (keyShaped(token)) {
                        shown.push(token);
                    }
                }
            }
            // The title of the tab is read in the history and the task switcher: a key there is as visible as one on the page.
            for (const token of words(document.title)) {
                if (keyShaped(token)) {
                    shown.push(`${token} (document title)`);
                }
            }
            for (const el of document.querySelectorAll<HTMLElement>(
                '[aria-label], [title], [placeholder]',
            )) {
                for (const attribute of [
                    'aria-label',
                    'title',
                    'placeholder',
                ]) {
                    const value = el.getAttribute(attribute)?.trim();
                    if (value && keyShaped(value)) {
                        shown.push(
                            `${value} (${attribute} of ${describe(el)})`,
                        );
                    }
                }
            }

            return {
                // What a phone reports: the main pointer is a finger (coarse) and cannot hover.
                touch:
                    matchMedia('(pointer: coarse)').matches &&
                    matchMedia('(hover: none)').matches,
                page,
                inner,
                crushed,
                clipped,
                broken,
                inputs,
                targets,
                keys: [...new Set(shown)],
            };
        },
        { keys, target: TOUCH_TARGET, inputFont: INPUT_FONT },
    );
}

/**
 * The layout rules, at every width: the page and its tables do not scroll sideways, no column is crushed, no box
 * cuts text off, no word is broken in the middle, no raw translation key is shown.
 */
export function expectLayout(found: PhoneFindings): void {
    expect(found.page, 'the page does not scroll sideways').toEqual([]);
    expect(
        found.inner,
        'no table or list scrolls sideways inside the page',
    ).toEqual([]);
    expect(
        found.crushed,
        'no text is squeezed into a column of a few characters',
    ).toEqual([]);
    expect(found.clipped, 'no box cuts off the text it holds').toEqual([]);
    expect(
        found.broken,
        'no word is broken in the middle when it would fit on a line',
    ).toEqual([]);
    expect(found.keys, 'no raw translation key is shown').toEqual([]);
}

/** The layout rules of the gate at the width of a tablet or a desktop. */
export async function assertLayoutRules(page: Page): Promise<void> {
    expectLayout(await measurePhone(page));
}

/** The phone rules of the gate: each one a separate expectation with its own name. */
export async function assertPhoneRules(page: Page): Promise<void> {
    const found = await measurePhone(page);
    expect(
        found.touch,
        'the phone rules run in a browser with touch emulation (hasTouch and isMobile)',
    ).toBe(true);
    expectLayout(found);
    expect(
        found.inputs,
        `every input, select and text area has a font of ${INPUT_FONT} px or more`,
    ).toEqual([]);
    expect(
        found.targets,
        `every touch target is ${TOUCH_TARGET} px each way`,
    ).toEqual([]);
}

/**
 * The open dialog keeps space between its frame and what it shows: texts, fields and buttons are at least
 * DIALOG_INSET px from the left and the right edge of the frame (a menu drawer that holds the entries edge to edge
 * says so with `data-bare`). Returns the findings, one per element.
 */
export async function dialogInsetFindings(page: Page): Promise<string[]> {
    return page.evaluate((inset) => {
        const findings: string[] = [];
        for (const dialog of document.querySelectorAll<HTMLElement>(
            '[role="dialog"]',
        )) {
            if (
                dialog.getClientRects().length === 0 ||
                dialog.querySelector('[data-bare="true"]') ||
                dialog.matches('[data-bare="true"]')
            ) {
                continue;
            }
            const frame = dialog.getBoundingClientRect();
            const label =
                dialog.getAttribute('aria-label') ?? dialog.id ?? 'dialog';
            const reach = (el: Element) => {
                const box = el.getBoundingClientRect();
                if (box.width === 0 || box.height === 0) {
                    return;
                }
                // Wholly outside the frame: clipped away (a panel that slides in), nobody sees it.
                if (box.left >= frame.right || box.right <= frame.left) {
                    return;
                }
                // A text element keeps its words inside its own padding (the title has 20 px of it): measure the words.
                const style = getComputedStyle(el);
                const text = ['H1', 'H2', 'H3', 'P', 'LEGEND'].includes(
                    el.tagName,
                );
                const left =
                    box.left -
                    frame.left +
                    (text ? parseFloat(style.paddingLeft) : 0);
                const right =
                    frame.right -
                    box.right +
                    (text ? parseFloat(style.paddingRight) : 0);
                if (left < inset - 0.5 || right < inset - 0.5) {
                    findings.push(
                        `${el.tagName.toLowerCase()} "${(el.textContent ?? '').trim().slice(0, 30)}" is ${Math.round(Math.min(left, right))}px from the edge of ${label}`,
                    );
                }
            };
            for (const el of dialog.querySelectorAll<HTMLElement>(
                'h1, h2, h3, p, label, input, select, textarea, button, a[href], legend',
            )) {
                if (
                    getComputedStyle(el).visibility === 'hidden' ||
                    el.closest('[hidden]')
                ) {
                    continue;
                }
                reach(el);
            }
        }

        return findings;
    }, DIALOG_INSET);
}
