<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { needsPolling, type LiveStatus } from '@/lib/live.svelte';
    import { t } from '@/lib/i18n';

    // How this page stays current: "Live" over the socket, "Connecting …" on the
    // first try, "Refreshing every 15 seconds" while it asks the server instead.
    // A shape and a word, never colour alone (like ConnectionState). No motion:
    // the state changes rarely and the word is what counts.
    let { status }: { status: LiveStatus } = $props();

    const mode = $derived(status === 'connected' ? 'live' : needsPolling(status) ? 'polling' : 'connecting');
    const shape = $derived(mode === 'live' ? 'ok' : mode === 'polling' ? 'warn' : 'none');
</script>

<span class="tr-state tr-state--{shape}" aria-live="polite" data-live={mode}>
    <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
        {#if shape === 'ok'}
            <circle cx="6" cy="6" r="5" fill="currentColor" />
        {:else if shape === 'warn'}
            <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
        {:else}
            <circle cx="6" cy="6" r="4.5" fill="none" stroke="currentColor" stroke-width="1.5" />
        {/if}
    </svg>
    <span>{t(`live.${mode}`)}</span>
</span>
