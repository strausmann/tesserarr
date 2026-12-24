// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Component } from 'svelte';

/** A column of a `DataList` besides the first one (the row header, which every row has). */
export type DataColumn = {
    key: string;
    /** The column heading of the table, and the label of the value in a card. */
    header: string;
    /** The cell keeps one line in a table (a date, a count). */
    nowrap?: boolean;
    /** In a card the value stands without its label (a tag that says it all). */
    bare?: boolean;
};

/** The icon of a row action: a `lucide` icon or any component that takes a size. */
export type RowIcon = Component<{
    size?: number;
    class?: string;
    'aria-hidden'?: boolean | 'true' | 'false';
}>;

/**
 * One thing a row offers besides opening it. A row action is a quick, harmless one (probe, copy, edit). Rare and
 * destructive ones (delete, revoke, lock) live in the danger zone of the detail view, never in a row.
 */
export type RowAction = {
    key: string;
    /** Names the action and the object ("Rename Movies"); it is the accessible name, the tooltip and the menu entry. */
    label: string;
    icon: RowIcon;
    onclick?: () => void;
    href?: string;
    danger?: boolean;
};
