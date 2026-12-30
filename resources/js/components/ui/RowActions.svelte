<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    let counter = 0;
</script>

<script lang="ts">
    import Ellipsis from '@lucide/svelte/icons/ellipsis';
    import { Link } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import type { RowAction } from '@/lib/data-list';
    import { t } from '@/lib/i18n';
    import { useCompact } from '@/lib/media.svelte';

    /**
     * What a row offers besides opening it (issue #15, issue #282). On a wide screen each action is an icon button of
     * 44 px; on a phone several of them fold into one "More" button that opens a short menu with the actions written
     * out. One action stays an icon button: a menu of one entry would only add a tap.
     *
     * The menu follows the menu button pattern: the button says it opens a menu (`aria-haspopup`, `aria-expanded`),
     * the arrow keys, Home and End move between the entries, Escape closes it and gives the focus back to the button,
     * a tap beside it closes it.
     */
    let { actions, name }: { actions: RowAction[]; name: string } = $props();

    const id = `tr-row-menu-${++counter}`;
    const compact = useCompact();
    const folded = $derived(compact.matches && actions.length > 1);

    let open = $state(false);
    let trigger = $state<HTMLButtonElement>();
    let menu = $state<HTMLElement>();

    const entries = (): HTMLElement[] =>
        menu
            ? [...menu.querySelectorAll<HTMLElement>('[role="menuitem"]')]
            : [];

    async function show(): Promise<void> {
        open = true;
        // The menu is in the page after one tick, and `menu` is bound a tick later.
        await tick();
        await tick();
        entries()[0]?.focus();
    }

    function hide(refocus: boolean): void {
        open = false;
        if (refocus) {
            trigger?.focus();
        }
    }

    function keydown(event: KeyboardEvent): void {
        const items = entries();
        const at = items.indexOf(document.activeElement as HTMLElement);
        const jump: Record<string, number> = {
            ArrowDown: (at + 1) % items.length,
            ArrowUp: (at - 1 + items.length) % items.length,
            Home: 0,
            End: items.length - 1,
        };
        if (event.key in jump) {
            event.preventDefault();
            items[jump[event.key]]?.focus();
        } else if (event.key === 'Escape') {
            // Escape closes the menu, not the dialog or the page behind it.
            event.preventDefault();
            event.stopPropagation();
            hide(true);
        } else if (event.key === 'Tab') {
            hide(false);
        }
    }

    function outside(event: PointerEvent): void {
        const target = event.target as Node;
        if (open && !menu?.contains(target) && !trigger?.contains(target)) {
            hide(false);
        }
    }

    function run(action: RowAction): void {
        hide(true);
        action.onclick?.();
    }
</script>

<svelte:window onpointerdown={outside} />

{#if folded}
    <div class="tr-menu-anchor">
        <button
            bind:this={trigger}
            type="button"
            class="tr-icon-button"
            aria-haspopup="menu"
            aria-expanded={open}
            aria-controls={id}
            aria-label={t('row.more', { name })}
            title={t('row.more', { name })}
            onclick={() => (open ? hide(false) : show())}
        >
            <Ellipsis size={18} aria-hidden="true" />
        </button>
        {#if open}
            <!-- svelte-ignore a11y_interactive_supports_focus -->
            <div
                bind:this={menu}
                {id}
                class="tr-menu"
                role="menu"
                aria-label={t('row.more', { name })}
                onkeydown={keydown}
            >
                {#each actions as action (action.key)}
                    {#if action.href}
                        <Link
                            href={action.href}
                            class="tr-menu-item"
                            role="menuitem"
                            tabindex={-1}
                            onclick={() => hide(false)}
                        >
                            <action.icon size={18} aria-hidden="true" />
                            <span>{action.label}</span>
                        </Link>
                    {:else}
                        <button
                            type="button"
                            class="tr-menu-item"
                            class:tr-menu-item--danger={action.danger}
                            role="menuitem"
                            tabindex={-1}
                            onclick={() => run(action)}
                        >
                            <action.icon size={18} aria-hidden="true" />
                            <span>{action.label}</span>
                        </button>
                    {/if}
                {/each}
            </div>
        {/if}
    </div>
{:else}
    {#each actions as action (action.key)}
        {#if action.href}
            <Link
                href={action.href}
                class="tr-icon-button"
                aria-label={action.label}
                title={action.label}
            >
                <action.icon size={18} aria-hidden="true" />
            </Link>
        {:else}
            <button
                type="button"
                class="tr-icon-button"
                class:tr-icon-button--danger={action.danger}
                aria-label={action.label}
                title={action.label}
                onclick={() => action.onclick?.()}
            >
                <action.icon size={18} aria-hidden="true" />
            </button>
        {/if}
    {/each}
{/if}
