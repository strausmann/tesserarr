// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { parse } from 'svelte/compiler';
import { describe, expect, it } from 'vitest';

/*
| The settings pages came with fixed English texts. Every text of these files
| comes from lang/en.json and lang/de.json: no words between tags and none in
| an attribute that a person reads.
*/

const sources = import.meta.glob<string>(
    [
        './*.svelte',
        '../../layouts/settings/Layout.svelte',
        '../../components/AppearanceTabs.svelte',
    ],
    { query: '?raw', import: 'default', eager: true },
);

type Node = {
    type?: string;
    data?: string;
    name?: string;
    value?: unknown;
};

/** The attributes a person reads or hears. */
const READ = [
    'title',
    'description',
    'placeholder',
    'aria-label',
    'label',
    'alt',
];

const words = (text: string): boolean => /[A-Za-z]{2}/.test(text);

/** Read from the syntax tree of the Svelte compiler: the script and comments are no text of the page. */
function fixedTexts(source: string): string[] {
    const found: string[] = [];
    const visit = (value: unknown): void => {
        if (Array.isArray(value)) {
            value.forEach(visit);

            return;
        }
        if (typeof value !== 'object' || value === null) {
            return;
        }
        const node = value as Node;
        if (node.type === 'Attribute') {
            const parts = (
                Array.isArray(node.value) ? node.value : []
            ) as Node[];
            const text = parts.map((part) => part.data ?? '').join('');
            if (READ.includes(node.name ?? '') && words(text)) {
                found.push(`${node.name}="${text}"`);
            }

            return;
        }
        if (node.type === 'Text' && words(node.data ?? '')) {
            found.push((node.data ?? '').trim());
        }
        Object.values(node).forEach(visit);
    };
    visit(parse(source, { modern: true }).fragment);
    // Labels handed on as data, such as the entries of a menu.
    const labels = source.match(/\b(title|label): '[A-Z][^']*'/g) ?? [];

    return [...found, ...labels];
}

describe('texts of the settings pages', () => {
    it('finds a fixed text where one stands', () => {
        expect(
            fixedTexts(
                '<!-- a note --><Heading title="Profile" /><button>Save</button>',
            ),
        ).toEqual(['title="Profile"', 'Save']);
    });

    it('covers the pages, their layout and the appearance tabs', () => {
        expect(Object.keys(sources)).toHaveLength(5);
    });

    it.each(Object.entries(sources))('%s has none', (_file, source) => {
        expect(fixedTexts(source)).toEqual([]);
    });
});
