<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'grants.title_short' };
</script>

<script lang="ts">
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import { Link, page, router } from '@inertiajs/svelte';
    import { onDestroy, onMount } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import RowActions from '@/components/ui/RowActions.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { isThrottledError } from '@/lib/throttled';
    import {
        LevelError,
        LevelLoader,
        formatBytes,
        type LevelEntry,
        type LevelPage,
    } from '@/lib/catalog';
    import {
        GrantError,
        Selection,
        bulkGrant,
        errorKey,
        listRules,
        reactivateRule,
        removeRule,
        rescan,
        ruleState,
        searchFolders,
        type Audience,
        type RuleRow,
        type StillVisible,
        type SearchHit,
    } from '@/lib/grants';
    import { t } from '@/lib/i18n';

    // The rules of one media share (Shares.dc.html, task 21): the rule list,
    // the level browser with the state of the rules on each folder and its bulk
    // actions (up to 500 folders, all or nothing), the search over the whole
    // share and the button that has a folder read again. Needs grants.manage;
    // every call checks it again on the server.
    type User = { id: number; username: string };

    let {
        share,
        users,
        users_truncated = false,
    }: {
        share: { id: number; name: string };
        users: User[];
        users_truncated?: boolean;
    } = $props();

    // Removing the share (issue #282: never an action of a row). The server refuses a share that still has rules and
    // answers with the reason; the page stays and shows it.
    const canRemoveShare = $derived(
        ((page.props as { permissions?: string[] }).permissions ?? []).includes(
            'shares.manage',
        ),
    );
    const shareError = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ?? {})
            .share ?? null,
    );
    let removingShare = $state(false);

    const ruleColumns = $derived<DataColumn[]>([
        { key: 'for', header: t('grants.col.for') },
        { key: 'by', header: t('grants.col.by') },
    ]);

    function removeShare(): void {
        router.delete(`/media-shares/${share.id}`, {
            onFinish: () => (removingShare = false),
        });
    }

    const loader = new LevelLoader();
    const selection = new Selection();
    let picked = $state(0);
    let ticks = $state(0);
    let controller: AbortController | null = null;
    let sequence = 0;
    let filterTimer: ReturnType<typeof setTimeout> | null = null;
    let searchTimer: ReturnType<typeof setTimeout> | null = null;
    let searching: AbortController | null = null;

    let rules = $state<RuleRow[]>([]);
    let rulesTotal = $state(0);
    let rulesNext = $state<[string, number] | null>(null);

    let path = $state('');
    let sort = $state<'name' | 'size' | 'mtime'>('name');
    let filter = $state('');
    let entries = $state<LevelEntry[]>([]);
    let next = $state<string | null>(null);
    let total = $state(0);
    let loading = $state(false);
    let failure = $state<string | null>(null);
    let notice = $state<string | null>(null);
    let busy = $state(false);

    let query = $state('');
    let hits = $state<SearchHit[] | null>(null);
    let searchFailure = $state<string | null>(null);

    const locale = $derived(document.documentElement.lang || 'en');
    const audience = $derived<Audience>(
        picked === 0 ? { kind: 'all' } : { kind: 'user', id: picked },
    );
    const crumbs = $derived(path === '' ? [] : path.split('/'));
    const visiblePaths = $derived(entries.map((e) => e.path));
    // The selection is a plain object; `ticks` tells the page that it changed.
    const allTicked = $derived.by(() => {
        void ticks;

        return selection.allOf(visiblePaths);
    });
    const ticked = $derived.by(() => {
        void ticks;

        return selection.size;
    });

    function isTicked(path: string): boolean {
        void ticks;

        return selection.has(path);
    }

    function say(code: string): string {
        return t(errorKey(code));
    }

    // The rate limit has its toast (lib/throttled.ts): no fault of its own, so no text here.
    function sayOf(error: unknown): string {
        return isThrottledError(error)
            ? ''
            : say(error instanceof GrantError ? error.code : 'failed');
    }

    let rulesLoading = $state(false);

    async function loadRules(more = false): Promise<void> {
        // One request for the rules at a time: a second click with the same cursor would append the same rules twice.
        if (more && rulesLoading) return;
        rulesLoading = true;
        try {
            const result = await listRules(share.id, more ? rulesNext : null);
            rules = more ? [...rules, ...result.rules] : result.rules;
            rulesTotal = result.total;
            rulesNext = result.next;
        } catch (error) {
            failure = sayOf(error);
        } finally {
            rulesLoading = false;
        }
    }

    async function show(
        cursor: string | null = null,
        append = false,
    ): Promise<void> {
        controller?.abort();
        controller = new AbortController();
        const mine = ++sequence;
        loading = true;
        failure = null;
        try {
            const page: LevelPage = await loader.load(
                share.id,
                { path, sort, filter: filter.trim(), cursor },
                controller.signal,
            );
            if (mine !== sequence) return;
            entries = append ? [...entries, ...page.entries] : page.entries;
            next = page.next_cursor;
            total = page.total;
        } catch (error) {
            if (
                mine !== sequence ||
                (error instanceof DOMException && error.name === 'AbortError')
            )
                return;
            failure = isThrottledError(error)
                ? null
                : error instanceof LevelError && error.status === 403
                  ? t('catalog.error.forbidden')
                  : t('catalog.error.failed');
        } finally {
            if (mine === sequence) loading = false;
        }
    }

    function go(to: string): void {
        path = to;
        filter = '';
        hits = null;
        void show();
    }

    function typed(): void {
        if (filterTimer) clearTimeout(filterTimer);
        filterTimer = setTimeout(() => void show(), 250);
    }

    function find(): void {
        if (searchTimer) clearTimeout(searchTimer);
        searching?.abort();
        const text = query.trim();
        if (text.length < 2) {
            hits = null;
            searchFailure = null;

            return;
        }
        searchTimer = setTimeout(async () => {
            searching = new AbortController();
            try {
                hits = await searchFolders(share.id, text, searching.signal);
                searchFailure = null;
            } catch (error) {
                if (
                    error instanceof DOMException &&
                    error.name === 'AbortError'
                )
                    return;
                searchFailure = sayOf(error);
            }
        }, 250);
    }

    function tick(entry: LevelEntry): void {
        if (!selection.toggle(entry.path))
            notice = t('grants.error.too_many_paths');
        ticks++;
    }

    function tickAll(): void {
        selection.toggleAll(visiblePaths);
        ticks++;
    }

    /** What an operator must not miss after a revoke: paths without a rule, and folders that stay visible. */
    function leftOver(noRule: string[], stillVisible: StillVisible[]): string {
        const parts: string[] = [];
        if (noRule.length > 0)
            parts.push(
                t('grants.no_rule', {
                    n: noRule.length,
                    paths: noRule.slice(0, 3).join(', '),
                }),
            );
        for (const left of stillVisible.slice(0, 3)) {
            parts.push(
                t('grants.still_visible', {
                    path:
                        left.path === '' ? t('grants.whole_share') : left.path,
                    via:
                        left.via_path === ''
                            ? t('grants.whole_share')
                            : left.via_path,
                    who:
                        left.via_audience === 'all'
                            ? t('grants.everybody')
                            : t('grants.this_account'),
                }),
            );
        }
        if (stillVisible.length > 3)
            parts.push(
                t('grants.still_visible_more', { n: stillVisible.length - 3 }),
            );

        return parts.length === 0 ? '' : ' ' + parts.join(' ');
    }

    async function apply(action: 'grant' | 'revoke'): Promise<void> {
        if (selection.size === 0 || busy) return;
        busy = true;
        notice = null;
        try {
            const result = await bulkGrant(
                share.id,
                selection.paths,
                action,
                audience,
            );
            notice =
                t('grants.done', {
                    changed: result.changed,
                    unchanged: result.unchanged,
                }) + leftOver(result.no_rule, result.still_visible);
            selection.clear();
            ticks++;
            loader.cache.clear();
            await Promise.all([show(), loadRules()]);
        } catch (error) {
            notice = sayOf(error);
        } finally {
            busy = false;
        }
    }

    // Taking a rule away asks first: the access it gives ends at once. The question stands above the list, where the
    // eye is, and takes the focus.
    let removing = $state<RuleRow | null>(null);
    let cancelAsk = $state<HTMLButtonElement | null>(null);
    $effect(() => {
        if (removing !== null) {
            cancelAsk?.focus();
        }
    });

    async function remove(rule: RuleRow): Promise<void> {
        removing = null;
        try {
            const result = await removeRule(rule.id);
            loader.cache.clear();
            notice = t('grants.removed') + leftOver([], result.still_visible);
            await Promise.all([show(), loadRules()]);
        } catch (error) {
            notice = sayOf(error);
        }
    }

    async function reactivate(rule: RuleRow): Promise<void> {
        try {
            await reactivateRule(rule.id);
            loader.cache.clear();
            notice = t('grants.reactivated');
            await Promise.all([show(), loadRules()]);
        } catch (error) {
            notice = sayOf(error);
        }
    }

    async function reread(): Promise<void> {
        try {
            notice =
                (await rescan(share.id, path)) === 'running'
                    ? t('grants.rescan.running')
                    : t('grants.rescan.queued');
        } catch (error) {
            notice = sayOf(error);
        }
    }

    function stateText(entry: LevelEntry): string {
        const state = ruleState(entry.rule);

        return t(state.key, { users: state.users });
    }

    onMount(() => {
        void show();
        void loadRules();
    });

    onDestroy(() => {
        controller?.abort();
        searching?.abort();
        if (filterTimer) clearTimeout(filterTimer);
        if (searchTimer) clearTimeout(searchTimer);
    });
