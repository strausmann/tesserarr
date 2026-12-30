<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import type { Snippet } from 'svelte';

    /**
     * One row of a phone list (Dashboard-Phone, Status-Phone): a title, a line under it, and what the row says
     * (a state mark, a count) at the end. With `href` the whole row is the link and shows the chevron; without it
     * the row is plain text. The rows sit in `<ul class="tr-cardlist">`; the table of the same data is shown from
     * 720 px up (`tr-only-wide`), this list below (`tr-only-narrow`).
     *
     * Built to be taken over by the shared table-or-cards component: it knows no data type, only slots.
     */
    let {
        title,
        sub = '',
        detail = '',
        href = null,
        end,
        aside,
    }: {
        title: string;
        sub?: string;
        /** A line under `sub` that is a warning (what failed), in the colour of errors. */
        detail?: string;
        href?: string | null;
        end?: Snippet;
        /** A second action of the row, beside the row and outside its link (a link never holds a link). */
        aside?: Snippet;
    } = $props();
</script>

<li class={['tr-cardrow', aside && 'tr-cardrow--aside']}>
    {#if href}
        <Link {href} class="tr-cardrow-body tr-cardrow-link">
            <span class="tr-cardrow-text">
                <span class="tr-cardrow-title">{title}</span>
                {#if sub}<span class="tr-sub">{sub}</span>{/if}
                {#if detail}<span class="tr-cardrow-detail">{detail}</span>{/if}
            </span>
            <span class="tr-cardrow-end">
                {#if end}{@render end()}{/if}
                <svg
                    class="tr-cardrow-chevron"
                    width="16"
                    height="16"
                    viewBox="0 0 16 16"
                    aria-hidden="true"
                >
                    <path
                        d="M6 3 L11 8 L6 13"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.75"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    />
                </svg>
            </span>
        </Link>
    {:else}
        <div class="tr-cardrow-body">
            <span class="tr-cardrow-text">
                <span class="tr-cardrow-title">{title}</span>
                {#if sub}<span class="tr-sub">{sub}</span>{/if}
                {#if detail}<span class="tr-cardrow-detail">{detail}</span>{/if}
            </span>
            {#if end}<span class="tr-cardrow-end">{@render end()}</span>{/if}
        </div>
    {/if}
    {#if aside}
        <span class="tr-cardrow-aside tr-only-wide">{@render aside()}</span>
    {/if}
</li>
