// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';

// A request the interface sends goes through `appFetch` (the session API) or Inertia, so that a 429 is told as the
// rate limit once and in one way (lib/throttled.ts, ADR-0024). A new raw `fetch(...)`, or a `fetch` as the default
// of a `send` parameter, would send requests past that.
//
// It sees the global `fetch` called or passed on, also as `window.fetch`, `globalThis.fetch` or `self.fetch`.
//
// What this guard cannot do: it reads text, not meaning. A comment or a string is cut off first, but the method
// `fetch` of another object (`client.fetch(...)`) is not told from the global one and is not looked at; a request a
// library sends itself (the passkey client, Inertia) is not seen either: those are handled where they are wired (the
// passkey client's ServerError in lib/passkeys.ts, Inertia in lib/throttled.ts). The reason it is a text guard: the
// rule is about how code is built, and no behaviour test can see a request that was never sent through the wrapper.

const sources = import.meta.glob<string>(
    ['/resources/js/**/*.ts', '/resources/js/**/*.svelte'],
    { query: '?raw', import: 'default', eager: true },
);

/**
 * The files that may call `fetch`: the wrapper itself, app.ts, which puts the retry under every request, and
 * passkey-refusal.ts, which sends nothing of its own and only listens to what the passkey client sends.
 */
const ALLOWED = new Set([
    '/resources/js/lib/passkey-refusal.ts',
    '/resources/js/lib/updates.svelte.ts',
    '/resources/js/app.ts',
]);

function withoutCommentsAndStrings(text: string): string {
    return text
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|[^:'"`])\/\/[^\n]*/g, '$1')
        .replace(/'(?:[^'\\\n]|\\.)*'/g, "''")
        .replace(/"(?:[^"\\\n]|\\.)*"/g, '""')
        .replace(/`(?:[^`\\]|\\.)*`/g, '``');
}

/**
 * A call `fetch(...)`, or `fetch` as a value (`= fetch`, `: Send = fetch`, `, fetch)`), not `typeof fetch`; and the
 * same through the global object (`window.fetch`, `globalThis.fetch`, `self.fetch`).
 */
const RAW =
    /(?<![\w.$])fetch\s*\(|[=,(]\s*fetch\b(?!\s*:)|(?<![\w$.])(?:window|globalThis|self)\s*\.\s*fetch\b/g;

function offenders(files: Record<string, string>): string[] {
    const found: string[] = [];
    for (const [path, text] of Object.entries(files)) {
        if (ALLOWED.has(path) || path.endsWith('.test.ts')) {
            continue;
        }
        const body = withoutCommentsAndStrings(text);
        for (const match of body.matchAll(RAW)) {
            const line = body.slice(0, match.index).split('\n').length;
            found.push(`${path}:${line}`);
        }
    }

    return [...new Set(found)];
}

describe('no raw fetch in the interface', () => {
    it('has no request that bypasses appFetch', () => {
        expect(offenders(sources)).toEqual([]);
    });

    it('sees a call, a default of a parameter and a value; not typeof fetch, appFetch or a comment (self-test)', () => {
        const fake = {
            '/resources/js/lib/a.ts': 'const r = await fetch(url);',
            '/resources/js/lib/b.ts':
                'export async function f(send: Send = fetch) {}',
            '/resources/js/lib/c.ts': 'const g = h(fetch, 1);',
            '/resources/js/lib/d.ts':
                'type S = typeof fetch; const r = appFetch(url); // fetch(url)\n/* fetch(x) */ const s = "fetch(y)";',
            '/resources/js/lib/e.ts': 'const r = await window.fetch(url);',
            '/resources/js/lib/f.ts': 'const send = globalThis.fetch;',
            '/resources/js/lib/g.ts': 'const r = await self . fetch(url);',
            '/resources/js/lib/h.ts': 'const r = await client.fetch(url);',
        };

        expect(offenders(fake)).toEqual([
            '/resources/js/lib/a.ts:1',
            '/resources/js/lib/b.ts:1',
            '/resources/js/lib/c.ts:1',
            '/resources/js/lib/e.ts:1',
            '/resources/js/lib/f.ts:1',
            '/resources/js/lib/g.ts:1',
        ]);
    });
});
