// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { InvitationRow } from '@/lib/invitations';
import { resetThrottledNotice } from '@/lib/throttled';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/users' },
    router: { post: vi.fn(), visit: vi.fn(), reload: vi.fn() },
}));
const passkeys = vi.hoisted(() => ({
    register: vi.fn(async (_options?: unknown): Promise<unknown> => ({})),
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
vi.mock('@laravel/passkeys', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    Passkeys: passkeys,
}));

const { default: Invitations } = await import('./Invitations.svelte');
const { default: RecoveryInvitation } =
    await import('./RecoveryInvitation.svelte');
const { default: FirstFactorStep } = await import('./FirstFactorStep.svelte');

// 43 characters of base64url, as a real token, but plainly made up.
const TOKEN = 'EXAMPLE_invitation_token_' + '0'.repeat(18);
const URL_WITH_TOKEN = `https://tesserarr.example.org/invite#${TOKEN}`;
const NOW = new Date('2026-11-27T12:00:00Z');

let app: ReturnType<typeof mount> | undefined;

const settle = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((r) => setTimeout(r, 0));
        await tick();
    }
    flushSync();
};

async function render(
    component: unknown,
    props: Record<string, unknown>,
    shared: Record<string, unknown> = {},
) {
    // No translations: every text shows its key.
    inertia.page.props = { translations: {}, errors: {}, ...shared };
    app = mount(component as Component<Record<string, unknown>>, {
        target: document.body,
        props,
    });
    flushSync();
    await tick();
}

function row(id: number, extra: Partial<InvitationRow> = {}): InvitationRow {
    return {
        id,
        kind: 'access',
        note: `Note ${id}`,
        expires_at: '2026-12-04T12:00:00Z',
        created_at: '2026-11-27T12:00:00Z',
        created_by: 'Alex',
        via: 'ui',
        for_user: null,
        ...extra,
    };
}

const list = (extra: Record<string, unknown> = {}) => ({
    invitations: [],
    canCreate: true,
    canRevoke: true,
    now: () => NOW,
    ...extra,
});

function button(text: string): HTMLButtonElement {
    const found = [...document.querySelectorAll('button')].find(
        (b) => b.textContent?.trim() === text,
    );
    if (!found) {
        throw new Error(`no button ${text}`);
    }

    return found;
}

function fill(selector: string, value: string): void {
    const input = document.querySelector<HTMLInputElement>(selector)!;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    flushSync();
}

const answer = (status: number, body: unknown = {}) =>
    vi.fn(
        async () =>
            new Response(status === 204 ? null : JSON.stringify(body), {
                status,
            }),
    );

const created = (mail?: string) =>
    answer(201, { invitation: row(5), url: URL_WITH_TOKEN, mail });

async function createOne(): Promise<void> {
    button('invitations.invite').click();
    await settle();
    document
        .querySelector<HTMLFormElement>('form#invitation-form')!
        .requestSubmit();
    await settle();
}

const email = 'form#invitation-form input[type="email"]';

beforeEach(() => {
    document.body.innerHTML = '';
    resetThrottledNotice();
    passkeys.register.mockReset();
    passkeys.register.mockResolvedValue({});
    inertia.router.visit.mockReset();
    inertia.router.post.mockReset();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
        app = undefined;
    }
    vi.unstubAllGlobals();
});

