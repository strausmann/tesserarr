<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import ExternalLink from '@lucide/svelte/icons/external-link';

    /**
     * A link out of Tesserarr (task 22c): into a service (Sonarr, Plex, ...) or into a Plex library at app.plex.tv.
     * It opens in a new tab with `noopener noreferrer`, and the accessible name says so (`label` is the whole name,
     * with the hint "opens in a new tab"; the caller builds it so that it also holds the visible `text`).
     *
     * Without an address nothing is drawn, except the `hint` when there is one ("No external address stored"):
     * never an empty place, never a dead link. An address that is not http or https is no link either; the server
     * only sends those, and this is the second line.
     *
     * Without `text` it is the 44 px icon button of a list row; with `text` it is a text link with the icon.
     */
    let {
        href = null,
        label,
        text = null,
        hint = null,
    }: {
        href?: string | null;
        label: string;
        text?: string | null;
        hint?: string | null;
    } = $props();

    const safe = $derived(
        typeof href === 'string' && /^https?:\/\//i.test(href),
    );
</script>

{#if safe}
    <a
        {href}
        target="_blank"
        rel="noopener noreferrer"
        class={text ? 'tr-open-text' : 'tr-open'}
        aria-label={label}
        title={label}
    >
        {#if text}<span>{text}</span>{/if}
        <ExternalLink size={text ? 16 : 18} aria-hidden="true" />
    </a>
{:else if hint}
    <span class="tr-sub tr-open-none">{hint}</span>
{/if}
