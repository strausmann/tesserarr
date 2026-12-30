<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { shapeOf } from '@/lib/connections';
    import type { ConnectionState } from '@/lib/connections';
    import { t } from '@/lib/i18n';

    // The state of a connection: a shape and a word, never colour alone.
    let { state, detail = '' }: { state: ConnectionState; detail?: string } =
        $props();
    const shape = $derived(shapeOf(state));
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
    <span>{t(`connections.state.${state}`)}{detail ? ` · ${detail}` : ''}</span>
</span>