describe('Invitations: what the list and the detail say', () => {
    it('names an invitation without a note, one that expired and one with a day left', async () => {
        await render(
            Invitations,
            list({
                invitations: [
                    row(1, { note: null, expires_at: '2026-11-26T12:00:00Z' }),
                    row(2, {
                        expires_at: '2026-11-28T11:00:00Z',
                        created_by: null,
                        via: 'cli',
                        created_at: null,
                    }),
                ],
            }),
        );

        const rows = document.querySelectorAll('tbody tr');
        expect(rows[0].textContent).toContain('invitations.no_note');
        expect(rows[0].textContent).toContain('invitations.expired');
        expect(rows[1].textContent).toContain('invitations.left_one');
        expect(rows[1].textContent).not.toContain('Alex');
    });

    it('takes back the question to revoke, and keeps the row when the server refuses', async () => {
        const fetchMock = answer(403);
        vi.stubGlobal('fetch', fetchMock);
        await render(Invitations, list({ invitations: [row(1)] }));
        document.querySelector<HTMLButtonElement>('tbody tr button')!.click();
        await settle();

        button('invitations.detail.revoke').click();
        await settle();
        button('invitations.cancel').click();
        await settle();
        expect(fetchMock).not.toHaveBeenCalled();
        expect(button('invitations.detail.revoke')).toBeTruthy();

        button('invitations.detail.revoke').click();
        await settle();
        button('invitations.detail.revoke_now').click();
        await settle();

        expect(document.body.textContent).toContain('invitations.error.denied');
        expect(document.querySelectorAll('tbody tr')).toHaveLength(1);
    });

    it('drops a row that was gone already, and says nothing of its own for a rate limit', async () => {
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce(new Response('{}', { status: 429 }))
            .mockResolvedValue(new Response('{}', { status: 404 }));
        vi.stubGlobal('fetch', fetchMock);
        await render(Invitations, list({ invitations: [row(1)] }));
        document.querySelector<HTMLButtonElement>('tbody tr button')!.click();
        await settle();
        button('invitations.detail.revoke').click();
        await settle();

        button('invitations.detail.revoke_now').click();
        await settle();
        expect(document.querySelector('.tr-error')).toBeNull();
        expect(document.querySelectorAll('tbody tr')).toHaveLength(1);

        button('invitations.detail.revoke_now').click();
        await settle();
        expect(document.querySelectorAll('tbody tr')).toHaveLength(0);
    });
});

describe('Invitations: making one', () => {
    it('offers the mail settings only to who may change settings', async () => {
        await render(Invitations, list(), {
            permissions: ['settings.manage'],
        });
        button('invitations.invite').click();
        await settle();

        expect(
            document.querySelector('a[href="/settings/mail"]'),
        ).not.toBeNull();
    });

    it('asks for a key only with an address, and sends address and key', async () => {
        const fetchMock = created('encrypted');
        vi.stubGlobal('fetch', fetchMock);
        await render(Invitations, list());
        button('invitations.invite').click();
        await settle();
        expect(document.querySelector('a[href="/settings/mail"]')).toBeNull();
        expect(document.querySelector('#invitation-key')).toBeNull();

        fill(email, 'sam@example.org');
        fill('#invitation-key', 'a public key');
        document
            .querySelector<HTMLFormElement>('form#invitation-form')!
            .requestSubmit();
        await settle();

        const init = (fetchMock.mock.calls[0] as unknown[])[1] as RequestInit;
        expect(JSON.parse(init.body as string)).toEqual({
            days: 7,
            email: 'sam@example.org',
            pgp_public_key: 'a public key',
        });
        const note = [...document.querySelectorAll('[role="status"]')].find(
            (p) => p.textContent === 'invitations.mail.encrypted',
        );
        expect(note?.className).toBe('tr-sub');
    });

    it('warns when the mail did not go out', async () => {
        vi.stubGlobal('fetch', created('withheld'));
        await render(Invitations, list());
        await createOne();

        const note = [...document.querySelectorAll('[role="status"]')].find(
            (p) => p.textContent === 'invitations.mail.withheld',
        );
        expect(note?.className).toBe('tr-field-error');
    });

    it('shows the errors of the fields at the fields, and opens the key section for a bad key', async () => {
        vi.stubGlobal(
            'fetch',
            answer(422, {
                errors: {
                    days: ['Too long.'],
                    email: ['Not an address.'],
                    note: ['Too long a note.'],
                    pgp_public_key: ['Not a key.'],
                },
            }),
        );
        await render(Invitations, list());
        button('invitations.invite').click();
        await settle();
        fill(email, 'sam@example.org');
        document
            .querySelector<HTMLFormElement>('form#invitation-form')!
            .requestSubmit();
        await settle();

        const text = document.querySelector(
            'form#invitation-form',
        )!.textContent;
        expect(text).toContain('Not an address.');
        expect(text).toContain('Too long a note.');
        expect(text).toContain('Too long.');
        expect(text).toContain('Not a key.');
        expect(document.querySelector('details')!.open).toBe(true);
        expect(
            document
                .querySelector('#invitation-key')
                ?.getAttribute('aria-invalid'),
        ).toBe('true');
    });

    it('closes without making one, and reports nothing of its own for a rate limit', async () => {
        vi.stubGlobal('fetch', answer(429));
        await render(Invitations, list());
        await createOne();

        expect(document.querySelector('.tr-error')).toBeNull();
        expect(document.querySelector('form#invitation-form')).not.toBeNull();

        button('invitations.cancel').click();
        await settle();
        expect(document.querySelector('form#invitation-form')).toBeNull();
    });

    it('keeps the copy button as it was when the clipboard refuses', async () => {
        vi.stubGlobal('fetch', created());
        await render(
            Invitations,
            list({
                copy: vi.fn(async () => {
                    throw new Error('denied');
                }),
            }),
        );
        await createOne();

        button('invitations.copy').click();
        await settle();

        expect(button('invitations.copy')).toBeTruthy();
        expect(document.body.textContent).not.toContain('invitations.copied');
    });
});

