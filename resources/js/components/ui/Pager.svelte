<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link } from '@inertiajs/svelte';

    /**
     * The pager of a long list (the audit log, the users): the count on one side, the way to the neighbouring pages on
     * the other. A page that does not exist is still shown, as a link that is not followed (`aria-disabled`), so the
     * two buttons do not jump about from page to page.
     */
    let {
        label,
        count,
        newer,
        older,
        newerLabel,
        olderLabel,
        home,
    }: {
        /** Names the navigation. */
        label: string;
        /** "50 of 1,284 entries" */
        count: string;
        newer: string | null;
        older: string | null;
        newerLabel: string;
        olderLabel: string;
        /** The address the disabled buttons carry. */
        home: string;
    } = $props();

    const steps = $derived([
        { url: newer, text: newerLabel },
        { url: older, text: olderLabel },
    ]);
</script>

<nav class="tr-pager" aria-label={label}>
    <span>{count}</span>
    <span class="tr-actions">
        {#each steps as step (step.text)}
            {#if step.url}
                <Link href={step.url} class="tr-button" preserveScroll>
                    {step.text}
                </Link>
            {:else}
                <!-- Shown, but not followed: the first or the last page. -->
                <a
                    href={home}
                    class="tr-button"
                    aria-disabled="true"
                    onclick={(e) => e.preventDefault()}
                >
                    {step.text}
                </a>
            {/if}
        {/each}
    </span>
</nav>
