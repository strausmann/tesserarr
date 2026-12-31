// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn(), get: vi.fn() },
}));

// A fresh confirmation is given at once here; the dialog has its own tests.
vi.mock('@/lib/confirmation.svelte', async (original) => ({
    ...(await original()),
    ensureConfirmed: vi.fn(() => Promise.resolve(true)),
}));

vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: inertia.page,
    router: inertia.router,
}));

const { default: Roles } = await import('./Roles.svelte');
const { default: Users } = await import('./Users.svelte');
const { default: Audit } = await import('./Audit.svelte');

let app: ReturnType<typeof mount> | undefined;

// Past the confirmation, which answers on its own turn of the loop.
const answered = () => new Promise((resolve) => setTimeout(resolve));

async function render(
    component: unknown,
    props: Record<string, unknown>,
    shared: Record<string, unknown> = {},
) {
    // No translations: every label shows its key, which the tests look for.
    inertia.page.props = { translations: {}, errors: {}, ...shared };
    app = mount(component as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

beforeEach(() => {
    document.body.innerHTML = '';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    for (const fn of Object.values(inertia.router)) {
        fn.mockReset();
    }
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
});

const groups = [
    { key: 'users', permissions: ['users.view', 'users.manage', 'audit.view'] },
];
const roles = [
    {
        id: 1,
        name: 'operator',
        built_in: true,
        permissions: ['users.view', 'users.manage', 'audit.view'],
        members: 1,
    },
    {
        id: 3,
        name: 'helper',
        built_in: false,
        permissions: ['users.view'],
        members: 0,
    },
    { id: 2, name: 'user', built_in: true, permissions: [], members: 2 },
];

const boxes = () => [
    ...document.querySelectorAll<HTMLInputElement>('input[type="checkbox"]'),
];

describe('Roles', () => {
    it('offers boxes only for own roles and disables what the actor cannot grant', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        expect(boxes().map((b) => b.dataset.box)).toEqual([
            '3:users.view',
            '3:users.manage',
            '3:audit.view',
        ]);
        expect(boxes().map((b) => b.disabled)).toEqual([false, true, false]);
        expect(boxes()[0].checked).toBe(true);
    });

    it('is one tab stop and moves with the arrow keys over grantable boxes only', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        expect(boxes().map((b) => b.tabIndex)).toEqual([0, -1, -1]);
        boxes()[0].focus();
        boxes()[0].dispatchEvent(
            new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }),
        );
        flushSync();

        expect(document.activeElement).toBe(boxes()[2]);
        expect(boxes().map((b) => b.tabIndex)).toEqual([-1, -1, 0]);

        boxes()[2].dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Home', bubbles: true }),
        );
        flushSync();
        expect(document.activeElement).toBe(boxes()[0]);
    });

    it('saves only the roles that changed, with their ticked permissions', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        const save = [...document.querySelectorAll('button')].find(
            (b) => b.textContent?.trim() === 'roles.save',
        )!;
        save.click();
        await answered();
        expect(inertia.router.put).not.toHaveBeenCalled();

        boxes()[2].click();
        flushSync();
        save.click();
        await answered();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][0]).toBe('/roles/3');
        expect(inertia.router.put.mock.calls[0][1]).toEqual({
            permissions: ['users.view', 'audit.view'],
        });
    });
});

const accounts = [
    {
        id: 1,
        username: 'alice',
        display_name: 'Alice',
        locked_at: null,
        role: 'operator',
        identities: [],
        self: true,
    },
    {
        id: 2,
        username: 'bob',
        display_name: '',
        locked_at: null,
        role: 'user',
        identities: [
            { method: 'oidc', provider_key: 'example', name: 'Example' },
        ],
        self: false,
    },
];
const pager = { page: 1, newer: null, older: null, shown: 2, total: 2 };

