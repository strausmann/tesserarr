// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { keepFocus } from './keep-focus';

let stop: () => void;
const byId = (id: string) => document.getElementById(id) as HTMLButtonElement;
/** MutationObserver reports after the current task. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/** What a browser does with a focused button that gets disabled: the focus goes to the page. */
async function disable(button: HTMLButtonElement): Promise<void> {
    button.blur();
    button.disabled = true;
    await settle();
}

async function enable(button: HTMLButtonElement): Promise<void> {
    button.disabled = false;
    await settle();
}

beforeEach(() => {
    document.body.innerHTML =
        '<button id="save">save</button><input id="name"><button id="other">other</button>';
    stop = keepFocus(document);
});

afterEach(() => stop());

describe('a button that is disabled while its request runs', () => {
    it('gets the focus back when it can be used again', async () => {
        byId('save').focus();
        await disable(byId('save'));
        await enable(byId('save'));

        expect(document.activeElement).toBe(byId('save'));
    });

    it('does not pull the focus away from where it went meanwhile', async () => {
        byId('save').focus();
        await disable(byId('save'));
        document.getElementById('name')!.focus();
        await enable(byId('save'));

        expect(document.activeElement?.id).toBe('name');
    });

    it('does not take the focus after a click somewhere else', async () => {
        byId('save').focus();
        await disable(byId('save'));
        document.body.dispatchEvent(
            new Event('pointerdown', { bubbles: true }),
        );
        await enable(byId('save'));

        expect(document.activeElement).toBe(document.body);
    });

    it('leaves a button alone that was not the focused one', async () => {
        byId('other').focus();
        byId('other').blur();
        await disable(byId('save'));
        await enable(byId('save'));

        expect(document.activeElement).toBe(document.body);
    });

    it('counts a press on something inside the button as a press on it', async () => {
        const icon = document.createElement('span');
        byId('save').append(icon);
        byId('save').focus();
        icon.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        await disable(byId('save'));
        await enable(byId('save'));

        expect(document.activeElement).toBe(byId('save'));
    });
});
