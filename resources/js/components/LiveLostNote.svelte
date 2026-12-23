<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { locale, t } from '@/lib/i18n';
    import { needsPolling, type LiveStatus } from '@/lib/live.svelte';
    import { ago } from '@/lib/satellites';

    // The sentence of the artboards for a lost live connection: that it is lost, that the page asks for itself, and how
    // old the data is. Only while the page polls; "connecting" is the first try and says nothing.
    let { status, since, now }: { status: LiveStatus; since: Date; now: Date } = $props();
</script>

{#if needsPolling(status)}
    <p class="tr-note" role="status" data-live-lost>
        {t('live.lost')}
        {t('live.last_ask', { ago: ago(since.toISOString(), now, locale()) })}
    </p>
{/if}