describe('Users', () => {
    it('shows name, identifier, role, sign-in and lock, and nothing to change on the row', async () => {
        await render(
            Users,
            { users: accounts, pager },
            { permissions: ['users.view', 'users.manage'] },
        );

        // The row is a link to the account; the role and the lock live on its page (issue #282).
        expect(document.querySelectorAll('select')).toHaveLength(0);
        expect(
            [...document.querySelectorAll('button')].filter((b) =>
                /users\.(un)?lock|users\.save_role/.test(
                    `${b.getAttribute('aria-label')} ${b.textContent}`,
                ),
            ),
        ).toHaveLength(0);
        expect(
            [
                ...document.querySelectorAll<HTMLAnchorElement>(
                    'a.tr-row-link',
                ),
            ].map((a) => new URL(a.href).pathname),
        ).toEqual(['/users/1', '/users/2']);
        const text = document.body.textContent ?? '';
        expect(text).toContain('roles.name.operator');
        expect(text).toContain('Example');
        expect(text).toContain('users.local_only');
        expect(text).not.toContain('@');
    });

    it('opens the account from the chevron of its row', async () => {
        await render(Users, { users: accounts, pager }, { permissions: [] });

        const chevrons = [
            ...document.querySelectorAll<HTMLAnchorElement>('a.tr-row-open'),
        ];
        expect(chevrons.map((a) => new URL(a.href).pathname)).toEqual([
            '/users/1',
            '/users/2',
        ]);
    });

    it('pages a long list and says how far it has come', async () => {
        await render(
            Users,
            {
                users: accounts,
                pager: {
                    page: 2,
                    newer: '/users?page=1',
                    older: '/users?page=3',
                    shown: 2,
                    total: 52,
                },
            },
            { permissions: [] },
        );

        const links = [
            ...document.querySelectorAll<HTMLAnchorElement>('nav a.tr-button'),
        ];
        expect(links.map((a) => a.getAttribute('aria-disabled'))).toEqual([
            null,
            null,
        ]);
        expect(
            links.map((a) => new URL(a.href).pathname + new URL(a.href).search),
        ).toEqual(['/users?page=1', '/users?page=3']);
        expect(document.querySelector('nav')?.textContent).toContain(
            'users.count',
        );
    });
});

describe('Audit', () => {
    const props = {
        entries: [
            {
                id: 5,
                at: '2026-01-02T10:00:00+00:00',
                who: 'Alice',
                source: 'cli',
                action: 'user.lock',
                subject: 'bob',
                outcome: 'denied',
            },
        ],
        total: 1,
        newer: null,
        older: '/audit?before=5',
        filters: { period: '7d', source: 'all', who: null, q: null },
        people: [{ value: 'user:1', label: 'Alice' }],
    };

    it('shows the time in the time zone of the instance, not the browser', async () => {
        await render(Audit, props, { timeZone: 'Pacific/Auckland' });
        const auckland = document.querySelector('time')!.textContent;
        document.body.innerHTML = '';
        await render(Audit, props, { timeZone: 'America/Los_Angeles' });
        const losAngeles = document.querySelector('time')!.textContent;

        // 10:00 UTC on 2 January: 23:00 in Auckland, the evening of 1 January in Los Angeles.
        expect(auckland).toContain('11:00');
        expect(losAngeles).toContain('2:00');
        expect(auckland).not.toBe(losAngeles);
    });

    it('falls back to the browser zone for a zone it does not know', async () => {
        await render(Audit, props, { timeZone: 'Mars/Olympus' });

        expect(document.querySelector('time')!.textContent).toContain('2026');
    });

    it('applies the origin filter and keeps the others', async () => {
        await render(Audit, props);

        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.trim() === 'audit.source.cli')!
            .click();

        expect(inertia.router.get).toHaveBeenCalledWith(
            '/audit',
            { period: '7d', source: 'cli' },
            expect.objectContaining({ preserveState: true }),
        );
    });

    it('applies the period and the person', async () => {
        await render(Audit, props);

        const [period, who] = [
            ...document.querySelectorAll<HTMLSelectElement>('select'),
        ];
        period.value = '30d';
        period.dispatchEvent(new Event('change', { bubbles: true }));
        who.value = 'user:1';
        who.dispatchEvent(new Event('change', { bubbles: true }));

        expect(inertia.router.get).toHaveBeenNthCalledWith(
            1,
            '/audit',
            { period: '30d', source: 'all' },
            expect.anything(),
        );
        expect(inertia.router.get).toHaveBeenNthCalledWith(
            2,
            '/audit',
            { period: '7d', source: 'all', who: 'user:1' },
            expect.anything(),
        );
    });

    it('marks a refused entry and keeps the missing page link inert', async () => {
        await render(Audit, props);

        expect(document.querySelector('.tr-tag--bad')?.textContent).toContain(
            'audit.outcome.denied',
        );
        const newer = [...document.querySelectorAll('a')].find(
            (a) => a.textContent?.trim() === 'audit.newer',
        )!;
        expect(newer.getAttribute('aria-disabled')).toBe('true');
        const click = new MouseEvent('click', {
            bubbles: true,
            cancelable: true,
        });
        newer.dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
    });
});

