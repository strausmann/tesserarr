<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import DataList from '@/components/ui/DataList.svelte';
    import RowActions from '@/components/ui/RowActions.svelte';
    import type { DataColumn } from '@/lib/data-list';

    // Only for the tests of DataList and RowActions: a list of two columns with every feature switched on.
    type Item = { id: number; name: string; role: string; group: string };
    let {
        rows,
        withActions = true,
        withOpen = 'link',
        actionCount = 2,
        onedit = () => {},
        onremove = () => {},
        onopen = () => {},
        withSummary = false,
        withDetail = false,
    }: {
        withDetail?: boolean;
        withSummary?: boolean;
        rows: Item[];
        withActions?: boolean;
        withOpen?: 'link' | 'hash' | 'dialog' | 'none';
        actionCount?: 1 | 2;
        onedit?: (row: Item) => void;
        onremove?: (row: Item) => void;
        onopen?: (row: Item) => void;
    } = $props();

    const columns: DataColumn[] = [
        { key: 'role', header: 'Role' },
        { key: 'when', header: 'When', nowrap: true, bare: true },
    ];
    const open = $derived(
        withOpen === 'link'
            ? {
                  href: (row: Item) => `/things/${row.id}`,
                  label: (row: Item) => `Open ${row.name}`,
              }
            : withOpen === 'hash'
              ? {
                    href: () => '#detail',
                    label: (row: Item) => `Open ${row.name}`,
                    onclick: onopen,
                }
              : withOpen === 'dialog'
                ? { label: (row: Item) => `Open ${row.name}`, onclick: onopen }
                : undefined,
    );
</script>

{#snippet more(row: Item)}
    <p class="more">More about {row.name}</p>
{/snippet}
{#snippet did(row: Item)}
    <span class="what">{row.name} did something</span>
{/snippet}

<DataList
    label="Things"
    {rows}
    rowKey={(row) => row.id}
    {columns}
    titleHeader="Name"
    actionsHeader=""
    {open}
    groupOf={(row) => row.group}
    current={(row) => row.id === 1}
    rowAttrs={(row) => ({ 'data-thing': String(row.id) })}
    summary={withSummary ? did : undefined}
    detail={withDetail ? more : undefined}
    detailOf={(row) => row.id === 2}
>
    {#snippet title(row)}
        <span class="title">{row.name}</span>
    {/snippet}
    {#snippet cell(row, column)}
        {column.key === 'role' ? row.role : 'now'}
    {/snippet}
    {#snippet actions(row)}
        {#if withActions}
            <RowActions
                name={row.name}
                actions={[
                    {
                        key: 'edit',
                        label: `Edit ${row.name}`,
                        icon: Pencil,
                        onclick: () => onedit(row),
                    },
                    ...(actionCount === 2
                        ? [
                              {
                                  key: 'remove',
                                  label: `Remove ${row.name}`,
                                  icon: Trash2,
                                  danger: true,
                                  onclick: () => onremove(row),
                              },
                          ]
                        : []),
                ]}
            />
        {/if}
    {/snippet}
</DataList>
