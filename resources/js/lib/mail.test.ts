// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import type { MailAccount } from './mail';
import {
    mailState,
    pollDelay,
    safeHttpsUrl,
    smtpPasswordNeeded,
    sourceLabel,
} from './mail';

const account = (over: Partial<MailAccount>): MailAccount => ({
    transport: 'jmap',
    state: 'ready',
    from_address: 'tesserarr@example.org',
    from_name: null,
    smtp: {
        host: null,
        port: null,
        encryption: null,
        username: null,
        password_set: false,
    },
    jmap: { session_url: null, auth: 'oauth', issuer: null, expires_at: null },
    ...over,
});

describe('mail settings', () => {
    it('calls an account without a transport not set up', () => {
        expect(mailState(account({ transport: null, state: 'ready' }))).toBe(
            'unconfigured',
        );
        expect(mailState(account({ state: 'reauth_required' }))).toBe(
            'reauth_required',
        );
        expect(mailState(account({}))).toBe('ready');
    });

    it('polls at the server interval, never faster than a second or slower than a minute', () => {
        expect(pollDelay({ interval: 5 })).toBe(5000);
        expect(pollDelay({ interval: 0 })).toBe(1000);
        expect(pollDelay({ interval: 600 })).toBe(60000);
        expect(pollDelay({ interval: Number.NaN })).toBe(5000);
    });

    it('names the source of the session and falls back to manual', () => {
        expect(sourceLabel('srv')).toBe('mail_settings.source.srv');
        expect(sourceLabel('well-known')).toBe(
            'mail_settings.source.well-known',
        );
        expect(sourceLabel(null)).toBe('mail_settings.source.manual');
        expect(sourceLabel('<script>')).toBe('mail_settings.source.manual');
    });

    it('lets only absolute https urls through as link targets', () => {
        expect(
            safeHttpsUrl('https://mail.example.org/device?user_code=A'),
        ).toBe('https://mail.example.org/device?user_code=A');
        for (const unsafe of [
            'javascript:alert(1)',
            'JAVASCRIPT:alert(1)',
            'data:text/html,x',
            'http://mail.example.org/device',
            '/device',
            '//mail.example.org/device',
            'https://user:pw@mail.example.org/',
            ' https://mail.example.org/',
            'not a url',
            '',
            null,
            undefined,
        ]) {
            expect(safeHttpsUrl(unsafe), String(unsafe)).toBeNull();
        }
    });
});

describe('smtpPasswordNeeded', () => {
    const stored = {
        host: 'smtp.example.org',
        port: 587,
        encryption: 'starttls' as const,
        username: 'tesserarr',
        password_set: true,
    };
    const form = {
        host: 'smtp.example.org',
        port: '587',
        encryption: 'starttls' as const,
        username: 'tesserarr',
    };

    it.each([
        ['nothing changed', {}, false],
        ['the server in capitals', { host: 'SMTP.example.org' }, false],
        ['stronger encryption', { encryption: 'tls' as const }, false],
        ['no user name, so no password', { username: '' }, false],
        ['another server', { host: 'smtp.example.net' }, true],
        ['another port', { port: '25' }, true],
        ['another user name', { username: 'somebody' }, true],
        ['weaker encryption', { encryption: 'auto' as const }, true],
    ])('%s', (_name, change, needed) => {
        expect(smtpPasswordNeeded(stored, { ...form, ...change })).toBe(needed);
    });

    it('asks for nothing without a stored password', () => {
        expect(
            smtpPasswordNeeded(
                { ...stored, password_set: false },
                { ...form, host: 'smtp.example.net' },
            ),
        ).toBe(false);
    });
});
