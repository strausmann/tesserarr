// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushSync, mount, tick, unmount } from 'svelte';
import type { Component } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/' } as {
        props: Record<string, unknown>;
        url: string;
    },
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

// The confirmation of security changes (task 11) has its own tests
// (lib/confirmation.test.ts); here it is always given.
vi.mock('@/lib/confirmation.svelte', () => ({
    ensureConfirmed: vi.fn(async () => true),
}));
vi.mock('@inertiajs/svelte', async (original) => ({
    ...(await original<Record<string, unknown>>()),
    page: (await import('./mail-page.test-support.svelte')).page,
    router: inertia.router,
}));
const { page: reactivePage } = await import('./mail-page.test-support.svelte');
inertia.page = reactivePage;

const { default: Mail } = await import('./Mail.svelte');

let app: ReturnType<typeof mount> | undefined;

const account = {
    transport: null,
    state: 'unconfigured',
    from_address: null,
    from_name: null,
    smtp: {
        host: null,
        port: null,
        encryption: null,
        username: null,
        password_set: false,
    },
    jmap: { session_url: null, auth: null, issuer: null, expires_at: null },
};

const discovered = (registers: boolean) => ({
    account,
    pending: {
        step: 'discovered',
        discovery: 'shown-mark',
        address: 'tesserarr@example.org',
        name: null,
        session_url: 'https://mail.example.org/jmap/session',
        source: 'manual',
        methods: ['device', 'token', 'password'],
        issuer: 'https://mail.example.org',
        registers,
        device: null,
    },
    policy: { without_key: 'send_plain', allow_private_hosts: false },
    callback_url: 'https://tesserarr.example.org/admin/mail/oauth/callback',
    own_address: true,
});

const props = (verification: string | null, complete: string | null) => ({
    account,
    pending: {
        step: 'device',
        address: 'tesserarr@example.org',
        name: null,
        session_url: 'https://mail.example.org/jmap/session',
        source: 'manual',
        methods: ['device', 'token', 'password'],
        issuer: 'https://mail.example.org',
        registers: true,
        device: {
            user_code: 'WDJB-MJHT',
            verification_uri: verification,
            verification_uri_complete: complete,
            expires_at: '2026-12-01T10:30:00+00:00',
            interval: 5,
        },
    },
    policy: { without_key: 'send_plain', allow_private_hosts: false },
    callback_url: 'https://tesserarr.example.org/admin/mail/oauth/callback',
    own_address: true,
});

async function render(
    p: Record<string, unknown>,
    errors: Record<string, string> = {},
) {
    inertia.page.props = { translations: {}, errors };
    app = mount(Mail as Component<Record<string, unknown>>, {
        target: document.body,
        props: p,
    });
    flushSync();
    await tick();
}

const links = () =>
    [...document.querySelectorAll('a')].map((a) => a.getAttribute('href'));

beforeEach(() => {
    document.body.innerHTML = '';
    inertia.router.post.mockReset();
    vi.useFakeTimers();
    vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
    if (app) {
        void unmount(app);
    }
    app = undefined;
    vi.useRealTimers();
});

