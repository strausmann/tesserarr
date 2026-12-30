<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts" module>
    let nextListId = 0;
</script>

<script lang="ts" generics="Row">
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import { Link } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import type { Snippet } from 'svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { t } from '@/lib/i18n';
    import { useCompact } from '@/lib/media.svelte';

    /**
     * The one list of the interface (issue #15, issue #282): a table on a wide screen, a stack of cards on a phone.
     * Both are drawn from the same rows, and only one of them is in the page at a time, so a screen reader meets a
     * real table or a real list, never a table pulled apart by style.
     *
     * - The first cell of a row, `title`, names the row: the row header of the table, the head of the card.
     * - `cell` draws every other column; a card shows it with the column heading as its label.
     * - `open` makes the row a link: the title holds the link, and a chevron of 44 px at the end of the row opens the
     *   same place for a thumb, with an accessible name of its own. The chevron is no second stop for the keyboard
     *   (`tabindex="-1"`): the link in the title is the one.
     * - `actions` is a snippet drawing the quick actions of the row (`RowActions`).
     * - `groupOf` sorts rows under group headings (a heading row in the table, a heading above a list in cards).
     * - Cells wrap, nothing has a minimum width: the table never scrolls sideways at a width it is shown at.
     */
    let {
        label,
        rows,
        rowKey,
        columns,
        titleHeader,
        title,
        cell,
        head = undefined,
        summary = undefined,
        actions = undefined,
        actionsHeader = '',
        open = undefined,
        groupOf = undefined,
        current = undefined,
        rowAttrs = undefined,
        tableClass = '',
        detail = undefined,
        detailOf = undefined,
    }: {
        /**
         * What opens right under a row, in the row's own place (a card holds it in the card, a table in a row of its
         * own that spans all columns), for the row `detailOf` names: the detail of a token is next to the token, not
         * behind the whole list.
         */
        detail?: Snippet<[Row]>;
        detailOf?: (row: Row) => boolean;
        /** Names the table or the list. */
        label: string;
        rows: Row[];
        rowKey: (row: Row) => string | number;
        columns: DataColumn[];
        titleHeader: string;
        title: Snippet<[Row]>;
        cell: Snippet<[Row, DataColumn]>;
        /**
         * A card that is shorter than the table row: instead of the title and one labelled line per column, the card
         * shows what this snippet draws (a bold line of what happened, a line "who · origin · time"). The table keeps its
         * columns.
         */
        summary?: Snippet<[Row]>;
        /** Draws a column heading when it is more than the text of the column (a role name with its members). */
        head?: Snippet<[DataColumn]>;
        actions?: Snippet<[Row]>;
        /** The heading of the actions column (it is read, not shown). */
        actionsHeader?: string;
        /**
         * The chevron at the end of the row, 44 px, named by `label` ("Open Noa"): without `href` a button that opens a
         * dialog, with `href` a link. The link in the title is the stop for the keyboard (the chevron has
         * `tabindex="-1"`), the chevron is the target for a thumb and for a screen reader that touches it.
         */
        open?: {
            href?: (row: Row) => string;
            label: (row: Row) => string;
            onclick?: (row: Row) => void;
        };
        groupOf?: (row: Row) => string | null;
        current?: (row: Row) => boolean;
        /** Data attributes of the row (a test finds a row by them). */
        rowAttrs?: (row: Row) => Record<`data-${string}`, string>;
        tableClass?: string;
    } = $props();

    const compact = useCompact();
    const hasEnd = $derived(actions !== undefined || open !== undefined);

    // The list switches between a table and cards when the window crosses the breakpoint. The element that had the
    // focus is gone with the old markup; the focus goes to the same control of the same row in the new one (the
    // keyboard user who widens a window does not start again from the top of the page).
    const listId = `tr-list-${nextListId++}`;
    const focusable =
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])';
    let heldFocus: { key: string; index: number } | null = null;

    $effect.pre(() => {
        void compact.matches;
        const active = document.activeElement;
        const row =
            active instanceof HTMLElement
                ? active.closest<HTMLElement>(`[data-list="${listId}"]`)
                : null;
        heldFocus =
            row &&
            active instanceof HTMLElement &&
            row.dataset.rowKey !== undefined
                ? {
                      key: row.dataset.rowKey,
                      index: [
                          ...row.querySelectorAll<HTMLElement>(focusable),
                      ].indexOf(active),
                  }
                : null;
    });

    $effect(() => {
        void compact.matches;
        const held = heldFocus;
        if (held === null) {
            return;
        }
        heldFocus = null;
        void tick().then(() => {
            const row = [
                ...document.querySelectorAll<HTMLElement>(
                    `[data-list="${listId}"]`,
                ),
            ].find((el) => el.dataset.rowKey === held.key);
            const controls = row
                ? [...row.querySelectorAll<HTMLElement>(focusable)]
                : [];
            (controls[held.index] ?? controls[0])?.focus();
        });
    });

    // Rows in runs of the same group; without `groupOf` one run holds them all.
    const runs = $derived.by(() => {
        const result: { group: string | null; rows: Row[] }[] = [];
        for (const row of rows) {
            const group = groupOf ? groupOf(row) : null;
            const last = result[result.length - 1];
            if (last && last.group === group) {
                last.rows.push(row);
            } else {
                result.push({ group, rows: [row] });
            }
        }

        return result;
    });
