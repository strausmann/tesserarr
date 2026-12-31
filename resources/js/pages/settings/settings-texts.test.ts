// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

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

function fixedTexts(source: string): string[] {
    let markup = source.replace(
        /<script[\s\S]*?<\/script>|<!--[\s\S]*?-->/g,
        '',
    );
    for (let before = ''; before !== markup;) {
        before = markup;
        markup = markup.replace(/\{[^{}]*\}/g, '');
    }
    const attributes =
        markup.match(
            /\b(title|description|placeholder|aria-label|label|alt)="[^"]*[A-Za-z]{2}[^"]*"/g,
        ) ?? [];
    const words = markup
        .replace(/<[^<>]*>/g, '\n')
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => /[A-Za-z]{2}/.test(line));
    const labels = source.match(/\b(title|label): '[A-Z][^']*'/g) ?? [];

    return [...attributes, ...words, ...labels];
}

describe('texts of the settings pages', () => {
    it('finds a fixed text where one stands', () => {
        expect(
            fixedTexts('<Heading title="Profile" /><button>Save</button>'),
        ).toEqual(['title="Profile"', 'Save']);
    });

    it('covers the pages, their layout and the appearance tabs', () => {
        expect(Object.keys(sources)).toHaveLength(5);
    });

    it.each(Object.entries(sources))('%s has none', (_file, source) => {
        expect(fixedTexts(source)).toEqual([]);
    });
});