const button = (text: string) =>
    [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === text,
    )!;

describe('Roles, saving several roles', () => {
    const two = [
        ...roles,
        { id: 4, name: 'second', built_in: false, permissions: [], members: 0 },
    ];

    it('saves one role after the other, each after the previous one succeeded', async () => {
        const pending: (() => void)[] = [];
        inertia.router.put.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void },
            ) => pending.push(() => options.onSuccess?.()),
        );
        await render(Roles, {
            groups,
            roles: two,
            grantable: ['users.view', 'audit.view'],
        });

        const box = (key: string) =>
            boxes().find((b) => b.dataset.box === key)!;
        box('3:audit.view').click();
        box('4:users.view').click();
        flushSync();
        button('roles.save').click();
        await answered();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
        expect(inertia.router.put.mock.calls[0][0]).toBe('/roles/3');
        pending.shift()!();
        await answered();
        expect(inertia.router.put).toHaveBeenCalledTimes(2);
        expect(inertia.router.put.mock.calls[1]).toEqual([
            '/roles/4',
            { permissions: ['users.view'] },
            expect.objectContaining({ preserveState: true }),
        ]);
    });

    it('stops when a save is refused', async () => {
        inertia.router.put.mockImplementation(() => {});
        await render(Roles, {
            groups,
            roles: two,
            grantable: ['users.view', 'audit.view'],
        });

        boxes()
            .find((b) => b.dataset.box === '3:audit.view')!
            .click();
        boxes()
            .find((b) => b.dataset.box === '4:users.view')!
            .click();
        flushSync();
        button('roles.save').click();
        await answered();

        expect(inertia.router.put).toHaveBeenCalledTimes(1);
    });
});

describe('Roles, dialogs and errors', () => {
    it('creates a role from the dialog and deletes one after asking', async () => {
        inertia.router.post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: { onSuccess?: () => void },
            ) => options.onSuccess?.(),
        );
        const confirm = vi.fn().mockResolvedValue(true);
        await render(
            Roles,
            { groups, roles, grantable: ['users.view'], confirm },
            { errors: { permissions: 'refused' } },
        );

        expect(document.querySelector('[role="alert"]')?.textContent).toContain(
            'refused',
        );
        expect(
            document.querySelectorAll('[role="img"]').length,
        ).toBeGreaterThan(0);

        button('roles.create').click();
        flushSync();
        const name = document.querySelector<HTMLInputElement>(
            '[role="dialog"] input',
        )!;
        name.value = 'helpers';
        name.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        [...document.querySelectorAll('[role="dialog"] button')]
            .find((b) => b.textContent?.trim() === 'roles.create')!
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/roles',
            { name: 'helpers', permissions: [] },
            expect.anything(),
        );

        button('roles.delete').click();
        flushSync();
        const submit = [
            ...document.querySelectorAll('[role="dialog"] button'),
        ].find((b) => b.textContent?.trim() === 'roles.delete')!;
        submit.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await new Promise((done) => setTimeout(done));
        expect(confirm).toHaveBeenCalledWith(
            'change_role',
            'confirmation.action.change_role',
        );
        expect(inertia.router.delete).toHaveBeenCalledWith(
            '/roles/3',
            expect.anything(),
        );
    });

    it('deletes no role when the confirmation is cancelled', async () => {
        const confirm = vi.fn().mockResolvedValue(false);
        inertia.router.delete.mockClear();
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view'],
            confirm,
        });

        button('roles.delete').click();
        flushSync();
        [...document.querySelectorAll('[role="dialog"] button')]
            .find((b) => b.textContent?.trim() === 'roles.delete')!
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await Promise.resolve();

        expect(confirm).toHaveBeenCalled();
        expect(inertia.router.delete).not.toHaveBeenCalled();
    });

    it('ignores keys other than the arrows, Home and End', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        boxes()[0].focus();
        boxes()[0].dispatchEvent(
            new KeyboardEvent('keydown', { key: 'End', bubbles: true }),
        );
        flushSync();
        expect(document.activeElement).toBe(boxes()[2]);
        boxes()[2].dispatchEvent(
            new KeyboardEvent('keydown', { key: 'a', bubbles: true }),
        );
        expect(document.activeElement).toBe(boxes()[2]);
    });
});