</script>

{#snippet chevron(row: Row)}
    {#if open}
        {@const href = open.href?.(row) ?? null}
        {#if href === null}
            <!-- A row that opens a dialog: the chevron is the button, so it has the name and says what it opens. -->
            <button
                type="button"
                class="tr-row-open"
                aria-haspopup="dialog"
                aria-label={open.label?.(row)}
                title={open.label?.(row)}
                onclick={() => open?.onclick?.(row)}
            >
                <ChevronRight size={20} aria-hidden="true" />
            </button>
        {:else if href.startsWith('#')}
            <!-- A second way to the place of the link in the title, for a thumb: a screen reader has the title. -->
            <a
                {href}
                class="tr-row-open"
                tabindex="-1"
                aria-hidden="true"
                onclick={() => open?.onclick?.(row)}
            >
                <ChevronRight size={20} aria-hidden="true" />
            </a>
        {:else}
            <Link {href} class="tr-row-open" tabindex={-1} aria-hidden="true">
                <ChevronRight size={20} aria-hidden="true" />
            </Link>
        {/if}
    {/if}
{/snippet}

{#snippet cardList(run: { group: string | null; rows: Row[] })}
    <!-- With a `summary` the rows are lines of one list, divided by rules, not a card each. -->
    <ul
        class="tr-cards"
        class:tr-cards--lines={summary !== undefined}
        aria-label={run.group ?? label}
    >
        {#each run.rows as row (rowKey(row))}
            <li
                class="tr-card"
                data-list={listId}
                data-row-key={rowKey(row)}
                aria-current={current?.(row) ? 'true' : undefined}
                {...rowAttrs?.(row)}
            >
                <div class="tr-card-head">
                    <div class="tr-card-title">
                        {#if summary}
                            {@render summary(row)}
                        {:else}
                            {@render title(row)}
                        {/if}
                    </div>
                    {#if hasEnd}
                        <div class="tr-card-end">
                            {@render actions?.(row)}
                            {@render chevron(row)}
                        </div>
                    {/if}
                </div>
                {#if !summary && columns.length > 0}
                    <div class="tr-card-facts">
                        {#each columns as column (column.key)}
                            <div class="tr-card-fact" data-column={column.key}>
                                {#if !column.bare}
                                    <span class="tr-card-label">
                                        {#if head}
                                            {@render head(column)}
                                        {:else}
                                            {column.header}
                                        {/if}
                                    </span>
                                {/if}
                                <div class="tr-card-value">
                                    {@render cell(row, column)}
                                </div>
                            </div>
                        {/each}
                    </div>
                {/if}
                {#if detail && detailOf?.(row)}
                    <div class="tr-card-detail">{@render detail(row)}</div>
                {/if}
            </li>
        {/each}
    </ul>
{/snippet}

{#if compact.matches}
    {#each runs as run}
        {#if run.group !== null}
            <h3 class="tr-cards-group">{run.group}</h3>
        {/if}
        {@render cardList(run)}
    {/each}
{:else}
    <div class="tr-table-wrap">
        <table class="tr-table {tableClass}" aria-label={label}>
            <thead>
                <tr>
                    <th scope="col">{titleHeader}</th>
                    {#each columns as column (column.key)}
                        <th scope="col">
                            {#if head}
                                {@render head(column)}
                            {:else}
                                {column.header}
                            {/if}
                        </th>
                    {/each}
                    {#if hasEnd}
                        <th scope="col">
                            <span class="sr-only">
                                {actionsHeader || t('row.actions')}
                            </span>
                        </th>
                    {/if}
                </tr>
            </thead>
            <tbody>
                {#each runs as run}
                    {#if run.group !== null}
                        <tr>
                            <th
                                scope="colgroup"
                                colspan={columns.length + 1 + (hasEnd ? 1 : 0)}
                            >
                                {run.group}
                            </th>
                        </tr>
                    {/if}
                    {#each run.rows as row (rowKey(row))}
                        <tr
                            data-list={listId}
                            data-row-key={rowKey(row)}
                            aria-current={current?.(row) ? 'true' : undefined}
                            {...rowAttrs?.(row)}
                        >
                            <th scope="row">{@render title(row)}</th>
                            {#each columns as column (column.key)}
                                <td class:tr-nowrap={column.nowrap}>
                                    {@render cell(row, column)}
                                </td>
                            {/each}
                            {#if hasEnd}
                                <td class="tr-row-end">
                                    <div class="tr-row-end-inner">
                                        {@render actions?.(row)}
                                        {@render chevron(row)}
                                    </div>
                                </td>
                            {/if}
                        </tr>
                        {#if detail && detailOf?.(row)}
                            <tr class="tr-detail-row">
                                <td
                                    colspan={
                                        columns.length + 1 + (hasEnd ? 1 : 0)
                                    }
                                >
                                    {@render detail(row)}
                                </td>
                            </tr>
                        {/if}
                    {/each}
                {/each}
            </tbody>
        </table>
    </div>
{/if}