</script>

<AppHead title={t('grants.title', { name: share.name })} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <!-- Under 1024 px the top bar says "Grant rules": the heading then names only the share. -->
            <h1 class="tr-page-title tr-page-title--own">
                <span class="max-lg:sr-only">{t('grants.title_in')}{' '}</span>{
                    share.name
                }
            </h1>
            <p class="tr-lead">{t('grants.lead')}</p>
        </div>
        <!-- The list of shares needs shares.manage: a role that only keeps the rules has nowhere to go back to. -->
        {#if canRemoveShare}
            <Link class="tr-button" href="/media-shares">
                {t('grants.back')}
            </Link>
        {/if}
    </header>

    <p class="tr-sub" role="status" aria-live="polite">{notice ?? ''}</p>

    <section class="tr-panel" aria-labelledby="h-rules">
        <h2 id="h-rules" class="tr-panel-title">{t('grants.rules')}</h2>
        {#if rules.length === 0}
            <p class="tr-sub">{t('grants.rules.empty')}</p>
        {:else}
            {#if removing}
                <div
                    role="alert"
                    class="tr-danger-zone flex flex-col flex-nowrap items-stretch gap-3"
                >
                    <p>
                        {t('grants.remove_ask', {
                            path:
                                removing.path === ''
                                    ? t('grants.whole_share')
                                    : removing.path,
                        })}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="tr-button"
                            bind:this={cancelAsk}
                            onclick={() => (removing = null)}
                        >
                            {t('common.cancel')}
                        </button>
                        <button
                            type="button"
                            class="tr-button tr-button--danger"
                            onclick={() => removing && remove(removing)}
                        >
                            {t('grants.remove')}
                        </button>
                    </div>
                </div>
            {/if}
            <DataList
                label={t('grants.rules_table')}
                rows={rules}
                rowKey={(rule) => rule.id}
                columns={ruleColumns}
                titleHeader={t('grants.col.folder')}
                actionsHeader={t('grants.col.actions')}
            >
                {#snippet title(rule)}
                    <span class="tr-catalog-name">
                        {rule.path === '' ? t('grants.whole_share') : rule.path}
                        {#if rule.orphaned}
                            <span
                                class="tr-tag tr-tag--bad"
                                title={t('grants.orphaned_hint')}
                            >
                                {t('grants.orphaned')}
                            </span>
                        {/if}
                    </span>
                {/snippet}
                <!-- A phone: the folder, then for whom and by whom, in one line. -->
                {#snippet summary(rule)}
                    {@render title(rule)}
                    <span class="tr-sub tr-card-meta">
                        {@render cell(rule, { key: 'for', header: '' })}{
                            ' · '
                        }{rule.created_by ?? '–'}
                    </span>
                {/snippet}
                {#snippet cell(rule, column)}
                    {#if column.key === 'for'}
                        {rule.audience === 'all'
                            ? t('grants.everybody')
                            : rule.username}
                        {#if rule.user_locked}
                            <span
                                class="tr-tag tr-tag--bad"
                                title={t('grants.locked_hint')}
                            >
                                {t('grants.locked')}
                            </span>
                        {/if}
                    {:else}
                        {rule.created_by ?? '–'}
                    {/if}
                {/snippet}
                {#snippet actions(rule)}
                    <RowActions
                        name={
                            rule.path === ''
                                ? t('grants.whole_share')
                                : rule.path
                        }
                        actions={[
                            ...(rule.orphaned
                                ? [
                                      {
                                          key: 'reactivate',
                                          label: t('grants.reactivate'),
                                          icon: RotateCcw,
                                          onclick: () => reactivate(rule),
                                      },
                                  ]
                                : []),
                            // A rule has no page of its own: taking it away stays with the rule, in the menu on a phone.
                            {
                                key: 'remove',
                                label: t('grants.remove'),
                                icon: Trash2,
                                danger: true,
                                onclick: () => (removing = rule),
                            },
                        ]}
                    />
                {/snippet}
            </DataList>
            {#if rulesNext}
                <button
                    type="button"
                    class="tr-button"
                    disabled={rulesLoading}
                    onclick={() => loadRules(true)}
                >
                    {t('catalog.more')}
                </button>
            {/if}
            <p class="tr-sub">{t('grants.rules.total', { n: rulesTotal })}</p>
        {/if}
    </section>

    <section class="tr-panel" aria-labelledby="h-browse">
        <h2 id="h-browse" class="tr-panel-title">{t('grants.browse')}</h2>

        <div class="tr-catalog-bar">
            <label class="tr-catalog-share">
                <span class="tr-field-label">{t('grants.for_user')}</span>
                <select
                    class="tr-field-input"
                    aria-label={t('grants.for_user')}
                    bind:value={picked}
                >
                    <option value={0}>{t('grants.everybody')}</option>
                    {#each users as user (user.id)}
                        <option value={user.id}>{user.username}</option>
                    {/each}
                </select>
            </label>
            <div class="tr-catalog-search">
                <input
                    type="search"
                    class="tr-field-input"
                    aria-label={t('grants.search_all', { name: share.name })}
                    placeholder={t('grants.search_all', { name: share.name })}
                    enterkeyhint="search"
                    autocomplete="off"
                    autocapitalize="none"
                    bind:value={query}
                    oninput={find}
                />
            </div>
        </div>
        {#if users_truncated}
            <p class="tr-sub">{t('grants.users_truncated')}</p>
        {/if}

        {#if searchFailure}
            <p class="tr-sub">{searchFailure}</p>
        {:else if hits !== null}
            {#if hits.length === 0}
                <p class="tr-sub">{t('catalog.empty.nothing_found')}</p>
            {:else}
                <ul class="tr-catalog-list" aria-label={t('grants.hits')}>
                    {#each hits as hit (hit.path)}
                        <li>
                            <button
                                type="button"
                                class="tr-catalog-entry"
                                onclick={() => go(hit.path)}
                            >
                                <span class="tr-catalog-name">{hit.path}</span>
                                <span class="tr-sub">
                                    {formatBytes(hit.size_bytes, locale)}
                                </span>
                            </button>
                        </li>
                    {/each}
                </ul>
            {/if}
        {/if}

        <nav class="tr-catalog-crumbs" aria-label={t('catalog.path')}>
            <button
                type="button"
                class="tr-link-button"
                onclick={() => go('')}
                aria-current={path === '' ? 'location' : undefined}
            >
                {share.name}
            </button>
            {#each crumbs as crumb, index (index)}
                <span aria-hidden="true">/</span>
                <button
                    type="button"
                    class="tr-link-button"
                    onclick={() => go(crumbs.slice(0, index + 1).join('/'))}
                    aria-current={
                        index === crumbs.length - 1 ? 'location' : undefined
                    }
                >
                    {crumb}
                </button>
            {/each}
        </nav>

        <div class="tr-catalog-bar">
            <div class="tr-catalog-search">
                <input
                    type="search"
                    class="tr-field-input"
                    aria-label={t('grants.filter_level')}
                    placeholder={t('grants.filter_level')}
                    autocomplete="off"
                    autocapitalize="none"
                    enterkeyhint="search"
                    bind:value={filter}
                    oninput={typed}
                />
            </div>
            <label class="tr-catalog-share">
                <span class="tr-field-label">{t('grants.sort')}</span>
                <select
                    class="tr-field-input"
                    aria-label={t('grants.sort')}
                    bind:value={sort}
                    onchange={() => show()}
                >
                    <option value="name">{t('grants.sort.name')}</option>
                    <option value="size">{t('grants.sort.size')}</option>
                    <option value="mtime">{t('grants.sort.mtime')}</option>
                </select>
            </label>
            <button type="button" class="tr-button" onclick={reread}>
                {t('grants.rescan')}
            </button>
        </div>

        <!-- The bar sticks to the foot of the list, never over the search and the sorting above it. -->
        <div class="tr-grant-list">
            {#if failure}
                <p class="tr-sub" role="alert">{failure}</p>
            {:else if !loading && entries.length === 0}
                <EmptyState
                    title={t('grants.level.empty')}
                    body={
                        filter
                            ? t('catalog.empty.nothing_found')
                            : t('grants.level.empty_body')
                    }
                />
            {:else}
                <label class="tr-check">
                    <input
                        type="checkbox"
                        checked={allTicked}
                        onchange={tickAll}
                        aria-label={t('grants.select_all')}
                    />
                    <span>{t('grants.select_all')}</span>
                </label>
                <ul
                    class="tr-catalog-list"
                    aria-label={t('catalog.titles')}
                    aria-busy={loading}
                >
                    {#each entries as entry (entry.path)}
                        <li class="tr-catalog-item tr-grant-row">
                            <label class="tr-check">
                                <input
                                    type="checkbox"
                                    aria-label={t('grants.select', {
                                        name: entry.name,
                                    })}
                                    checked={isTicked(entry.path)}
                                    onchange={() => tick(entry)}
                                />
                            </label>
                            <button
                                type="button"
                                class="tr-catalog-entry"
                                onclick={() => go(entry.path)}
                            >
                                <span class="tr-catalog-name">
                                    {entry.name}
                                </span>
                                <span class="tr-sub">
                                    {stateText(entry)}{#if
                                        entry.visibility === 'full'
                                    }
                                        {' · '}
                                        {formatBytes(entry.size_bytes, locale)}
                                    {/if}
                                </span>
                            </button>
                        </li>
                    {/each}
                </ul>
                {#if next}
                    <button
                        type="button"
                        class="tr-button"
                        disabled={loading}
                        onclick={() => show(next, true)}
                    >
                        {t('catalog.more')}
                    </button>
                {/if}
                <p class="tr-sub">{t('catalog.total', { n: total })}</p>
            {/if}

            <div
                class="tr-grant-bar"
                role="group"
                aria-label={t('grants.bulk')}
            >
                <span class="tr-sub" aria-live="polite">
                    {t('grants.selected', { n: ticked })}
                </span>
                <button
                    type="button"
                    class="tr-button tr-button--primary"
                    disabled={ticked === 0 || busy}
                    onclick={() => apply('grant')}
                >
                    {t('grants.give')}
                </button>
                <button
                    type="button"
                    class="tr-button"
                    disabled={ticked === 0 || busy}
                    onclick={() => apply('revoke')}
                >
                    {t('grants.take')}
                </button>
            </div>
        </div>
    </section>

    <section class="tr-panel tr-danger-zone" aria-labelledby="h-danger">
        <div class="flex flex-1 flex-col gap-1">
            <h2 id="h-danger" class="tr-panel-title">{t('grants.danger')}</h2>
            <p class="tr-sub">{t('grants.danger.body')}</p>
            {#if shareError}
                <p class="tr-error" role="alert">{shareError}</p>
            {/if}
        </div>
        {#if canRemoveShare}
            <button
                type="button"
                class="tr-button tr-button--danger"
                onclick={() => (removingShare = true)}
            >
                {t('media_shares.remove', { name: share.name })}
            </button>
        {/if}
    </section>
</div>

<Dialog
    open={removingShare}
    title={t('media_shares.remove_confirm.title', { name: share.name })}
    onclose={() => (removingShare = false)}
>
    <p>{t('media_shares.remove_confirm.body')}</p>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (removingShare = false)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={removeShare}
        >
            {t('media_shares.remove', { name: share.name })}
        </button>
    {/snippet}
</Dialog>