describe('the focus after a link dialog', () => {
    const close = async () => {
        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();
    };

    // A browser takes the focus from a button that is disabled or removed; jsdom does not.
    const pressAndLose = (pressed: HTMLButtonElement) => {
        pressed.focus();
        pressed.click();
        pressed.blur();
    };

    it('goes to Invite after the link of a new invitation', async () => {
        vi.stubGlobal('fetch', created());
        await render(Invitations, list());
        pressAndLose(button('invitations.invite'));
        await settle();
        document
            .querySelector<HTMLFormElement>('form#invitation-form')!
            .requestSubmit();
        await settle();
        await close();

        expect(document.activeElement).toBe(button('invitations.invite'));
    });

    it('goes back to the button that made a recovery link', async () => {
        vi.stubGlobal(
            'fetch',
            answer(201, {
                invitation: row(8, { kind: 'recovery' }),
                url: URL_WITH_TOKEN,
            }),
        );
        await render(RecoveryInvitation, { userId: 42, name: 'Sam' });
        pressAndLose(button('invitations.recovery.issue'));
        await settle();
        await close();

        expect(document.activeElement).toBe(
            button('invitations.recovery.issue'),
        );
    });
});

describe('RecoveryInvitation: copying and mail', () => {
    async function issue(
        props: Record<string, unknown> = {},
        mail?: string,
    ): Promise<ReturnType<typeof vi.fn>> {
        const fetchMock = answer(201, {
            invitation: row(8, { kind: 'recovery' }),
            url: URL_WITH_TOKEN,
            mail,
        });
        vi.stubGlobal('fetch', fetchMock);
        await render(RecoveryInvitation, {
            hasAddress: true,
            userId: 42,
            name: 'Sam',
            ...props,
        });
        if (mail !== undefined) {
            document
                .querySelector<HTMLInputElement>('input[type="checkbox"]')!
                .click();
            flushSync();
        }
        button('invitations.recovery.issue').click();
        await settle();

        return fetchMock;
    }

    it('copies the link and says so', async () => {
        const copy = vi.fn(async () => {});
        await issue({ copy });

        button('invitations.copy').click();
        await settle();

        expect(copy).toHaveBeenCalledWith(URL_WITH_TOKEN);
        expect(button('invitations.copied')).toBeTruthy();
    });

    it('keeps the copy button as it was when the clipboard refuses', async () => {
        await issue({
            copy: vi.fn(async () => {
                throw new Error('denied');
            }),
        });

        button('invitations.copy').click();
        await settle();

        expect(button('invitations.copy')).toBeTruthy();
    });

    it('also sends the link to the account when asked, and says what became of it', async () => {
        const fetchMock = await issue({}, 'plain');

        const init = (fetchMock.mock.calls[0] as unknown[])[1] as RequestInit;
        expect(JSON.parse(init.body as string)).toEqual({
            days: 1,
            user: 42,
            send_mail: true,
        });
        expect(
            [...document.querySelectorAll('[role="status"]')].some(
                (p) => p.textContent === 'invitations.mail.plain',
            ),
        ).toBe(true);
    });

    it('warns when that mail did not go out, and forgets the link on close', async () => {
        await issue({}, 'no_address');

        const note = [...document.querySelectorAll('[role="status"]')].find(
            (p) => p.textContent === 'invitations.mail.no_address',
        );
        expect(note?.className).toBe('tr-field-error');
        document
            .querySelector<HTMLButtonElement>('[data-dialog-close]')!
            .click();
        await settle();
        expect(document.body.textContent).not.toContain(TOKEN);
    });

    it('says nothing of its own for a rate limit', async () => {
        vi.stubGlobal('fetch', answer(429));
        await render(RecoveryInvitation, { userId: 42, name: 'Sam' });

        button('invitations.recovery.issue').click();
        await settle();

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });
});

