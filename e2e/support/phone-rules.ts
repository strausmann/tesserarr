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
    inner: string[];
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

            // 2. No word is broken in the middle although it would have fitted on a line.
            const broken: string[] = [];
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

            // 5. No translation key stands where a text should.
            const known = new Set(keys);
            const shown: string[] = [];
            const words = (value: string | null) =>
                (value ?? '').split(/[\s,;()"“”„‚‘’]+/).filter(Boolean);
            for (const token of words(document.body.innerText)) {
                if (known.has(token)) {
                    shown.push(token);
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
                    if (value && known.has(value)) {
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
                inner,
                broken,
                inputs,
                targets,
                keys: [...new Set(shown)],
            };
        },
        { keys, target: TOUCH_TARGET, inputFont: INPUT_FONT },
    );
}

/** The phone rules of the gate: each one a separate expectation with its own name. */
export async function assertPhoneRules(page: Page): Promise<void> {
    const found = await measurePhone(page);
    expect(
        found.touch,
        'the phone rules run in a browser with touch emulation (hasTouch and isMobile)',
    ).toBe(true);
    expect(
        found.inner,
        'no table or list scrolls sideways inside the page',
    ).toEqual([]);
    expect(
        found.broken,
        'no word is broken in the middle when it would fit on a line',
    ).toEqual([]);
    expect(
        found.inputs,
        `every input, select and text area has a font of ${INPUT_FONT} px or more`,
    ).toEqual([]);
    expect(
        found.targets,
        `every touch target is ${TOUCH_TARGET} px each way`,
    ).toEqual([]);
    expect(found.keys, 'no raw translation key is shown').toEqual([]);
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
