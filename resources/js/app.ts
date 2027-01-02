import { interceptors } from '@inertiajs/core';
import { createInertiaApp, http, router } from '@inertiajs/svelte';
import AppLayout from '@/layouts/AppLayout.svelte';
import AuthLayout from '@/layouts/AuthLayout.svelte';
import FocusLayout from '@/layouts/FocusLayout.svelte';
import SettingsLayout from '@/layouts/settings/Layout.svelte';
import { pageNonce } from '@/lib/csp';
import { watchDoor } from '@/lib/door.svelte';
import {
    retryingClient,
    retryingFetch,
    watchReplaced,
} from '@/lib/replaced-session';
import { initializeFlashToast } from '@/lib/flash-toast';
import { keepFocus } from '@/lib/keep-focus';
import { guardHistory, noteAccount, timeRequests } from '@/lib/history-guard';
import { applyDocumentLanguage } from '@/lib/i18n';
import { sayRefused } from '@/lib/refused-request';
import { watchDoubleSends } from '@/lib/double-send';
import { watchRefusals } from '@/lib/refusals';
import { initializeTheme, setDefaultAppearance } from '@/lib/theme.svelte';
import { keepInertiaQuiet, watchThrottled } from '@/lib/throttled';
import { sayUnanswered } from '@/lib/unanswered';
import { watchInertia } from '@/lib/updates.svelte';
import { trackVisibleViewport } from '@/lib/viewport';

const appName = import.meta.env.VITE_APP_NAME || 'Tesserarr';

// Before Inertia: a page it kept unencrypted is never shown from the history (lib/history-guard.ts).
if (typeof window !== 'undefined') {
    guardHistory();
    timeRequests(interceptors);
    // A request refused because the session just got a new id is sent once more (lib/replaced-session.ts).
    window.fetch = retryingFetch(window.fetch.bind(window));
    http.setClient(retryingClient(http.getClient()));
}

void createInertiaApp({
    // Inertia writes a style element for its progress bar; the policy accepts it with the nonce of the page only (ADR-0023).
    nonce: pageNonce(),
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            // The guided setup fills the screen without the app frame (task 22a).
            case name === 'setup/Wizard':
                return FocusLayout;
            // The first run (setup/) is a page without an account, like the sign-in.
            case name.startsWith('auth/') || name.startsWith('setup/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    progress: {
        // --tr-accent (tokens.css); the bar is drawn by Inertia outside the app.
        color: '#d4912a',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();

// A form's button keeps the focus over the request that disables it.
keepFocus(document);

// The visible area as --vvh and --vv-top, for everything fixed or sized to the
// screen (lib/viewport.ts), on every page, including the sign-in.
trackVisibleViewport();

// The account the server answered for, on every page it sends (lib/history-guard.ts).
// A late answer about an account that is not signed in any more is not left on the screen.
router.on('beforeUpdate', (event) => {
    const { props, askedAt } = event.detail.page as typeof event.detail.page & {
        askedAt?: number;
    };
    if (!noteAccount({ ...props, askedAt })) {
        window.location.reload();
    }
});

// <html lang> follows the language after Inertia visits too (lib/i18n.ts):
// `navigate` for visits that change the page, `success` for a form that
// redirects back to it (the language setting).
router.on('navigate', (event) =>
    applyDocumentLanguage(event.detail.page.props.locale),
);
router.on('success', (event) =>
    applyDocumentLanguage(event.detail.page.props.locale),
);

// The version the server names on every Inertia answer, the 409 of an
// outdated background reload included (lib/updates.svelte.ts).
watchInertia(http);

// A 429 of a visit or form says so with a toast (lib/throttled.ts), the same as the session API does, and
// Inertia's modal window with the English error page of the server stays closed for it.
watchThrottled(http);
keepInertiaQuiet(router);

// Every other refusal of a visit or form: the focus on the refused field, or the message in sight and read out
// (lib/refusals.ts).
watchRefusals(router);

// Enter and then a click sends once (lib/double-send.ts).
watchDoubleSends(router);

// A body or address the server refuses for its size (413, 414) says so with a toast (lib/refused-request.ts).
sayRefused(router);

// A form or background reload of an account that owes its second factor opens a dialog, not the error window.
watchDoor(router);

// A reload refused twice for a new session id is dropped without Inertia's error window.
watchReplaced(router);

// A visit or form that got no answer at all says so (lib/unanswered.ts).
sayUnanswered(router);

// The default theme the operator set follows an Inertia visit too: it changes
// for everybody without an own choice when the setting is saved (lib/theme.svelte.ts).
const followDefaultTheme = (props: { ui?: { themeDefault?: string } }) =>
    setDefaultAppearance(props.ui?.themeDefault);
router.on('navigate', (event) => followDefaultTheme(event.detail.page.props));
router.on('success', (event) => followDefaultTheme(event.detail.page.props));
