// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { beforeEach, describe, expect, it, vi } from 'vitest';

const api = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock('./app-api', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    appRequest: api.request,
}));

const lib = await import('./plex-shares');

const reply = (status: number, body: unknown = {}) => ({
    ok: status < 400,
    status,
    json: async () => body,
});

beforeEach(() => api.request.mockReset());

describe('plex-shares', () => {
    it('knows which states block a row and which lock it', () => {
        expect(lib.blocks('readable')).toBe(false);
        expect(lib.blocks('overlaps_share')).toBe(false);
        expect(lib.blocks('forbidden_root')).toBe(true);
        expect(lib.blocks('unmapped')).toBe(true);
        expect(lib.locked('already_share')).toBe(true);
        // An invalid row stays editable: its local path may be what is wrong.
        expect(lib.locked('invalid')).toBe(false);
        expect(lib.locked('readable')).toBe(false);
    });

    it('tells a lapsed sign-in from any other failure', () => {
        expect(lib.errorKind('reauth_required')).toBe('reauth');
        expect(lib.errorKind('unreachable')).toBe('unreachable');
    });

    it('builds rows from a proposal with nothing ticked, and counts a ticked bad row as needing a fix', () => {
        const libraries = lib.rowsOf({
            connection: { id: 1, slug: 'p', name: 'P' },
            error: null,
            prefixes: [],
            libraries: [
                {
                    key: '1',
                    title: 'TV',
                    type: 'show',
                    suggested_kind: 'series',
                    folders: [
                        {
                            plex_path: '/a',
                            local_path: null,
                            source: 'none',
                            state: 'unmapped',
                            existing_share: null,
                            suggested_name: 'A',
                            name_state: 'ok',
                        },
                    ],
                },
            ],
        });
        const row = libraries[0].rows[0];

        expect(row.selected).toBe(false);
        expect(row.local).toBe('');
        expect(lib.needsFix(row)).toBe(false);
        row.selected = true;
        expect(lib.needsFix(row)).toBe(true);
        row.state = 'readable';
        expect(lib.needsFix(row)).toBe(false);
        row.nameState = 'taken';
        expect(lib.needsFix(row)).toBe(true);
    });

    it('reads a proposal and throws on an error status', async () => {
        api.request.mockResolvedValueOnce(reply(200, { libraries: [] }));
        await expect(lib.fetchProposal('plex main')).resolves.toEqual({
            libraries: [],
        });
        expect(api.request).toHaveBeenCalledWith(
            '/api/v1/app/media-shares/plex/plex%20main',
            'GET',
        );
        api.request.mockResolvedValueOnce(reply(500));
        await expect(lib.fetchProposal('p')).rejects.toThrow('status 500');
    });

    it('sends the rows and the draft pairs to be checked', async () => {
        api.request.mockResolvedValueOnce(
            reply(200, { rows: [{ state: 'readable' }] }),
        );
        await expect(
            lib.checkRows(
                'p',
                [
                    {
                        plex_path: '/a',
                        local_path: null,
                        name: 'A',
                        selected: true,
                    },
                ],
                [{ from: '/a', to: '/b' }],
            ),
        ).resolves.toEqual([{ state: 'readable' }]);
        expect(api.request.mock.calls[0][2]).toEqual({
            rows: [
                {
                    plex_path: '/a',
                    local_path: null,
                    name: 'A',
                    selected: true,
                },
            ],
            draft: [{ from: '/a', to: '/b' }],
        });
    });

    it('imports and returns the answered redirect, or the refusal of the server', async () => {
        api.request.mockResolvedValueOnce(
            reply(201, { created: 2, redirect: '/first-run' }),
        );
        await expect(
            lib.importRows('p', [], true, '/first-run'),
        ).resolves.toEqual({ ok: true, created: 2, redirect: '/first-run' });
        expect(api.request.mock.calls[0][2]).toMatchObject({
            remember: true,
            return: '/first-run',
        });

        api.request.mockResolvedValueOnce(
            reply(201, { created: 1, redirect: null }),
        );
        await lib.importRows('p', [], false, null);
        expect(api.request.mock.calls[1][2]).not.toHaveProperty('return');

        api.request.mockResolvedValueOnce(
            reply(422, {
                reason: 'unreadable',
                rows: { 0: { state: 'unreadable', name_state: 'ok' } },
            }),
        );
        await expect(lib.importRows('p', [], false, null)).resolves.toEqual({
            ok: false,
            reason: 'unreadable',
            rows: { 0: { state: 'unreadable', name_state: 'ok' } },
        });

        api.request.mockResolvedValueOnce(reply(422, {}));
        await expect(lib.importRows('p', [], false, null)).resolves.toEqual({
            ok: false,
            reason: 'rows',
            rows: {},
        });

        api.request.mockResolvedValueOnce(reply(500));
        await expect(lib.importRows('p', [], false, null)).rejects.toThrow(
            'status 500',
        );
    });

    it('forgets a pair and returns the pairs left', async () => {
        api.request.mockResolvedValueOnce(
            reply(200, { prefixes: [{ id: 2, from: '/a', to: '/b' }] }),
        );
        await expect(lib.forgetPair('p', 1)).resolves.toEqual([
            { id: 2, from: '/a', to: '/b' },
        ]);
        expect(api.request).toHaveBeenCalledWith(
            '/api/v1/app/media-shares/plex/p/prefixes/1',
            'DELETE',
        );
    });
});
