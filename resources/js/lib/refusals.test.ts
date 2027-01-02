// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { dismissRefusals, showRefusal, watchRefusals } from './refusals';
import { clearRefusals, refusals } from './refusals.svelte';

type Handler = (event: CustomEvent) => void;

const handlers: Record<string, Handler> = {};
let stop: () => void;
/** The ids of what was brought into sight. */
let revealed: string[] = [];

const router = {
    on: (type: string, handler: Handler) => {
        handlers[type] = handler;

        return () => delete handlers[type];
    },
} as never;

const emit = (type: string, detail: unknown) =>
    handlers[type]?.(new CustomEvent(type, { detail }));

const settle = () => vi.runAllTimersAsync();

/** A visit the person starts, refused with `errors` once the page has drawn `html`. */
async function refused(
    errors: Record<string, unknown>,
    after: () => void = () => {},
    async = false,
): Promise<void> {
    emit('start', { visit: { id: 'v', async } });
    after();
    emit('error', { errors, visitId: 'v' });
    await settle();
}

const byId = <T extends HTMLElement = HTMLElement>(id: string) =>
    document.getElementById(id) as T;

function send(id: string): void {
    byId<HTMLFormElement>(id).dispatchEvent(
        new Event('submit', { bubbles: true, cancelable: true }),
    );
}

const form = (id: string, field: string, message = '') => `
    <form id="${id}">
        <input id="${field}" ${message ? `aria-invalid="true" aria-describedby="${field}-error"` : ''}>
        ${message ? `<p id="${field}-error">${message}</p>` : ''}
        <button id="${id}-go">Send</button>
    </form>`;

beforeEach(() => {
    vi.useFakeTimers();
    revealed = [];
    Element.prototype.scrollIntoView = function (this: Element) {
        revealed.push(this.id);
    };
    clearRefusals();
    stop = watchRefusals(router);
});

