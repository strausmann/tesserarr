<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { t } from '@/lib/i18n';
    import { kindOf, type SatelliteState } from '@/lib/satellites';

    // The state of a satellite: a shape and a word, never colour alone (like ConnectionState).
    // `detail` is the time of the last report ("3 s ago"), appended to the word.
    let { state, detail = '' }: { state: SatelliteState; detail?: string } =
        $props();
    const shape = $derived(kindOf(state));
</script>

<span class="tr-state tr-state--{shape}">
    <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
        {#if shape === 'ok'}
            <circle cx="6" cy="6" r="5" fill="currentColor" />
        {:else if shape === 'warn'}
            <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
        {:else if shape === 'bad'}
            <rect
                x="1"
                y="1"
                width="10"
                height="10"
                rx="1"
                fill="currentColor"
            />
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
    <span>{t(`satellites.state.${state}`)}{detail ? ` · ${detail}` : ''}</span>
</span>