describe('Users, states', () => {
    it('marks a locked account with a tag', async () => {
        const locked = {
            ...accounts[1],
            locked_at: '2026-01-01T00:00:00+00:00',
            role: 'helper',
        };
        await render(
            Users,
            { users: [accounts[0], locked], pager },
            { permissions: ['users.manage'] },
        );

        expect(document.querySelector('.tr-tag--bad')?.textContent).toContain(
            'users.locked',
        );
        expect(document.body.textContent).toContain('helper');
    });

    it('shows the empty state without accounts and the role of an account without a role', async () => {
        await render(
            Users,
            { users: [], pager: { ...pager, shown: 0, total: 0 } },
            { permissions: [] },
        );
        expect(document.body.textContent).toContain('users.empty.title');

        void unmount(app!);
        document.body.innerHTML = '';
        await render(
            Users,
            { users: [{ ...accounts[0], role: null }], pager },
            { permissions: [] },
        );
        expect(document.body.textContent).toContain('users.no_role');
    });
});

describe('Audit, more', () => {
    const base = {
        entries: [] as never[],
        total: 0,
        newer: '/audit?after=9',
        older: null,
        filters: { period: '24h', source: 'ui', who: 'cli', q: 'role' },
        people: [],
    };

    it('shows the empty state and searches with Enter', async () => {
        await render(Audit, base);

        expect(document.body.textContent).toContain(
            'dashboard.audit.empty.title',
        );
        const search = document.querySelector<HTMLInputElement>(
            'input[type="search"]',
        )!;
        expect(search.value).toBe('role');
        search.value = 'user.lock';
        search.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        search.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
        );

        expect(inertia.router.get).toHaveBeenCalledWith(
            '/audit',
            { period: '24h', source: 'ui', who: 'cli', q: 'user.lock' },
            expect.anything(),
        );
    });

    it('clears the person filter', async () => {
        await render(Audit, base);

        const who = document.querySelectorAll<HTMLSelectElement>('select')[1];
        who.value = '';
        who.dispatchEvent(new Event('change', { bubbles: true }));

        expect(inertia.router.get).toHaveBeenCalledWith(
            '/audit',
            { period: '24h', source: 'ui', q: 'role' },
            expect.anything(),
        );
    });
});

describe('Audit, form and entries without a subject', () => {
    it('searches when the filter form is sent and shows an entry without a subject', async () => {
        await render(Audit, {
            entries: [
                {
                    id: 7,
                    at: '2026-01-02T10:00:00+00:00',
                    who: 'ops',
                    source: 'ui',
                    action: 'role.create',
                    subject: null,
                    outcome: 'done',
                },
            ],
            total: 1,
            newer: null,
            older: null,
            filters: { period: '7d', source: 'all', who: null, q: null },
            people: [],
        });

        expect(document.querySelector('.tr-tag--bad')).toBeNull();
        document
            .querySelector('form')!
            .dispatchEvent(
                new Event('submit', { bubbles: true, cancelable: true }),
            );

        expect(inertia.router.get).toHaveBeenCalledWith(
            '/audit',
            { period: '7d', source: 'all' },
            expect.anything(),
        );
    });
});

