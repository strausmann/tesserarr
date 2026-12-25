// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { fileURLToPath } from 'node:url';
import { svelte } from '@sveltejs/vite-plugin-svelte';
import { defineConfig } from 'vitest/config';

// Unit tests of the web interface. The browser tests in e2e/ run with
// Playwright (playwright.config.ts), never here.
//
// Coverage minimums (CONTRIBUTING.md, "Local CI checks"): resources/js/lib at
// 80 % (all files together), every Svelte component, page and layout at 70 %
// each, so a well tested file cannot hide an untested one. The globs take a
// new file without anyone listing it.
//
// Not measured: the harness components that only tests mount (issue #83).
//   resources/js/components/test/  wrap a component with the props a test
//   resources/js/test-support/     needs; they are test code, not interface.
const testOnly = [
    'resources/js/components/test/**',
    'resources/js/test-support/**',
];

const percent = (value: number) => ({
    lines: value,
    functions: value,
    branches: value,
    statements: value,
});

export default defineConfig({
    plugins: [svelte()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
        // Mounting a component needs Svelte's browser build in jsdom.
        conditions: ['browser'],
    },
    test: {
        include: ['resources/js/**/*.test.ts'],
        environment: 'jsdom',
        restoreMocks: true,
        unstubGlobals: true,
        coverage: {
            provider: 'v8',
            include: ['resources/js/lib/**/*.ts', 'resources/js/**/*.svelte'],
            exclude: ['resources/js/**/*.test.ts', ...testOnly],
            reporter: ['text', 'lcov'],
            reportsDirectory: 'coverage/js',
            thresholds: {
                'resources/js/lib/**': percent(80),
                'resources/js/**/*.svelte': { ...percent(70), perFile: true },
            },
        },
    },
});
