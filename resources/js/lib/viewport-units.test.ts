// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

// "Nothing fixed or sized to the screen uses vh or dvh" (CONTRIBUTING.md, "Web UI: the on-screen keyboard and
// inputs"): the layout viewport does not shrink with the on-screen keyboard on iOS, so a height taken from it hides
// buttons under the keyboard. Heights come from the visible area (`--vvh`, `--vv-top`, lib/viewport.ts).
//
// A guard that reads source text. It checks characters, not meaning: it skips comments (`/* */`, `<!-- -->` and
// `//` after a space or at the line start) but cannot tell a string from a style, and it only knows the spellings
// below (a unit built at run time passes). It exists
// because no behavioural test can see a class that is never used; the keyboard cases of e2e/keyboard.spec.ts
// catch the ones that are. The two allowed forms are the fallbacks of the visible-area variables themselves.

/** The only places a viewport unit may stand: the fallback of `--vvh` and the gap the keyboard leaves. */
const ALLOWED = [
    // The longer form first: it contains the shorter one.
    /100dvh\s*-\s*var\(\s*--vv-top\s*,\s*0px\s*\)\s*-\s*var\(\s*--vvh\s*,\s*100dvh\s*\)/g,
    /var\(\s*--vvh\s*,\s*100[sd]vh\s*\)/g,
];

/** A length in a viewport unit, or a Tailwind class that sets a height from the screen. */
const FORBIDDEN = [
    /\d+(?:\.\d+)?(?:vh|dvh|svh|lvh)\b/g,
    /\b(?:min-|max-)?h-(?:screen|dvh|svh|lvh)\b/g,
];

/** Comments, which may name a unit without using it. */
const COMMENTS = [/\/\*[\s\S]*?\*\//g, /<!--[\s\S]*?-->/g, /(^|\s)\/\/[^\n]*/g];

const blank = (hit: string) => hit.replace(/[^\n]/g, ' ');

/**
 * The viewport heights of a source, as `line N: text`. Comments and the allowed forms are blanked out first (same
 * length, same lines), so what remains is checked with its real line numbers.
 */
export function findViewportHeights(source: string): string[] {
    const rest = [...COMMENTS, ...ALLOWED].reduce(
        (text, pattern) => text.replace(pattern, blank),
        source,
    );

    return FORBIDDEN.flatMap((pattern) =>
        [...rest.matchAll(pattern)].map(
            (match) =>
                `line ${rest.slice(0, match.index).split('\n').length}: ${match[0]}`,
        ),
    );
}

describe('findViewportHeights', () => {
    it.each([
        [
            'a Tailwind height from the dynamic viewport',
            'class="grid h-dvh"',
            ['line 1: h-dvh'],
        ],
        [
            'a Tailwind minimum from the screen',
            'class="min-h-screen p-6"',
            ['line 1: min-h-screen'],
        ],
        [
            'a small viewport minimum',
            'class="min-h-svh"',
            ['line 1: min-h-svh'],
        ],
        ['a height in vh', '.a { height: 100vh; }', ['line 1: 100vh']],
        [
            'a limit with a calculation',
            'max-height: calc(100vh - 2rem);',
            ['line 1: 100vh'],
        ],
        ['an arbitrary Tailwind value', 'class="h-[80dvh]"', ['line 1: 80dvh']],
        ['a fraction', '.a { min-height: 50.5svh }', ['line 1: 50.5svh']],
    ])('finds %s', (_name, source, found) => {
        expect(findViewportHeights(source)).toEqual(found);
    });

    it('leaves the visible-area variables and their fallbacks alone', () => {
        const css = `
            .a { min-height: var(--vvh, 100svh); height: var( --vvh , 100% ); }
            .b { margin-block-end: calc(
                100dvh - var(--vv-top, 0px) - var(--vvh, 100dvh)
            ); }`;

        expect(findViewportHeights(css)).toEqual([]);
    });

    it('still finds a unit next to an allowed fallback', () => {
        expect(
            findViewportHeights(
                'a {\n min-height: var(--vvh, 100svh);\n max-height: 90vh }',
            ),
        ).toEqual(['line 3: 90vh']);
    });

    it('does not take a comment for a unit', () => {
        expect(
            findViewportHeights('/* never 100vh */ .a { height: 100% }'),
        ).toEqual([]);
        expect(findViewportHeights('// sized by 100dvh\nlet a = 1;')).toEqual(
            [],
        );
        expect(findViewportHeights('<!-- h-screen -->')).toEqual([]);
    });

    it('still finds a unit after a comment on the same line and keeps the line numbers', () => {
        expect(findViewportHeights('/* a\n b */ .a { height: 100vh }')).toEqual(
            ['line 2: 100vh'],
        );
    });
});

const root = join(import.meta.dirname, '..', '..', '..');
const SOURCES = [
    { dir: 'resources/js', extensions: ['.svelte', '.ts'] },
    { dir: 'resources/css', extensions: ['.css'] },
    { dir: 'resources/views', extensions: ['.php'] },
];

function files(dir: string, extensions: string[]): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) {
            return files(path, extensions);
        }

        return extensions.some((extension) => name.endsWith(extension)) &&
            !name.endsWith('.test.ts')
            ? [path]
            : [];
    });
}

describe('the interface', () => {
    const all = SOURCES.flatMap(({ dir, extensions }) =>
        files(join(root, dir), extensions),
    );

    it('reads the sources it is meant to guard', () => {
        expect(all.length).toBeGreaterThan(100);
        expect(all.map((path) => relative(root, path))).toContain(
            'resources/css/app.css',
        );
    });

    it('sizes nothing from vh, dvh, svh or lvh outside the visible-area fallbacks', () => {
        const found = all.flatMap((path) =>
            findViewportHeights(readFileSync(path, 'utf8')).map(
                (hit) => `${relative(root, path)}: ${hit}`,
            ),
        );

        expect(
            found,
            'Use --vvh / --vv-top (lib/viewport.ts) instead of a viewport unit',
        ).toEqual([]);
    });
});
