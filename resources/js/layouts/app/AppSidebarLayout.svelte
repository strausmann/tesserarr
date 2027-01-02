<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import Menu from '@lucide/svelte/icons/menu';
    import type { Snippet } from 'svelte';
    import { onMount } from 'svelte';
    import AppLogoIcon from '@/components/AppLogoIcon.svelte';
    import AboutDialog from '@/components/AboutDialog.svelte';
    import AppNavigation from '@/components/AppNavigation.svelte';
    import ConfirmDialog from '@/components/account/ConfirmDialog.svelte';
    import DoorDialog from '@/components/DoorDialog.svelte';
    import Refusals from '@/components/Refusals.svelte';
    import UpdateNotice from '@/components/UpdateNotice.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import LiveBarMark from '@/components/LiveBarMark.svelte';
    import { Toaster } from '@/components/ui/sonner';
    import { t } from '@/lib/i18n';
    import SearchDialog from '@/components/ui/SearchDialog.svelte';
    import { liveBar } from '@/lib/live-bar.svelte';
    import { searchBar, type SearchResult } from '@/lib/search-bar.svelte';
    import { startVersionChecks } from '@/lib/updates.svelte';

    /**
     * The app frame (Dashboard.dc.html, Menu-Phone.dc.html). From 1024 px
     * (Tailwind `lg`) a fixed sidebar; below, a top bar with the menu button,
     * the logo and the page title, and the whole navigation in a drawer: a
     * modal Dialog with the focus kept inside, closed by Escape, by a tap
     * beside it or by following a link, after which the focus is back on the
     * menu button. There is no bar at the bottom.
     *
     * The update notice sits in the foot of the navigation and as a toast;
     * the version in the foot opens "About and licences". While the frame is
     * shown, the tab asks the server for its version now and then
     * (lib/updates.svelte.ts).
     */
    let {
        title = '',
        children,
    }: {
        /** Key of the page title in lang/*.json, shown in the top bar. */
        title?: string;
        children?: Snippet;
    } = $props();

    const DRAWER = 'tr-nav-drawer';
    let open = $state(false);
    let menuButton = $state<HTMLButtonElement | null>(null);

    let aboutOpen = $state(false);
    let aboutOpener = $state<HTMLElement | null>(null);

    /** From the drawer, the drawer closes first; the focus then returns to the menu button. */
    function openAbout(opener: HTMLElement): void {
        aboutOpener = open ? menuButton : opener;
        open = false;
        aboutOpen = true;
    }

    onMount(() => {
        const offNavigate = router.on('navigate', () => (open = false));
        const stopChecks = startVersionChecks();

        return () => {
            offNavigate();
            stopChecks();
        };
    });
</script>

<div class="tr-app">
    <!-- data-gate-frame: the app frame, the same on every page; the UI gate
         counts its tab stops once (e2e/app-shell.spec.ts), not per view. -->
    <a href="#main" class="tr-skip" data-gate-frame>{t('app.skip')}</a>

    <header class="tr-topbar" data-gate-frame>
        <button
            bind:this={menuButton}
            type="button"
            class="tr-icon-button"
            aria-label={t('nav.open')}
            aria-controls={DRAWER}
            aria-expanded={open}
            onclick={() => (open = true)}
        >
            <Menu class="size-[22px]" aria-hidden="true" />
        </button>
        <!-- Logo and title sit in the middle of the bar (the phone artboards), the menu button on the left and the
             magnifier and the live sign on the right, each side as wide as the wider of the two. -->
        <div class="tr-topbar-centre">
            <AppLogoIcon class="size-7 shrink-0" />
            <span class="tr-topbar-title">
                {title ? t(title) : 'Tesserarr'}
            </span>
        </div>
        <div class="tr-topbar-end">
            <!-- The search of the open page, if it has one (lib/search-bar.svelte.ts): a new page gets a new dialog. -->
            {#if searchBar.source !== null}
                {#key searchBar.owner}
                    <SearchDialog
                        label={searchBar.source.label}
                        hint={searchBar.source.hint}
                        placeholder={searchBar.source.placeholder}
                        selectable={(result: SearchResult) => !result.inert}
                        minLength={searchBar.source.minLength ?? 1}
                        lookup={searchBar.source.lookup}
                        onpick={searchBar.source.onpick}
                        closeWhen="(min-width: 1024px)"
                        {item}
                    />
                {/key}
            {/if}
            <!-- The live connection of the open page, if it has one; a page without one leaves the bar as it was. -->
            {#if liveBar.status !== null}
                <LiveBarMark status={liveBar.status} />
            {/if}
        </div>
    </header>

    {#snippet item(result: SearchResult)}
        <span class="tr-search-hit-text">
            <span class="tr-search-hit-name">
                {result.name}
                {#if result.tag}<span class="tr-tag">{result.tag}</span>{/if}
            </span>
            <span class="tr-sub">{result.sub}</span>
        </span>
    {/snippet}

    {#snippet updateBox()}
        <UpdateNotice variant="box" />
    {/snippet}

    <aside class="tr-sidebar" aria-label={t('nav.drawer')} data-gate-frame>
        <AppNavigation notice={updateBox} onabout={openAbout} />
    </aside>

    <Dialog
        bind:open
        id={DRAWER}
        variant="drawer"
        bare
        label={t('nav.drawer')}
        returnFocus={menuButton}
    >
        <AppNavigation notice={updateBox} onabout={openAbout} />
    </Dialog>

    <AboutDialog bind:open={aboutOpen} returnFocus={aboutOpener} />

    <main id="main" class="tr-main" tabindex="-1">
        {@render children?.()}
    </main>
    <UpdateNotice variant="toast" />
    <!-- The one "Confirm" dialog of the app (task 11, lib/confirmation.svelte.ts). -->
    <ConfirmDialog />
    <DoorDialog />
    <Toaster />
    <Refusals />
</div>