describe('worst-case data', () => {
    const longName =
        'Aleksandra Wiśniewska-Kowalczyk von der Heide-Brandenburg';

    it('shows a long name and a long sign-in as text that wraps, and links the row', async () => {
        await render(
            Users,
            {
                users: [
                    {
                        id: 2,
                        username:
                            'aleksandra.wisniewska-kowalczyk.von-der-heide-brandenburg',
                        display_name: longName,
                        locked_at: null,
                        role: 'user',
                        identities: [
                            {
                                method: 'oidc',
                                name: 'Example',
                                provider_key:
                                    'ein-sehr-langer-anbieterschluessel-mit-bindestrichen-1',
                            },
                        ],
                        self: false,
                    },
                ],
                pager,
            },
            { permissions: ['users.manage'] },
        );

        const link =
            document.querySelector<HTMLAnchorElement>('a.tr-row-link')!;
        expect(link.textContent).toBe(longName);
        expect(new URL(link.href).pathname).toBe('/users/2');
        expect(document.querySelector('.tr-sub')?.textContent).toContain(
            'aleksandra.wisniewska',
        );
        // The chevron names no one a second time: the link in the title is the name for a screen reader.
        expect(
            document
                .querySelector('a.tr-row-open')
                ?.getAttribute('aria-hidden'),
        ).toBe('true');
    });

    it('counts one member in the singular', async () => {
        await render(
            Roles,
            {
                roles,
                groups,
                grantable: ['users.view', 'users.manage', 'audit.view'],
            },
            {
                permissions: ['users.manage'],
                translations: {
                    'roles.members': ':count accounts',
                    'roles.members_one': ':count account',
                },
            },
        );

        const headers = [...document.querySelectorAll('thead th')].map(
            (h) => h.textContent ?? '',
        );
        expect(
            headers.some(
                (h) => h.includes('1 account') && !h.includes('1 accounts'),
            ),
        ).toBe(true);
        expect(headers.some((h) => h.includes('2 accounts'))).toBe(true);
        expect(document.querySelector('table.tr-matrix')).not.toBeNull();
    });
});

describe('Audit, a deleted role', () => {
    it('shows the name of the role in the row', async () => {
        await render(Audit, {
            entries: [
                {
                    id: 9,
                    at: '2026-01-02T10:00:00+00:00',
                    who: 'Alice',
                    source: 'ui',
                    action: 'role.delete',
                    subject: 'helpers',
                    outcome: 'done',
                },
            ],
            total: 1,
            newer: null,
            older: null,
            filters: { period: '7d', source: 'all', who: null, q: null },
            people: [],
        });

        const row = document.querySelector('tbody tr')!;
        expect(row.textContent).toContain('audit.action.role.delete: helpers');
    });
});

