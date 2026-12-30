<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts" generics="T">
    import SearchIcon from '@lucide/svelte/icons/search';
    import { tick, type Snippet } from 'svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { t } from '@/lib/i18n';
    import type { Lookup } from '@/lib/search.svelte';
    import { Search, SEARCH_DELAY_MS } from '@/lib/search.svelte';

    /**
     * Search on a phone: the magnifier opens the search as a dialog, the
     * results follow the field inside the dialog (so they are never under
     * the keyboard). Escape closes the list first, then the dialog; a tap on
     * a result keeps the focus in the field; the number of results and the
     * empty state are announced (aria-live). Waiting, dropping stale answers:
     * lib/search.svelte.ts. While it waits it says so and claims nothing.
     */
    let {
        label,
        lookup,
        item,
        onpick,
        hint = '',
        minLength = 1,
        closeWhen = '',
        placeholder = undefined,
        selectable = () => true,
        open = $bindable(false),
    }: {
        label: string;
        lookup: Lookup<T>;
        item: Snippet<[T]>;
        onpick: (result: T) => void;
        /** What the dialog says before a query is typed. */
        hint?: string;
        /** Fewer characters are not asked; the dialog says how many it needs. */
        minLength?: number;
        /**
         * A media query under which the bar that holds the magnifier is gone (a tablet turned to landscape): the
         * open search closes then, or its dialog would be hidden with the bar and the page would stay locked.
         */
        closeWhen?: string;
        /** What the empty field says it takes (Status-Phone.dc.html, Catalog-Phone.dc.html). */
        placeholder?: string;
        /** A hit that leads nowhere (the account may not open it) is shown as text, not as a button. */
        selectable?: (result: T) => boolean;
        open?: boolean;
    } = $props();

    // svelte-ignore state_referenced_locally
    const search = new Search<T>(lookup, SEARCH_DELAY_MS, minLength);
    let trigger = $state<HTMLButtonElement | null>(null);
    let field = $state<HTMLInputElement | null>(null);

    const more = $derived(t('search.more', { count: search.results.length }));

    // Announced only once there is an answer: never "no results" while the
    // search still waits or asks.
    const announcement = $derived.by(() => {
        if (!search.open || search.status === 'waiting') {
            return '';
        }
        if (search.status === 'error') {
            return t('search.error');
        }
        if (search.status === 'short') {
            return t('search.short', { n: minLength });
        }
        if (search.status !== 'done') {
            return '';
        }
        if (search.truncated) {
            return more;
        }

        return search.results.length === 0
            ? t('search.empty', { query: search.query })
            : search.results.length === 1
              ? t('search.count.one')
              : t('search.count.other', { count: search.results.length });
    });

    $effect(() => {
        if (!closeWhen || !open) {
            return;
        }
        const wide = window.matchMedia(closeWhen);
        const change = () => {
            if (wide.matches) {
                open = false;
                // The magnifier is hidden with the bar, so the focus goes to the page.
                void tick().then(() =>
                    document.getElementById('main')?.focus(),
                );
            }
        };
        wide.addEventListener('change', change);

        return () => wide.removeEventListener('change', change);
    });

    function keydown(event: KeyboardEvent): void {
        if (event.key === 'Escape' && search.escape()) {
            event.preventDefault();
            // The result with the focus goes away with the list: the focus
            // goes back to the field, inside the dialog.
            field?.focus();
        }
    }

    function pick(result: T): void {
        onpick(result);
        open = false;
    }
</script>

<button
    bind:this={trigger}
    type="button"
    class="tr-icon-button"
    aria-label={t('search.open')}
    aria-haspopup="dialog"
    onclick={() => (open = true)}
>
    <SearchIcon class="size-5" aria-hidden="true" />
</button>

<Dialog
    bind:open
    {label}
    returnFocus={trigger}
    showClose={false}
    onclose={() => search.stop()}
>
    <!-- Escape anywhere in the search (field or a result) closes the list
         first; the dialog closes on the second. -->
    <div class="tr-search" role="presentation" onkeydown={keydown}>
        <!-- The field and "Cancel" in one row, as the phone artboards draw the open search. -->
        <div class="tr-search-bar">
            <Field
                purpose="search"
                bind:input={field}
                {label}
                hideLabel
                {placeholder}
                value={search.query}
                oninput={(event) => search.type(event.currentTarget.value)}
            />
            <button
                type="button"
                class="tr-button"
                data-dialog-close
                onclick={() => (open = false)}
            >
                {t('common.cancel')}
            </button>
        </div>
        <p class="sr-only" aria-live="polite">{announcement}</p>
        {#if !search.open && hint && search.query.trim() === ''}
            <p class="tr-search-hint">{hint}</p>
        {/if}
        {#if search.open}
            {#if search.status === 'short'}
                <p class="tr-search-hint">
                    {t('search.short', { n: minLength })}
                </p>
            {:else if search.status === 'waiting'}
                <p class="tr-search-waiting">{t('search.waiting')}</p>
            {:else if search.status === 'error'}
                <p class="tr-search-error">{t('search.error')}</p>
            {:else if search.results.length > 0}
                <!-- Above the hits: at their end nobody would see it before scrolling through all of them. -->
                {#if search.truncated}
                    <p class="tr-search-more">{more}</p>
                {/if}
                <ul class="tr-search-results" aria-label={label}>
                    {#each search.results as result, i (i)}
                        <li>
                            {#if selectable(result)}
                                <button
                                    type="button"
                                    class="tr-search-hit"
                                    onpointerdown={(event) =>
                                        event.preventDefault()
                                    }
                                    onclick={() => pick(result)}
                                >
                                    {@render item(result)}
                                </button>
                            {:else}
                                <div class="tr-search-hit tr-search-hit--info">
                                    {@render item(result)}
                                </div>
                            {/if}
                        </li>
                    {/each}
                </ul>
            {:else if search.status === 'done'}
                <p class="tr-search-empty">
                    {t('search.empty', { query: search.query })}
                </p>
            {/if}
        {/if}
    </div>
</Dialog>
