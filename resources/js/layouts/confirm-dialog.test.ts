// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest';

// Every ConfirmDialog reads the same pending confirmation (lib/confirmation.svelte.ts): two on one page open two
// dialogs for one question. So only what no other holder wraps may mount it. This reads source text: it cannot see a
// dialog mounted through another name or a re-export.
const sources = import.meta.glob<string>('../**/*.svelte', {
    query: '?raw',
    import: 'default',
    eager: true,
});

describe('the confirmation dialog', () => {
    it('is mounted by the two frames and the one page that has neither, and nowhere else', () => {
        const holders = Object.entries(sources)
            .filter(([, source]) => /<ConfirmDialog[\s/>]/.test(source))
            .map(([file]) => file)
            .sort();

        expect(holders).toEqual(
            [
                // The setup wizard.
                './FocusLayout.svelte',
                // Every page inside the app frame.
                './app/AppSidebarLayout.svelte',
                // An auth/ page: AuthLayout brings no dialog.
                '../pages/auth/MfaEnroll.svelte',
            ].sort(),
        );
    });
});