describe('FirstFactorStep: password and passkey', () => {
    const props = {
        invitation: 7,
        methods: ['passkey', 'password'],
        needsUsername: true,
    };
    const username = 'input[autocomplete="username"]';
    const submit = () =>
        document.querySelector<HTMLButtonElement>('button[type="submit"]')!;

    async function choosePassword(): Promise<void> {
        const radios =
            document.querySelectorAll<HTMLButtonElement>('[role="radio"]');
        radios[1].click();
        flushSync();
    }

    it('needs a username of three characters and two equal passwords', async () => {
        await render(FirstFactorStep, props);
        await choosePassword();
        const passwords = () =>
            document.querySelectorAll<HTMLInputElement>(
                'input[autocomplete="new-password"]',
            );

        // Equal passwords first: only then does the button depend on the name alone.
        for (const field of passwords()) {
            field.value = 'long enough';
            field.dispatchEvent(new Event('input', { bubbles: true }));
        }
        fill(username, 'ki');
        expect(submit().disabled).toBe(true);
        fill(username, ' ki ');
        expect(submit().disabled).toBe(true);
        fill(username, ' kim ');
        expect(submit().disabled).toBe(false);
        passwords()[1].value = 'different';
        passwords()[1].dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        expect(submit().disabled).toBe(true);
        passwords()[1].value = 'long enough';
        passwords()[1].dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();
        expect(submit().disabled).toBe(false);

        submit().form!.requestSubmit();
        await settle();

        expect(inertia.router.post).toHaveBeenCalledWith(
            '/invite/7/password',
            {
                username: 'kim',
                password: 'long enough',
                password_confirmation: 'long enough',
            },
            expect.anything(),
        );
        inertia.router.post.mock.calls[0][2].onFinish();
        flushSync();
        expect(submit().disabled).toBe(false);
        expect(passkeys.register).not.toHaveBeenCalled();
    });

    it('sends no username for an account that has one, and goes where the answer says', async () => {
        passkeys.register.mockResolvedValue({ redirect: '/welcome' });
        await render(FirstFactorStep, {
            ...props,
            methods: ['passkey'],
            needsUsername: false,
        });
        expect(document.querySelector(username)).toBeNull();

        submit().form!.requestSubmit();
        await settle();

        expect(passkeys.register.mock.calls[0]).toEqual([
            {
                name: 'redeem.passkey_name',
                routes: {
                    options: '/invite/7/passkey/options',
                    submit: '/invite/7/passkey',
                },
            },
        ]);
        expect(inertia.router.visit).toHaveBeenCalledWith('/welcome');
    });

    it('puts the username into the options request and goes home without a redirect', async () => {
        await render(FirstFactorStep, props);
        fill(username, 'kim b');

        submit().form!.requestSubmit();
        await settle();

        expect(passkeys.register.mock.calls[0][0]).toMatchObject({
            routes: {
                options: '/invite/7/passkey/options?username=kim%20b',
            },
        });
        expect(inertia.router.visit).toHaveBeenCalledWith('/');
    });

    it('shows the errors of the server at their fields', async () => {
        await render(FirstFactorStep, props, {
            errors: {
                username: 'Taken.',
                password: 'Too short.',
                credential: 'No passkey.',
            },
        });
        await choosePassword();

        expect(document.body.textContent).toContain('Taken.');
        expect(document.body.textContent).toContain('Too short.');
        expect(
            document.querySelector('p.tr-error[role="alert"]')?.textContent,
        ).toBe('No passkey.');
    });

    it('starts with the only method offered', async () => {
        await render(FirstFactorStep, {
            ...props,
            methods: ['password'],
        });

        expect(
            document.querySelectorAll('input[autocomplete="new-password"]'),
        ).toHaveLength(2);
        expect(submit().textContent?.trim()).toBe('redeem.create_account');
    });
});
