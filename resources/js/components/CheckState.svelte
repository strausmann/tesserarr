<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import type { CheckStatus } from '@/lib/selftest';
    import { t } from '@/lib/i18n';

    // The state of one check of the self-test: a shape and a word, never colour alone
    // (like ConnectionState). In order is a disc, a warning a triangle, a failure a square.
    let { state }: { state: CheckStatus } = $props();
    const shape = $derived(
        state === 'ok' ? 'ok' : state === 'warn' ? 'warn' : 'bad',
    );
</script>

<span class="tr-state tr-state--{shape}" data-state={state}>
    <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
        {#if shape === 'ok'}
            <circle cx="6" cy="6" r="5" fill="currentColor" />
        {:else if shape === 'warn'}
            <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
        {:else}
            <rect
                x="1"
                y="1"
                width="10"
                height="10"
                rx="1"
                fill="currentColor"
            />
        {/if}
    </svg>
    <span>{t(`selftest.state.${state}`)}</span>
</span>
