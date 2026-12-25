// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { withPageProps } from './page-props';

// The demo data of the boards, for the views whose real data would change what other tests see (two Plex servers, a
// Syncthing) or cannot be made at all (rules on folders of a read index). The pages get the data a server would send;
// the server side of each is covered by tests/Feature and the walks of e2e/plex-import.spec.ts.

const connectionRow = (kind: string, slug: string, name: string) => ({
    slug,
    name,
    kind,
    state: 'ok',
    version: '1.0.0',
    latency_ms: 20,
    error_class: null,
    reauth_required: false,
    checked_at: null,
    via_satellite: null,
    open_url: `https://${slug}.example.invalid`,
});

/** The connections of Connections-Open.dc.html and Status-Open.dc.html that have an external address. */
export const openConnections = [
    connectionRow('plex', 'plex-wohnzimmer', 'Plex Wohnzimmer'),
    connectionRow('plex', 'plex-medien-nas', 'Plex Medien-NAS'),
    connectionRow('sonarr', 'sonarr-hd', 'Sonarr HD'),
    connectionRow('syncthing', 'syncthing-keller', 'Syncthing Keller'),
];

/** Connections-Open.dc.html: the overview with a link to each service that has an address. */
export async function showOpenConnections(page: Page): Promise<void> {
    await withPageProps(page, 'admin/Connections', {
        groups: ['plex', 'sonarr', 'radarr', 'prowlarr', 'syncthing'].map(
            (kind) => ({
                kind,
                items: openConnections.filter((row) => row.kind === kind),
            }),
        ),
    });
    await page.reload();
    await expect(
        page.getByRole('heading', { name: 'Syncthing', exact: true }),
    ).toBeVisible();
}

const folder = (
    plexPath: string,
    localPath: string | null,
    state: string,
    name: string,
    existing: string | null = null,
) => ({
    plex_path: plexPath,
    local_path: localPath,
    source: localPath === null ? 'none' : 'stored',
    state,
    suggested_name: name,
    name_state: 'ok',
    existing_share: existing,
});

const library = (
    key: string,
    title: string,
    type: string,
    of: ReturnType<typeof folder>,
) => ({
    key,
    title,
    type,
    suggested_kind: type === 'show' ? 'series' : 'movies',
    folders: [of],
});

// The demo state of MediaShare-FromPlex.dc.html: two servers, five libraries.
const proposals = [
    {
        connection: {
            id: 1,
            slug: 'plex-wohnzimmer',
            name: 'Plex Wohnzimmer',
        },
        libraries: [
            library(
                '1',
                'Filme',
                'movie',
                folder(
                    '/data/media/movies',
                    '/srv/plex/movies',
                    'readable',
                    'Filme',
                ),
            ),
            library(
                '2',
                'Serien',
                'show',
                folder('/data/media/tv', '/srv/plex/tv', 'readable', 'Serien'),
            ),
            library(
                '3',
                'Musik',
                'artist',
                folder('/mnt/music', null, 'unmapped', 'Musik'),
            ),
            library(
                '4',
                'Dokus',
                'movie',
                folder(
                    '/data/media/docs',
                    '/srv/plex/docs',
                    'already_share',
                    'Dokus',
                    'Dokus',
                ),
            ),
        ],
        error: null,
        prefixes: [{ id: 1, from: '/data/media', to: '/srv/plex' }],
    },
    {
        connection: { id: 2, slug: 'plex-medien-nas', name: 'Plex Medien-NAS' },
        libraries: [
            library(
                '1',
                'Kinder',
                'show',
                folder(
                    '/volume1/kids',
                    '/volume1/kids',
                    'unreadable',
                    'Kinder',
                ),
            ),
        ],
        error: null,
        prefixes: [],
    },
];

/** MediaShare-FromPlex.dc.html: the page that makes a share, with the proposals of both servers. */
export async function showPlexProposals(page: Page): Promise<void> {
    await page.route('**/api/v1/app/media-shares/plex/*', (route) => {
        const slug = new URL(route.request().url()).pathname.split('/').pop();

        return route.fulfill({
            json: proposals.find((p) => p.connection.slug === slug),
        });
    });
    await withPageProps(page, 'admin/MediaShareNew', {
        connections: proposals.map((p) => p.connection),
    });
    await page.reload();
    await expect(
        page.getByRole('heading', { name: 'Kinder', exact: true }),
    ).toBeVisible();
}

const rule = {
    id: 1,
    path: 'Abendlicht',
    audience: 'all',
    username: null,
    created_by: 'e2e-operator',
    created_at: '2026-01-01T00:00:00+00:00',
    orphaned: false,
    user_locked: false,
};

const levelEntry = {
    name: 'Abendlicht',
    path: 'Abendlicht',
    visibility: 'full',
    size_bytes: 1_500_000_000,
    entry_count: 3,
    child_folder_count: 0,
    mtime: null,
    rule: { state: 'none', users: [] },
};

/**
 * Shares.dc.html: the rules and the folders of the share "Serien", with one rule and a further page of folders
 * (`filled`) or nothing read yet (`empty`).
 */
export async function showShareRules(
    page: Page,
    state: 'filled' | 'empty',
): Promise<void> {
    const filled = state === 'filled';
    await page.unroute('**/api/v1/app/shares/*/grants*');
    await page.unroute('**/api/v1/app/catalog/shares/*/level*');
    await page.route('**/api/v1/app/shares/*/grants*', (route) =>
        route.fulfill({
            json: {
                rules: filled ? [rule] : [],
                total: filled ? 1 : 0,
                next: null,
            },
        }),
    );
    await page.route('**/api/v1/app/catalog/shares/*/level*', (route) =>
        route.fulfill({
            json: {
                entries: filled ? [levelEntry] : [],
                total: filled ? 60 : 0,
                next_cursor: filled ? 'next' : null,
                previous_cursor: null,
                letters: [],
                share: { id: 1, name: 'Serien' },
                path: '',
            },
        }),
    );
    await page.reload();
    await expect(
        filled
            ? page.getByRole('checkbox', { name: 'Alle sichtbaren auswählen' })
            : page.getByText('Noch keine Regel', { exact: false }).first(),
    ).toBeVisible();
}

/** The share of Friend-Home.dc.html's filled list. */
export async function showFriendShares(page: Page): Promise<void> {
    await withPageProps(page, 'friend/Home', {
        shares: [
            {
                id: 1,
                name: 'Serien',
                content_kind: 'series',
                folder_count: 12,
                total_size_bytes: 1_500_000_000,
                scope: 'everyone',
                new_since_last_visit: 0,
                last_changed_at: null,
                quality: null,
                plex_url: 'https://app.plex.tv/desktop/#!/media',
            },
        ],
    });
    await page.reload();
    await expect(
        page.getByRole('searchbox', { name: 'In den Freigaben suchen' }),
    ).toBeVisible();
}
