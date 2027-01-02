<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import X from '@lucide/svelte/icons/x';
    import { t } from '@/lib/i18n';
    import { dismissRefusals } from '@/lib/refusals';
    import { refusals } from '@/lib/refusals.svelte';

    /**
     * The one place for a refusal that no part of the page shows (CONTRIBUTING.md, "Web UI: refusals"; lib/refusals.ts
     * decides what goes here). The layouts mount it for the page (fixed at the top of the visible area, above the
     * on-screen keyboard), and Dialog.svelte mounts it inside every dialog, where a modal dialog lets a screen reader
     * hear it. An alert is read when it is put on the page with its text, so there is none while there is nothing to
     * say.
     */
    let { scope = null }: { scope?: string | null } = $props();

    const here = $derived(refusals.scope === scope);
    const shown = $derived(here ? refusals.shown : []);
    const spoken = $derived(here ? refusals.spoken : []);
</script>

<div
    class="tr-refusals"
    data-refusals={scope ?? 'page'}
    data-open={shown.length > 0 ? 'true' : undefined}
>
    {#if shown.length > 0}
        <div class="tr-refusals-list" role="alert">
            {#each shown as message (message)}
                <p class="tr-error">{message}</p>
            {/each}
        </div>
        <button
            type="button"
            class="tr-icon-button"
            aria-label={t('refusal.dismiss')}
            onclick={(event) => dismissRefusals(event.currentTarget)}
        >
            <X class="size-5" aria-hidden="true" />
        </button>
    {/if}
    {#if spoken.length > 0}
        <div class="sr-only" role="alert">
            {#each spoken as message (message)}
                <p>{message}</p>
            {/each}
        </div>
    {/if}
</div>