afterEach(() => {
    stop();
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('a refused form', () => {
    it('gets the focus on the first refused field of the form it was sent from', async () => {
        document.body.innerHTML =
            form('a', 'one', 'Name taken') + form('b', 'two', 'Too short');
        send('b');

        await refused({ x: 'Too short', y: 'Name taken' });

        expect(document.activeElement?.id).toBe('two');
        expect(revealed).toContain('two');
        expect(refusals.shown).toEqual([]);
        // The other form's message is read by no field that was entered.
        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('is entered again when it had the focus, so its message is read again', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        byId('one').focus();
        send('a');
        let entered = 0;
        byId('one').addEventListener('focus', () => entered++);

        await refused({ name: 'Name taken' });

        expect(entered).toBe(1);
    });

    it('leaves the focus of a person who went on to type in another field', async () => {
        document.body.innerHTML =
            form('a', 'one', 'Name taken') + '<input id="other">';
        send('a');

        await refused({ name: 'Name taken' }, () => byId('other').focus());

        expect(document.activeElement?.id).toBe('other');
        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('is not moved to by a button on the page itself', async () => {
        document.body.innerHTML =
            form('a', 'one', 'Name taken') +
            '<button id="free">Remove</button>';
        byId('free').focus();
        byId('free').click();

        await refused({ name: 'Name taken' });

        expect(document.activeElement?.id).toBe('free');
        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('reads the message out when the refused field cannot take the focus', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        byId<HTMLInputElement>('one').disabled = true;
        send('a');

        await refused({ name: 'Name taken' });

        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('is not moved to by a background request, which still says what was refused', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        send('a');

        await refused({ name: 'Name taken' }, () => {}, true);

        expect(document.activeElement).toBe(document.body);
        expect(refusals.spoken).toEqual(['Name taken']);
    });
});

describe('a background request', () => {
    it('shows a refusal whose place the answer took off the page', async () => {
        document.body.innerHTML = '<p id="pending">Waiting</p>';

        await refused(
            { device: 'The code expired' },
            () => (document.body.innerHTML = '<input id="typing">'),
            true,
        );

        expect(refusals.shown).toEqual(['The code expired']);
    });

    it('keeps what was already shown', async () => {
        document.body.innerHTML = '<p>page</p>';
        await refused({ form: 'Save refused' });

        await refused({ device: 'The code expired' }, () => {}, true);

        expect(refusals.shown).toEqual(['Save refused', 'The code expired']);
    });

    it('says nothing on a page the person went on to', async () => {
        window.history.pushState({}, '', '/mail');

        await refused(
            { device: 'The code expired' },
            () => window.history.pushState({}, '', '/dashboard'),
            true,
        );

        expect(refusals.shown).toEqual([]);
        window.history.pushState({}, '', '/');
    });
});

describe('a person who moved the focus after sending', () => {
    const page = () =>
        form('a', 'one', 'Name taken') + '<button id="cancel">Cancel</button>';

    it('keeps it on the button they went to', async () => {
        document.body.innerHTML = page();
        byId('a-go').focus();
        byId('a-go').click();

        await refused({ name: 'Name taken' }, () => byId('cancel').focus());

        expect(document.activeElement?.id).toBe('cancel');
        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('is taken to the field when it still rests on what sent the form', async () => {
        document.body.innerHTML = page();
        byId('a-go').focus();
        byId('a-go').click();

        await refused({ name: 'Name taken' });

        expect(document.activeElement?.id).toBe('one');
    });

    it('is left alone for a JSON answer as well', async () => {
        document.body.innerHTML = page();
        byId('a-go').focus();
        byId('a-go').click();
        byId('cancel').focus();

        const answered = showRefusal({ name: 'Name taken' }, byId('a'));
        await settle();
        await answered;

        expect(document.activeElement?.id).toBe('cancel');
    });
});

describe('a JSON answer for a form that is gone', () => {
    async function answerAfter(leave: () => void): Promise<void> {
        window.history.pushState({}, '', '/tokens');
        document.body.innerHTML = form('a', 'one');
        const sent = byId('a');
        send('a');
        sent.remove();
        leave();

        const answered = showRefusal({ form: 'Could not issue' }, sent);
        await settle();
        await answered;
        window.history.pushState({}, '', '/');
    }

    it('is dropped on the page the person went on to', async () => {
        await answerAfter(() => window.history.pushState({}, '', '/dashboard'));

        expect(refusals.shown).toEqual([]);
    });

    it('leaves what the new page already shows', async () => {
        refusals.shown = ['Refused on the new page'];

        await answerAfter(() => window.history.pushState({}, '', '/dashboard'));

        expect(refusals.shown).toEqual(['Refused on the new page']);
    });

    it('is dropped when the page is left while it is being shown', async () => {
        window.history.pushState({}, '', '/tokens');
        document.body.innerHTML = form('a', 'one');
        const sent = byId('a');
        send('a');

        const answered = showRefusal({ form: 'Could not issue' }, sent);
        sent.remove();
        window.history.pushState({}, '', '/dashboard');
        await settle();
        await answered;
        window.history.pushState({}, '', '/');

        expect(refusals.shown).toEqual([]);
    });

    it('is shown on the same page, where its dialog was closed', async () => {
        await answerAfter(() => {});

        expect(refusals.shown).toEqual(['Could not issue']);
    });
});

describe('dismissing the shared place', () => {
    const place = () => byId('dismiss');
    const withPlace = (inner: string) =>
        `${inner}<div data-refusals="page"><button id="dismiss">x</button></div>`;

    it('goes back to what sent the form', async () => {
        document.body.innerHTML = withPlace(form('a', 'one'));
        byId('a-go').focus();
        byId('a-go').click();
        await refused({ other: 'Not here' });

        dismissRefusals(place());

        expect(document.activeElement?.id).toBe('a-go');
        expect(refusals.shown).toEqual([]);
    });

    it('stays inside the dialog, which keeps hearing Escape', async () => {
        document.body.innerHTML = `
            <div id="d" role="dialog" aria-modal="true" tabindex="-1">
                <div data-refusals="d"><button id="dismiss">x</button></div>
                <p>Remove it?</p>
            </div>`;
        await refused({ other: 'Not here' });

        dismissRefusals(place());

        expect(document.activeElement?.id).toBe('d');
    });

    it('goes to the heading of the page where nothing was sent', async () => {
        document.body.innerHTML = withPlace(
            '<main><h1 id="h">Mail</h1></main>',
        );
        await refused({ device: 'Expired' }, () => {}, true);

        dismissRefusals(place());

        expect(document.activeElement?.id).toBe('h');
    });
});

describe('several refused fields', () => {
    it('reads out what describes the fields that did not get the focus', async () => {
        document.body.innerHTML = `
            <form id="a">
                <input id="one" aria-invalid="true" aria-describedby="e1">
                <p id="e1">Name taken</p>
                <input id="two" aria-invalid="true" aria-describedby="e2">
                <p id="e2">Pick a permission</p>
            </form>`;
        send('a');

        await refused({ name: 'Name taken', permissions: 'Pick a permission' });

        expect(document.activeElement?.id).toBe('one');
        expect(refusals.spoken).toEqual(['Pick a permission']);
    });

    it('focuses the chosen option of a refused group of choices', async () => {
        document.body.innerHTML = `
            <form id="a">
                <div role="radiogroup" aria-invalid="true" aria-describedby="e">
                    <button type="button" id="first" tabindex="-1">A</button>
                    <button type="button" id="chosen" tabindex="0">B</button>
                </div>
                <p id="e">Not possible</p>
            </form>`;
        send('a');

        await refused({ theme: 'Not possible' });

        expect(document.activeElement?.id).toBe('chosen');
    });
});

describe('the form a request came from', () => {
    it('is the one it was sent from, not one clicked in while waiting', async () => {
        document.body.innerHTML =
            form('a', 'one', 'Name taken') + form('b', 'two');
        send('a');

        await refused({ name: 'Name taken' }, () => {
            byId('two').click();
            byId('two').focus();
        });

        expect(document.activeElement?.id).toBe('two');
    });

    it('is not left for a field of another form that shows the same words', async () => {
        document.body.innerHTML =
            form('a', 'one') + form('b', 'two', 'Name taken');
        byId('a-go').focus();
        send('a');

        await refused({ name: 'Name taken' });

        expect(document.activeElement?.id).toBe('a-go');
        expect(refusals.spoken).toEqual(['Name taken']);
    });

    it('is forgotten when the page drew it anew: the refused field gets the focus', async () => {
        document.body.innerHTML = form('a', 'one');
        send('a');

        await refused({ name: 'Name taken' }, () => {
            document.body.innerHTML = form('a', 'again', 'Name taken');
        });

        expect(document.activeElement?.id).toBe('again');
    });
});

describe('a message', () => {
    it('worded from a code is read out in those words when it stays', async () => {
        document.body.innerHTML =
            '<div role="alert"><p data-refusal="connection_test">No answer</p></div>';

        await refused({ connection_test: 'unreachable' });

        expect(refusals.spoken).toEqual(['No answer']);
        expect(refusals.shown).toEqual([]);
    });

    it('that no part of the page shows goes to the shared place, once per text', async () => {
        document.body.innerHTML = '<button id="go">Save</button>';
        byId('go').click();

        await refused({
            confirmation: 'Confirm first',
            email: 'Confirm first',
        });

        expect(refusals.shown).toEqual(['Confirm first']);
        expect(refusals.spoken).toEqual([]);
        expect(refusals.scope).toBeNull();
    });

    it('that a new alert shows is not read out twice', async () => {
        await refused({ role: 'Not yours' }, () => {
            document.body.innerHTML = '<p role="alert">Not yours</p>';
        });

        expect(refusals.shown).toEqual([]);
        expect(refusals.spoken).toEqual([]);
    });

    it('that stood in the same alert before is read out again', async () => {
        document.body.innerHTML = '<p role="alert">Not yours</p>';

        await refused({ role: 'Not yours' });

        expect(refusals.spoken).toEqual(['Not yours']);
        expect(refusals.shown).toEqual([]);
    });

    it('that the page shows without announcing it is read out and brought into sight', async () => {
        await refused({ port: 'Wrong port' }, () => {
            document.body.innerHTML = '<p id="line">Wrong port</p>';
        });

        expect(refusals.spoken).toEqual(['Wrong port']);
        expect(refusals.shown).toEqual([]);
        expect(revealed).toContain('line');
    });

    it('that the page words itself, from a code, is marked with data-refusal', async () => {
        document.body.innerHTML =
            '<p role="alert" data-refusal="connection_test"></p>';

        await refused({ connection_test: 'unreachable' }, () => {
            document.querySelector('p')!.textContent = 'No answer';
        });

        expect(refusals.shown).toEqual([]);
        expect(refusals.spoken).toEqual([]);
    });

    it('in an error bag is found too, and a toasted one is left to its toast', async () => {
        await refused({ plex: { enabled: 'Not configured' }, busy: 'Busy' });

        expect(refusals.shown).toEqual(['Not configured']);
    });

    it('is taken away by the next visit', async () => {
        await refused({ confirmation: 'Confirm first' });
        emit('start', { visit: { id: 'w', async: false } });

        expect(refusals.shown).toEqual([]);
    });
});

describe('with a dialog open', () => {
    const dialog = `
        <p>Behind the dialog</p>
        <div role="dialog" aria-modal="true" id="d">
            <form id="a"><input id="one" aria-invalid="true" aria-describedby="e">
            <p id="e">Name taken</p></form>
        </div>`;

    it('only what is in the dialog counts, and its own place gets the rest', async () => {
        document.body.innerHTML = dialog;
        send('a');

        await refused({ name: 'Name taken', other: 'Behind the dialog' });

        expect(document.activeElement?.id).toBe('one');
        expect(refusals.scope).toBe('d');
        expect(refusals.shown).toEqual(['Behind the dialog']);
    });

    it('keeps the form of the page as the origin when the confirmation dialog was answered', async () => {
        document.body.innerHTML =
            form('a', 'one', 'Name taken') +
            '<div data-confirming><button id="yes">Confirm</button></div>';
        send('a');
        byId('yes').click();

        await refused({ name: 'Name taken' });

        expect(document.activeElement?.id).toBe('one');
    });
});

describe('the page the browser loaded', () => {
    it('shows what came with it and moves no focus', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');

        emit('navigate', {
            page: {
                props: { errors: { name: 'Name taken', link: 'Gone' } },
            },
        });
        await settle();

        expect(document.activeElement).toBe(document.body);
        expect(refusals.shown).toEqual(['Gone']);
        expect(refusals.spoken).toEqual(['Name taken']);
    });
});

describe('showRefusal, for an answer in JSON', () => {
    it('focuses the field of the form and clears what was there', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        refusals.shown = ['Old'];

        const done = showRefusal({ name: 'Name taken' }, byId('a'));
        await settle();
        await done;

        expect(document.activeElement?.id).toBe('one');
        expect(refusals.shown).toEqual([]);
    });
});

describe('a reload or poll and the messages of the fields', () => {
    const page = (errors: Record<string, string>) => ({
        page: { props: { errors } },
    });

    it('keeps them: Inertia is told to, for a background visit only', () => {
        const background = { async: true, preserveErrors: false };
        const own = { async: false, preserveErrors: false };

        emit('before', { visit: background });
        emit('before', { visit: own });

        expect(background.preserveErrors).toBe(true);
        expect(own.preserveErrors).toBe(false);
    });

    it('does not say again what stood before it, only what it brought', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        emit('navigate', page({ name: 'Name taken' }));
        await settle();
        clearRefusals();

        emit('start', { visit: { id: 'p', async: true } });
        emit('beforeUpdate', page({ name: 'Name taken', device: 'Expired' }));
        emit('error', {
            errors: { name: 'Name taken', device: 'Expired' },
            visitId: 'p',
        });
        await settle();

        expect(refusals.shown).toEqual(['Expired']);
        expect(refusals.spoken).toEqual([]);
    });

    it('is forgotten when it has ended', async () => {
        refusals.shown = ['On show'];
        emit('start', { visit: { id: 'p', async: true } });
        emit('finish', { visit: { id: 'p', async: true } });

        emit('error', { errors: { x: 'Later' }, visitId: 'p' });
        await settle();

        // Handled like a visit of the person's own: nothing of it is kept any more.
        expect(refusals.shown).toEqual(['Later']);
    });
});

describe('on a short screen', () => {
    it('brings the message in sight first and the focused field last', async () => {
        document.body.innerHTML = form('a', 'one', 'Name taken');
        send('a');

        await refused({ name: 'Name taken' });

        expect(revealed).toContain('one-error');
        expect(revealed.at(-1)).toBe('one');
    });
});
