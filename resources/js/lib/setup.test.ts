// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';
import {
    applicable,
    canSkip,
    neighbours,
    percent,
    positionOf,
    shapeOfState,
    stepHref,
    withReturn,
    type StepName,
    type StepRow,
    type StepState,
} from './setup';

const ORDER: StepName[] = [
    'second_factor',
    'mail',
    'plex',
    'satellite',
    'media_share',
    'syncthing',
    'grants',
    'first_invite',
];
const OPTIONAL: StepName[] = ['mail', 'plex'];

function steps(over: Partial<Record<StepName, StepState>> = {}): StepRow[] {
    return ORDER.map((step) => ({
        step,
        state: over[step] ?? (step === 'satellite' ? 'not_applicable' : 'open'),
        required: !OPTIONAL.includes(step),
        href: `/page/${step}`,
        allowed: true,
        needs: [],
        connection: null,
    }));
}

describe('the way back from the page of a step', () => {
    it('appends the wizard as the return path, encoded', () => {
        expect(withReturn('/settings/mail')).toBe(
            '/settings/mail?return=%2Ffirst-run',
        );
    });

    it('extends an address that has a query already', () => {
        expect(withReturn('/page?tab=2')).toBe(
            '/page?tab=2&return=%2Ffirst-run',
        );
    });

    it('opens the wizard at a step', () => {
        expect(stepHref('plex')).toBe('/first-run?step=plex');
    });
});

describe('the place of a step', () => {
    it('counts only the steps that apply: plex is 3 of 7 without a satellite', () => {
        expect(positionOf(steps(), 'plex')).toEqual({ index: 3, total: 7 });
        expect(positionOf(steps(), 'media_share')).toEqual({
            index: 4,
            total: 7,
        });
    });

    it('counts the satellite once it applies', () => {
        expect(positionOf(steps({ satellite: 'open' }), 'media_share')).toEqual(
            { index: 5, total: 8 },
        );
    });

    it('has no place for a step that does not apply, or for none', () => {
        expect(positionOf(steps(), 'satellite')).toBeNull();
        expect(positionOf(steps(), null)).toBeNull();
    });

    it('lists what applies', () => {
        expect(applicable(steps()).map((s) => s.step)).not.toContain(
            'satellite',
        );
    });
});

describe('the neighbours of a step', () => {
    it('steps over a step that does not apply', () => {
        expect(neighbours(steps(), 'plex')).toEqual({
            previous: 'mail',
            next: 'media_share',
        });
    });

    it('has no previous at the start and no next at the end', () => {
        expect(neighbours(steps(), 'second_factor').previous).toBeNull();
        expect(neighbours(steps(), 'first_invite').next).toBeNull();
    });

    it('has none for a step that does not apply', () => {
        expect(neighbours(steps(), 'satellite')).toEqual({
            previous: null,
            next: null,
        });
    });
});

describe('skipping', () => {
    const row = (over: Partial<StepRow>): StepRow => ({
        ...steps()[2],
        ...over,
    });

    it('is offered for an optional, open step the account may do', () => {
        expect(canSkip(row({}))).toBe(true);
    });

    it.each([
        ['a required step', { required: true }],
        ['a step that is done', { state: 'done' as const }],
        ['a step that was skipped', { state: 'skipped' as const }],
        ['a step the account may not do', { allowed: false }],
    ])('is not offered for %s', (_name, over) => {
        expect(canSkip(row(over))).toBe(false);
    });
});

describe('the progress bar', () => {
    it.each([
        [{ done: 3, total: 7 }, 43],
        [{ done: 0, total: 7 }, 0],
        [{ done: 7, total: 7 }, 100],
        [{ done: 0, total: 0 }, 0],
        [{ done: 9, total: 7 }, 100],
        [{ done: -1, total: 7 }, 0],
    ])('is %j wide: %d %', (progress, width) => {
        expect(percent(progress)).toBe(width);
    });

    it('has a shape for each state', () => {
        expect(shapeOfState('done')).toBe('ok');
        expect(shapeOfState('skipped')).toBe('warn');
        expect(shapeOfState('open')).toBe('none');
        expect(shapeOfState('not_applicable')).toBe('none');
    });
});
