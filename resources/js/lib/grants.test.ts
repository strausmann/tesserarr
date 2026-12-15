// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest';
import {
    GrantError,
    errorKey,
    MAX_PATHS,
    Selection,
    bulkBody,
    bulkGrant,
    listRules,
    reactivateRule,
    removeRule,
    rescan,
    ruleState,
    searchFolders,
} from './grants';

const reply = (body: unknown, status = 200) =>
    vi.fn(
        async () => new Response(JSON.stringify(body), { status }),
    ) as unknown as typeof fetch;

describe('bulkBody', () => {
    it('sends the user only for an individual audience', () => {
        expect(bulkBody(['A'], 'grant', { kind: 'all' })).toEqual({
            paths: ['A'],
            action: 'grant',
            audience: 'all',
        });
        expect(bulkBody(['A'], 'revoke', { kind: 'user', id: 7 })).toEqual({
            paths: ['A'],
            action: 'revoke',
            audience: 'user',
            user_id: 7,
        });
    });
});

describe('bulkGrant', () => {
    it('posts the body and gives back the counts', async () => {
        const send = reply({ changed: 2, unchanged: 1 });
        expect(
            await bulkGrant(1, ['A', 'B', 'C'], 'grant', { kind: 'all' }, send),
        ).toEqual({
            changed: 2,
            unchanged: 1,
            no_rule: [],
            still_visible: [],
        });
        const [url, init] = (
            send as unknown as { mock: { calls: [string, RequestInit][] } }
        ).mock.calls[0];
        expect(url).toBe('/api/v1/app/shares/1/grants/bulk');
        expect(init.method).toBe('POST');
    });

    it('refuses no path and too many paths before it asks the server', async () => {
        const send = reply({});
        await expect(
            bulkGrant(1, [], 'grant', { kind: 'all' }, send),
        ).rejects.toMatchObject({ code: 'no_paths' });
        await expect(
            bulkGrant(
                1,
                Array.from({ length: MAX_PATHS + 1 }, (_, i) => `p${i}`),
                'grant',
                { kind: 'all' },
                send,
            ),
        ).rejects.toMatchObject({ code: 'too_many_paths' });
        expect(send).not.toHaveBeenCalled();
    });

    it('turns the refusal of the server into an error with its code', async () => {
        await expect(
            bulkGrant(
                1,
                ['A'],
                'grant',
                { kind: 'all' },
                reply({ error: 'unknown_path' }, 422),
            ),
        ).rejects.toMatchObject({ status: 422, code: 'unknown_path' });
        await expect(
            bulkGrant(
                1,
                ['A'],
                'grant',
                { kind: 'all' },
                reply({ errors: {} }, 422),
            ),
        ).rejects.toMatchObject({ code: 'invalid' });
        await expect(
            bulkGrant(
                1,
                ['A'],
                'grant',
                { kind: 'all' },
                vi.fn(
                    async () => new Response('<html>', { status: 502 }),
                ) as unknown as typeof fetch,
            ),
        ).rejects.toBeInstanceOf(GrantError);
    });
});

describe('listRules, removeRule', () => {
    it('asks for the page after a cursor and fails with the code', async () => {
        const send = reply({ rules: [], total: 0, next: null });
        await listRules(2, ['Serien', 5], send);
        expect(
            (send as unknown as { mock: { calls: [string][] } }).mock
                .calls[0][0],
        ).toBe('/api/v1/app/shares/2/grants?after_path=Serien&after_id=5');
        await expect(
            listRules(2, null, reply({ error: 'forbidden' }, 403)),
        ).rejects.toMatchObject({ status: 403 });
    });

    it('removes a rule, says which rule keeps the folder visible, and fails with the code', async () => {
        await expect(removeRule(3, reply({ removed: true }))).resolves.toEqual({
            still_visible: [],
        });
        const left = {
            path: 'Serien/Alpha',
            via_path: 'Serien',
            via_audience: 'all',
        };
        await expect(
            removeRule(3, reply({ removed: true, still_visible: [left] })),
        ).resolves.toEqual({ still_visible: [left] });
        await expect(removeRule(3, reply({}, 404))).rejects.toMatchObject({
            status: 404,
        });
    });
});

