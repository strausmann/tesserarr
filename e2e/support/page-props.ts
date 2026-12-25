// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Page } from '@playwright/test';

/**
 * Gives one page of the app the props a test wants it to show, before the app reads the page object of the document
 * (every later load of that component in this browser page). For data that would leak into other tests if it were made
 * for real: a Plex connection changes the catalogue and the new-share page. The document is changed in the browser and
 * not on the way there: an answer made up by the test counts as a public one, and Chromium then refuses the assets of a
 * private address.
 */
export async function withPageProps(
    page: Page,
    component: string,
    props: Record<string, unknown>,
): Promise<void> {
    await page.addInitScript(
        ({ component, props }) => {
            new MutationObserver((_changes, observer) => {
                const script = document.querySelector('script[data-page]');
                let data: {
                    component?: string;
                    props: Record<string, unknown>;
                };
                try {
                    data = JSON.parse(script?.textContent ?? '');
                } catch {
                    return; // Not there, or not read to its end yet.
                }
                observer.disconnect();
                if (data.component === component) {
                    Object.assign(data.props, props);
                    script!.textContent = JSON.stringify(data);
                }
            }).observe(document, { childList: true, subtree: true });
        },
        { component, props },
    );
}