describe('Mail settings page', () => {
    it('keeps the token section open while its secret is typed, or the refusal would sit in a closed section', async () => {
        await render(discovered(true));
        const section = [...document.querySelectorAll('details')].at(-1)!;
        section.open = true;
        section.dispatchEvent(new Event('toggle'));
        const secret = section.querySelector<HTMLInputElement>(
            'input[type="password"]',
        )!;

        secret.value = 'a-token';
        secret.dispatchEvent(new Event('input', { bubbles: true }));
        flushSync();

        expect(section.open).toBe(true);
    });

    it('shows the long choices of the policy as rows on a phone, and no other choice', async () => {
        await render(props(null, null));

        const rows = document.querySelectorAll('.tr-seg--rows');
        expect(rows).toHaveLength(1);
        expect(rows[0]!.getAttribute('aria-labelledby')).toBe(
            'without-key-label',
        );
    });

    it('links the sign-in page of the mail server, the complete one first', async () => {
        await render(
            props(
                'https://mail.example.org/device',
                'https://mail.example.org/device?user_code=WDJB-MJHT',
            ),
        );

        expect(links()).toContain(
            'https://mail.example.org/device?user_code=WDJB-MJHT',
        );
        expect(document.body.textContent).toContain('WDJB-MJHT');
    });

    it.each([
        'javascript:alert(1)',
        'JavaScript:alert(1)',
        'data:text/html,x',
        'http://mail.example.org/device',
        '/device',
    ])('renders no link for %s', async (unsafe) => {
        await render(props(unsafe, unsafe));

        expect(
            links().filter(
                (href) => href !== null && !href.startsWith('https://'),
            ),
        ).toEqual([]);
        expect(document.body.innerHTML).not.toContain(unsafe);
    });

    it('falls back to the plain sign-in page when only the complete one is unsafe', async () => {
        await render(
            props('https://mail.example.org/device', 'javascript:alert(1)'),
        );

        expect(links()).toContain('https://mail.example.org/device');
        expect(document.body.innerHTML).not.toContain('javascript:');
    });

    it('asks for the client id of a device sign-in when the server registers no clients', async () => {
        await render(discovered(false));
        const start = [...document.querySelectorAll('button')].find(
            (b) => b.textContent?.trim() === 'mail_settings.device.start',
        ) as HTMLButtonElement;
        const field = [...document.querySelectorAll('input')].find((i) =>
            i.labels?.[0]?.textContent?.includes(
                'mail_settings.field.client_id',
            ),
        ) as HTMLInputElement;

        expect(field).toBeDefined();
        expect(start.disabled).toBe(true);
        field.value = 'tesserarr-device';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await tick();
        start.click();

        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/mail/device',
            { client_id: 'tesserarr-device', discovery: 'shown-mark' },
            expect.anything(),
        );
    });

    it('sends the smtp user name as smtp_username, a name that is never flashed back', async () => {
        inertia.router.put.mockReset();
        await render({
            ...discovered(true),
            pending: null,
            account: {
                ...account,
                transport: 'smtp',
                state: 'ready',
                from_address: 'tesserarr@example.org',
                smtp: {
                    host: 'smtp.example.org',
                    port: 587,
                    encryption: 'starttls',
                    username: 'sender@example.org',
                    password_set: true,
                },
            },
        });
        const save = [...document.querySelectorAll('button')].find(
            (b) => b.textContent?.trim() === 'mail_settings.smtp.save',
        ) as HTMLButtonElement;
        save.click();

        await vi.waitFor(() => expect(inertia.router.put).toHaveBeenCalled());
        expect(inertia.router.put).toHaveBeenCalledWith(
            '/settings/mail/smtp',
            expect.objectContaining({
                smtp_username: 'sender@example.org',
                host: 'smtp.example.org',
                port: 587,
            }),
            expect.anything(),
        );
        expect(inertia.router.put.mock.calls[0][1]).not.toHaveProperty(
            'username',
        );
    });

    it('asks for the stored smtp password again once the server changes', async () => {
        await render({
            ...discovered(true),
            pending: null,
            account: {
                ...account,
                transport: 'smtp',
                state: 'ready',
                from_address: 'tesserarr@example.org',
                smtp: {
                    host: 'smtp.example.org',
                    port: 587,
                    encryption: 'starttls',
                    username: 'tesserarr',
                    password_set: true,
                },
            },
        });
        const field = (label: string) =>
            [...document.querySelectorAll('input')].find((i) =>
                i.labels?.[0]?.textContent?.includes(label),
            ) as HTMLInputElement;
        const password = field('mail_settings.field.password');

        expect(password.required).toBe(false);
        expect(document.body.textContent).toContain(
            'mail_settings.hint.password_kept',
        );
        const host = field('mail_settings.field.host');
        host.value = 'smtp.example.net';
        host.dispatchEvent(new Event('input', { bubbles: true }));
        await tick();

        expect(password.required).toBe(true);
        expect(document.body.textContent).toContain(
            'mail_settings.hint.password_required',
        );
    });

    it('names the mailer that sends instead of the account on this page', async () => {
        await render({ ...discovered(true), mailer_override: 'smtp' });
        expect(document.getElementById('mail-override')?.textContent).toBe(
            'mail_settings.override',
        );
        void unmount(app!);

        await render({ ...discovered(true), mailer_override: null });
        expect(document.getElementById('mail-override')).toBeNull();
    });

    it('registers by itself when the server allows it', async () => {
        await render(discovered(true));
        const start = [...document.querySelectorAll('button')].find(
            (b) => b.textContent?.trim() === 'mail_settings.device.start',
        ) as HTMLButtonElement;
        start.click();

        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/mail/device',
            { discovery: 'shown-mark' },
            expect.anything(),
        );
        expect(
            [...document.querySelectorAll('input')].some((i) =>
                i.labels?.[0]?.textContent?.includes(
                    'mail_settings.field.client_id',
                ),
            ),
        ).toBe(false);
    });

    it('opens the client id field when the server refused to register a client, and sends the typed id', async () => {
        inertia.router.post.mockReset();
        await render(discovered(true), {
            client_id:
                'The mail server does not let Tesserarr register a client.',
        });
        const field = [...document.querySelectorAll('input')].find((i) =>
            i.labels?.[0]?.textContent?.includes(
                'mail_settings.field.client_id',
            ),
        ) as HTMLInputElement;
        const start = [...document.querySelectorAll('button')].find(
            (b) => b.textContent?.trim() === 'mail_settings.device.start',
        ) as HTMLButtonElement;

        expect(field).toBeDefined();
        expect(document.body.textContent).toContain(
            'The mail server does not let Tesserarr register a client.',
        );
        expect(start.disabled).toBe(true);
        field.value = 'tesserarr-device';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await tick();
        start.click();

        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        expect(inertia.router.post).toHaveBeenCalledWith(
            '/settings/mail/device',
            { client_id: 'tesserarr-device', discovery: 'shown-mark' },
            expect.anything(),
        );
    });

    it('keeps the client id field open when the typed id fails at the device sign-in', async () => {
        inertia.router.post.mockReset();
        await render(discovered(true), {
            client_id:
                'The mail server does not let Tesserarr register a client.',
        });
        // The next answer carries another error key: the field must not disappear.
        inertia.page.props = {
            translations: {},
            errors: { device: 'The server did not accept the client.' },
        };
        await tick();
        await tick();

        expect(
            [...document.querySelectorAll('input')].some((i) =>
                i.labels?.[0]?.textContent?.includes(
                    'mail_settings.field.client_id',
                ),
            ),
        ).toBe(true);
    });

    it('forgets a refused registration when another mail server is discovered', async () => {
        inertia.router.post.mockReset();
        await render(discovered(true), {
            client_id:
                'The mail server does not let Tesserarr register a client.',
        });
        const hasField = () =>
            [...document.querySelectorAll('input')].some((i) =>
                i.labels?.[0]?.textContent?.includes(
                    'mail_settings.field.client_id',
                ),
            );
        expect(hasField()).toBe(true);

        document
            .querySelector('form')!
            .dispatchEvent(
                new Event('submit', { cancelable: true, bubbles: true }),
            );
        await vi.waitFor(() => expect(inertia.router.post).toHaveBeenCalled());
        await tick();

        expect(hasField()).toBe(false);
    });
});

describe('the poll of a device sign-in', () => {
    it('adds its own refusal to the messages that stand', async () => {
        await render(props(null, null), { without_key: 'Choose one.' });

        await vi.advanceTimersByTimeAsync(5_000);
        const [url, , options] = inertia.router.post.mock.calls[0]!;
        const next = { props: { errors: { device: 'Expired.' } } };
        options.onBeforeUpdate(next);

        expect(url).toBe('/settings/mail/device/poll');
        expect(next.props.errors).toEqual({
            without_key: 'Choose one.',
            device: 'Expired.',
        });
    });
});