describe('reactivateRule', () => {
    it('posts to the rule and fails with the code', async () => {
        const send = reply({ reactivated: true });
        await expect(reactivateRule(4, send)).resolves.toBeUndefined();
        const [url, init] = (
            send as unknown as { mock: { calls: [string, RequestInit][] } }
        ).mock.calls[0];
        expect(url).toBe('/api/v1/app/grants/4/reactivate');
        expect(init.method).toBe('POST');
        await expect(
            reactivateRule(4, reply({ error: 'unknown_path' }, 422)),
        ).rejects.toMatchObject({ code: 'unknown_path' });
    });

    it('knows the codes of a refusal', () => {
        expect(errorKey('not_orphaned')).toBe('grants.error.not_orphaned');
    });
});

describe('rescan', () => {
    it('says queued for 202 and running for 409, and fails for the rest', async () => {
        expect(await rescan(1, 'A', reply({ queued: true }, 202))).toBe(
            'queued',
        );
        expect(
            await rescan(1, 'A', reply({ error: 'scan_running' }, 409)),
        ).toBe('running');
        await expect(
            rescan(1, '../x', reply({ error: 'invalid_path' }, 422)),
        ).rejects.toMatchObject({ code: 'invalid_path' });
    });
});

describe('searchFolders', () => {
    it('encodes the text and gives back the hits', async () => {
        const fetched = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        hits: [
                            { path: 'A', name: 'A', size_bytes: 1, rule: null },
                        ],
                    }),
                ),
        );
        vi.stubGlobal('fetch', fetched);
        expect(await searchFolders(1, 'ä b')).toHaveLength(1);
        expect((fetched.mock.calls[0] as unknown as [string])[0]).toContain(
            'q=%C3%A4%20b',
        );
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({ error: 'fragment_too_short' }),
                        { status: 422 },
                    ),
            ),
        );
        await expect(searchFolders(1, 'a')).rejects.toMatchObject({
            code: 'fragment_too_short',
        });
        vi.unstubAllGlobals();
    });
});

describe('Selection', () => {
    it('toggles one path and ticks and unticks all visible ones', () => {
        const s = new Selection();
        expect(s.toggle('A')).toBe(true);
        expect(s.has('A')).toBe(true);
        s.toggle('A');
        expect(s.size).toBe(0);

        s.toggleAll(['A', 'B']);
        expect(s.allOf(['A', 'B'])).toBe(true);
        s.toggleAll(['A', 'B']);
        expect(s.size).toBe(0);
        s.toggleAll(['A']);
        s.toggleAll(['A', 'B']);
        expect(s.paths).toEqual(['A', 'B']);
        s.clear();
        expect(s.allOf([])).toBe(false);
    });

    it('never holds more than 500 paths', () => {
        const s = new Selection();
        s.toggleAll(Array.from({ length: MAX_PATHS + 20 }, (_, i) => `p${i}`));
        expect(s.size).toBe(MAX_PATHS);
        expect(s.toggle('extra')).toBe(false);
        expect(s.toggle('p0')).toBe(true);
        expect(s.toggle('extra')).toBe(true);
    });
});

describe('ruleState', () => {
    it('names the state and lists the accounts', () => {
        expect(ruleState(null).key).toBe('grants.state.unknown');
        expect(ruleState({ state: 'users', users: ['a', 'b'] })).toEqual({
            key: 'grants.state.users',
            users: 'a, b',
        });
    });
});

describe('errorKey', () => {
    it('keeps a known code and turns any other into failed', () => {
        expect(errorKey('unknown_path')).toBe('grants.error.unknown_path');
        expect(errorKey('invalid')).toBe('grants.error.failed');
        expect(errorKey('')).toBe('grants.error.failed');
    });
});