describe('on a phone', () => {
    beforeEach(() => {
        vi.stubGlobal(
            'matchMedia',
            vi.fn(() => ({
                matches: true,
                addEventListener: () => {},
                removeEventListener: () => {},
            })),
        );
    });
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('turns the role matrix round: one role chosen, one box per permission, all of them tab stops', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        const pick = document.querySelector<HTMLSelectElement>('#role-pick')!;
        expect(pick.value).toBe('3');
        expect(document.querySelector('table')).toBeNull();
        expect(boxes()).toHaveLength(3);
        expect(boxes().map((b) => b.disabled)).toEqual([false, true, false]);
        expect(boxes().every((b) => b.tabIndex === 0)).toBe(true);

        boxes()[2].click();
        flushSync();
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent?.trim() === 'roles.save')!
            .click();
        await answered();
        expect(inertia.router.put.mock.calls[0]).toEqual([
            '/roles/3',
            { permissions: ['users.view', 'audit.view'] },
            expect.anything(),
        ]);

        pick.value = '1';
        pick.dispatchEvent(new Event('change', { bubbles: true }));
        flushSync();
        // A built-in role is fixed: no box, a mark that says "set" or "missing" for each permission.
        expect(boxes()).toHaveLength(0);
        expect(
            [...document.querySelectorAll('[role="img"]')].map((m) =>
                m.getAttribute('aria-label'),
            ),
        ).toEqual([
            'roles.fixed_granted',
            'roles.fixed_granted',
            'roles.fixed_granted',
        ]);
    });

    it('says which other roles hold changes that are not saved yet', async () => {
        await render(Roles, {
            groups,
            roles,
            grantable: ['users.view', 'audit.view'],
        });

        expect(document.querySelector('[role="status"]')).toBeNull();
        boxes()[2].click();
        flushSync();
        // The role on view is the changed one: nothing else to say.
        expect(document.querySelector('[role="status"]')).toBeNull();
        expect(
            [...document.querySelectorAll('#role-pick option')].map((o) =>
                o.textContent?.trim(),
            ),
        ).toContain('roles.unsaved_option');

        const pick = document.querySelector<HTMLSelectElement>('#role-pick')!;
        pick.value = '2';
        pick.dispatchEvent(new Event('change', { bubbles: true }));
        flushSync();
        expect(
            document.querySelector('[role="status"]')?.textContent,
        ).toContain('roles.unsaved_others');
    });

    it('draws an account as a line: name, identifier and sign-in, role and lock as tags', async () => {
        await render(
            Users,
            {
                users: [
                    { ...accounts[0], locked_at: '2026-01-01' },
                    { ...accounts[1], display_name: 'Bob', role: null },
                ],
                pager,
            },
            { permissions: [] },
        );

        const lines = [...document.querySelectorAll('ul.tr-cards--lines > li')];
        expect(lines).toHaveLength(2);
        expect(lines[0].textContent).toContain('alice');
        expect(lines[0].textContent).toContain('users.you');
        expect(lines[0].textContent).toContain('users.local_only');
        expect(lines[0].querySelector('.tr-tag--bad')?.textContent).toContain(
            'users.locked',
        );
        expect(lines[1].textContent).toContain('Example');
        expect(lines[1].textContent).toContain('users.no_role');
        expect(lines[1].querySelector('.tr-tag--bad')).toBeNull();
    });

    it('draws an audit entry as one line that opens its details, the tag only for a refusal', async () => {
        await render(Audit, {
            entries: [
                {
                    id: 5,
                    at: '2026-01-02T10:00:00+00:00',
                    who: 'Alice',
                    source: 'cli',
                    action: 'user.lock',
                    subject: 'bob',
                    outcome: 'denied',
                },
                {
                    id: 6,
                    at: '2026-01-02T11:00:00+00:00',
                    who: 'Alice',
                    source: 'ui',
                    action: 'user.lock',
                    subject: 'bob',
                    outcome: 'done',
                },
            ],
            total: 2,
            newer: null,
            older: null,
            filters: { period: '7d', source: 'all', who: null, q: null },
            people: [],
        });

        const toggles = [
            ...document.querySelectorAll<HTMLButtonElement>('.tr-line-toggle'),
        ];
        expect(toggles).toHaveLength(2);
        expect(toggles.map((b) => b.getAttribute('aria-expanded'))).toEqual([
            'false',
            'false',
        ]);
        expect(document.querySelectorAll('.tr-card .tr-tag--bad')).toHaveLength(
            1,
        );
        expect(document.querySelector('ul.tr-cards--lines')).not.toBeNull();

        toggles[0].click();
        flushSync();
        expect(toggles[0].getAttribute('aria-expanded')).toBe('true');
        expect(document.querySelector('#audit-details-5')).not.toBeNull();
        expect(document.querySelector('#audit-details-6')).toBeNull();
    });
});
