<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { needsPolling, type LiveStatus } from '@/lib/live.svelte';
    import { t } from '@/lib/i18n';

    // The short sign of the live connection in the top bar of a phone: a shape and one word ("Live", "Connecting …",
    // "Disconnected"). The sentence that says what the page does meanwhile stays in the content. This is the one
    // announcement for a screen reader on a phone (the indicator of the content is hidden there).
    let { status }: { status: LiveStatus } = $props();

    const mode = $derived(
        status === 'connected'
            ? 'live'
            : needsPolling(status)
              ? 'polling'
              : 'connecting',
    );
    const shape = $derived(
        mode === 'live' ? 'ok' : mode === 'polling' ? 'warn' : 'none',
    );
</script>

<span
    class="tr-state tr-state--{shape} tr-topbar-live tr-only-narrow"
    aria-live="polite"
    data-live-bar={mode}
>
    <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
        {#if shape === 'ok'}
            <circle cx="6" cy="6" r="5" fill="currentColor" />
        {:else if shape === 'warn'}
            <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
        {:else}
            <circle
                cx="6"
                cy="6"
                r="4.5"
                fill="none"
                stroke="currentColor"
                stroke-width="1.5"
            />
        {/if}
    </svg>
    <span>
        {mode === 'polling' ? t('live.short_polling') : t(`live.${mode}`)}
    </span>
</span>
