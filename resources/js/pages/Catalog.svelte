<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'nav.catalog' };
</script>

<script lang="ts">
    import OpenLink from '@/components/OpenLink.svelte';
    import { Link } from '@inertiajs/svelte';
    import { onDestroy, onMount } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { isThrottledError } from '@/lib/throttled';
    import EmptyState from '@/components/EmptyState.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import {
        LevelError,
        LevelLoader,
        Prefetcher,
        formatBytes,
        loadPlexLibraries,
        searchCatalog,
        MIN_SEARCH,
        type CatalogHit,
        plexEmpty,
        neighbours,
        readLetter,
        withLetter,
        readView,
        writeView,
        type LevelEntry,
        type LevelPage,
        type LevelQuery,
        type PlexProp,
        type PlexRead,
    } from '@/lib/catalog';
    import { t } from '@/lib/i18n';
    import { throttledText } from '@/lib/throttled';
    import { useSearch } from '@/lib/search-bar.svelte';

    // The catalogue (Catalog.dc.html, task 21): the media shares the account
    // sees, one level of a share at a time, 50 titles per page, with a jump
    // bar of initial letters. The server cuts every level to what the
    // account may see; the page only shows it. `keeps_rules` and `sees_all`
    // decide what the empty state offers, never what the API answers.
    // Plex (task 21): the page knows which servers are connected and, for an
    // account that sees everything, asks for their libraries; the empty state
    // says what is true (connected, not readable, no connection) and the
    // libraries are shown grouped by server.
    type Share = { id: number; name: string };

    let {
        shares,
        sees_all = false,
        keeps_rules = false,
        plex = { can_open: false, servers: [] },
    }: {
        shares: Share[];
        sees_all?: boolean;
        keeps_rules?: boolean;
        plex?: PlexProp;
    } = $props();

    let plexRead = $state<PlexRead>({ state: 'idle' });
    const plexKind = $derived(plexEmpty(plex, sees_all, plexRead));
    const plexServers = $derived(
        plexRead.state === 'answered' ? plexRead.servers : [],
    );
    const plexLibraryCount = $derived(
        plexServers.reduce((sum, server) => sum + server.libraries.length, 0),
    );
    const plexFailing = $derived(
        plexServers.filter((server) => server.error !== null),
    );
    const plexNames = $derived(
        plex.servers.map((server) => server.name).join(', '),
    );

    async function readPlex(): Promise<void> {
        if (!sees_all || plex.servers.length === 0) return;
        plexRead = { state: 'loading' };
        const servers = await loadPlexLibraries();
        if (servers === null) {
            plexRead = { state: 'failed' };
        } else if (Array.isArray(servers)) {
            plexRead = { state: 'answered', servers };
        } else {
            plexRead = { state: 'throttled', seconds: servers.throttled };
        }
    }

    const KNOWN_TYPES = ['movie', 'show', 'artist', 'photo'];

    function typeLabel(type: string): string {
        return KNOWN_TYPES.includes(type)
            ? t(`catalog.plex.type.${type}`)
            : type;
    }

    function reason(error: string | null): string {
        return t(`connections.error.${error ?? 'unreachable'}`);
    }

    function wantedShare(visible: Share[]): number | null {
        const wanted = Number(
            new URLSearchParams(location.search).get('share'),
        );

        return visible.find((share) => share.id === wanted)?.id ?? null;
    }

    const loader = new LevelLoader();
    const prefetcher = new Prefetcher(loader);
    let jump: AbortController | null = null;
    let sequence = 0;
    let filterTimer: ReturnType<typeof setTimeout> | null = null;

    // The friend's list of shares links here with `?share=<id>` (task 21a); an id the account does not see is no choice.
    // svelte-ignore state_referenced_locally
    let shareId = $state<number | null>(
        wantedShare(shares) ?? shares[0]?.id ?? null,
    );
    let path = $state('');
    let view = $state<string>('list');
    let sort = $state<'name' | 'size' | 'mtime'>('name');
    let filter = $state('');
    let filterFocused = $state(false);
    let letter = $state<string | null>(null);
    let entries = $state<LevelEntry[]>([]);
    let letters = $state<string[]>([]);
    let total = $state(0);
    let next = $state<string | null>(null);
    let previous = $state<string | null>(null);
    let loading = $state(false);
    let failure = $state<string | null>(null);

    const locale = $derived(document.documentElement.lang || 'en');
    const crumbs = $derived(path === '' ? [] : path.split('/'));

    function query(extra: LevelQuery = {}): LevelQuery {
        return {
            path,
            sort,
            filter: filter.trim(),
            startsWith: letter,
            ...extra,
        };
    }

    function apply(
        page: LevelPage,
        mode: 'replace' | 'append' | 'prepend',
    ): void {
        entries =
            mode === 'append'
                ? [...entries, ...page.entries]
                : mode === 'prepend'
                  ? [...page.entries, ...entries]
                  : page.entries;
        total = page.total;
        // Loading forward keeps the way back of the first page, and the other way round.
        if (mode !== 'prepend') next = page.next_cursor;
        if (mode !== 'append') previous = page.previous_cursor;
        letters = page.letters;
    }

    async function show(
        extra: LevelQuery = {},
        mode: 'replace' | 'append' | 'prepend' = 'replace',
    ): Promise<void> {
        if (shareId === null) return;
        // A new jump cancels the one before it, and an answer of the earlier one is dropped.
        jump?.abort();
        prefetcher.cancel();
        jump = new AbortController();
        const mine = ++sequence;
        loading = true;
        failure = null;
        try {
            const page = await loader.load(shareId, query(extra), jump.signal);
            if (mine !== sequence) return;
            apply(page, mode);
            const around = neighbours(page.letters, letter).map((l) =>
                query({ startsWith: l, cursor: null }),
            );
            prefetcher.schedule(shareId, around);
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

    function open(entry: LevelEntry): void {
        path = entry.path;
        letter = null;
        filter = '';
        void show();
    }

    function climb(depth: number): void {
        path = crumbs.slice(0, depth).join('/');
        letter = null;
        filter = '';
        void show();
    }

    function chooseShare(event: Event): void {
        shareId = Number((event.currentTarget as HTMLSelectElement).value);
        path = '';
        letter = null;
        filter = '';
        void show();
    }

    function jumpTo(chosen: string | null): void {
        letter = chosen;
        history.replaceState(
            history.state,
            '',
            withLetter(location.href, chosen),
        );
        void show({ cursor: null });
    }

    function typed(): void {
        if (filterTimer) clearTimeout(filterTimer);
        filterTimer = setTimeout(() => {
            letter = null;
            void show({ cursor: null });
        }, 250);
    }

    // The magnifier of the top bar on a phone (Catalog-Phone.dc.html): folder names over every share the account sees.
    // The server cuts the hits to what the grant gate shows; a hit opens that folder in its share.
    const found = new Map<string, CatalogHit>();
    useSearch(() => ({
        label: t('search.catalog.label'),
        hint: t('search.catalog.hint'),
        placeholder: t('search.catalog.placeholder'),
        minLength: MIN_SEARCH,
        lookup: async (query, signal) => {
            const { hits, truncated } = await searchCatalog(query, signal);
            found.clear();

            const results = hits.map((hit) => {
                const key = `${hit.share_id}:${hit.path}`;
                found.set(key, hit);

                return {
                    key,
                    name: hit.name,
                    sub: [
                        hit.share_name,
                        hit.path,
                        hit.size_bytes === null
                            ? null
                            : formatBytes(hit.size_bytes, locale),
                    ]
                        .filter(Boolean)
                        .join(' · '),
                };
            });

            return { results, truncated };
        },
        onpick: (result) => {
            const hit = found.get(result.key);
            if (!hit) return;
            shareId = hit.share_id;
            path = hit.path;
            letter = null;
            filter = '';
            void show();
        },
    }));

    function more(): void {
        if (next) void show({ cursor: next }, 'append');
    }

    function before(): void {
        if (previous) void show({ cursor: previous }, 'prepend');
    }

    // A letter that is hovered or touched is loaded in the background before it is chosen.
    function warm(chosen: string): void {
        if (shareId !== null)
            prefetcher.schedule(shareId, [
                query({ startsWith: chosen, cursor: null }),
            ]);
    }

    let viewRead = false;

    $effect(() => {
        // Written only after the stored choice was read, so a first visit never overwrites it.
        const chosen = view === 'grid' ? 'grid' : 'list';
        if (viewRead) writeView(window.localStorage, chosen);
    });

    onMount(() => {
        view = readView(window.localStorage);
        viewRead = true;
        letter = readLetter(location.search);
        void show();
        void readPlex();
    });

    onDestroy(() => {
        jump?.abort();
        prefetcher.cancel();
        if (filterTimer) clearTimeout(filterTimer);
    });

    function counts(entry: LevelEntry): string {
        if (entry.visibility === 'path') return t('catalog.name_only');

        const n = entry.entry_count ?? 0;

        return t(n === 1 ? 'catalog.items_one' : 'catalog.items', { n });
    }
</script>

{#snippet nothing(aboutPlex: boolean)}
    {#if aboutPlex && plexRead.state === 'throttled'}
        <p class="tr-sub" role="status">{throttledText(plexRead.seconds)}</p>
    {:else if aboutPlex && plexKind === 'loading'}
        <p class="tr-sub" role="status">{t('catalog.plex.loading')}</p>
    {:else}
        <div class="tr-empty">
            {#if aboutPlex && plexKind === 'failed'}
                <h2 class="tr-empty-title">
                    {t('catalog.empty.plex_failed_title')}
                </h2>
                {#each
                    plexFailing.length > 0
                        ? plexFailing.map((server) => ({
                              name: server.connection.name,
                              slug: server.connection.slug,
                              error: server.error,
                          }))
                        : plex.servers.map((server) => ({
                              name: server.name,
                              slug: server.slug,
                              error: null,
                          })) as server (server.slug)
                }
                    <p class="tr-empty-body">
                        {t('catalog.empty.plex_failed_body', {
                            name: server.name,
                        })}
                        <span class="tr-empty-reason">
                            {reason(server.error)}
                        </span>
                    </p>
                {/each}
            {:else}
                <h2 class="tr-empty-title">{t('catalog.empty.title')}</h2>
                <p class="tr-empty-body">
                    {#if aboutPlex && plexKind === 'connected'}
                        {t('catalog.empty.plex_connected', {
                            names: plexNames,
                        })}
                    {:else if aboutPlex && plexKind === 'unread' && keeps_rules}
                        {t('catalog.empty.body_share_only')}
                    {:else}
                        {keeps_rules
                            ? t('catalog.empty.body_keeper')
                            : t('catalog.empty.body')}
                    {/if}
                </p>
            {/if}
            {#if
                keeps_rules ||
                (aboutPlex && plexKind === 'failed' && plex.can_open)
            }
                <div class="tr-empty-action">
                    {#if aboutPlex && plexKind === 'failed' && plex.can_open}
                        {@const first =
                            plexFailing[0]?.connection.slug ??
                            plex.servers[0]?.slug}
                        <Link
                            class="tr-button tr-button--primary"
                            href={`/admin/connections/${first}`}
                        >
                            {t('catalog.empty.check_connection')}
                        </Link>
                    {:else if !aboutPlex || plexKind === 'none'}
                        {#if keeps_rules}
                            <Link
                                class="tr-button tr-button--primary"
                                href="/connections"
                            >
                                {t('catalog.empty.connect')}
                            </Link>
                        {/if}
                    {/if}
                    {#if keeps_rules}
                        <Link class="tr-button" href="/media-shares">
                            {t('catalog.empty.share')}
                        </Link>
                    {/if}
                </div>
            {/if}
        </div>
    {/if}
{/snippet}

{#snippet plexLibraries()}
    <section class="tr-plex" aria-labelledby="tr-plex-title">
        <h2 id="tr-plex-title" class="tr-panel-title">
            {t('catalog.plex.title')}
        </h2>
        {#each plexServers as server (server.connection.id)}
            <div class="tr-plex-server">
                <h3 class="tr-plex-name">{server.connection.name}</h3>
                {#if server.error}
                    <p class="tr-error">
                        {reason(server.error)}
                        {#if plex.can_open}
                            <Link
                                class="tr-row-link"
                                href={`/admin/connections/${server.connection.slug}`}
                            >
                                {t('catalog.empty.check_connection')}
                            </Link>
                        {/if}
                    </p>
                {:else if server.libraries.length === 0}
                    <p class="tr-sub">{t('catalog.plex.none')}</p>
                {:else}
                    <ul
                        class="tr-plex-list"
                        aria-label={t('catalog.plex.libraries', {
                            n: server.libraries.length,
                        })}
                    >
                        {#each server.libraries as library (library.id)}
                            <li class="tr-plex-library">
                                <span class="tr-plex-title">
                                    {library.title}
                                </span>
                                <span class="tr-sub">
                                    {typeLabel(library.type)}
                                </span>
                                {#if library.web_url}
                                    <OpenLink
                                        href={library.web_url}
                                        label={t('catalog.plex.open.named', {
                                            title: library.title,
                                        })}
                                        text={t('catalog.plex.open')}
                                    />
                                {:else}
                                    <span class="tr-sub tr-open-none">
                                        {t('catalog.plex.no_identifier')}
                                        {#if plex.can_open}
                                            <Link
                                                class="tr-row-link"
                                                href={`/admin/connections/${server.connection.slug}`}
                                            >
                                                {t(
                                                    'catalog.plex.read_identifier',
                                                )}
                                            </Link>
                                        {/if}
                                    </span>
                                {/if}
                            </li>
                        {/each}
                    </ul>
                {/if}
            </div>
        {/each}
        {#if shares.length === 0 && keeps_rules}
            <p class="tr-sub">
                {t('catalog.plex.share_hint')}
                <Link class="tr-row-link" href="/media-shares">
                    {t('catalog.empty.share')}
                </Link>
            </p>
        {/if}
    </section>
{/snippet}

<AppHead title={t('nav.catalog')} />

<div class="tr-page">
    <header class="tr-page-header">
        <h1 class="tr-page-title">{t('nav.catalog')}</h1>
    </header>

    <div class="tr-catalog-bar">
        {#if shares.length > 1}
            <label class="tr-catalog-share">
                <span class="tr-field-label">{t('catalog.share')}</span>
                <select
                    class="tr-field-input"
                    onchange={chooseShare}
                    value={shareId}
                >
                    {#each shares as share (share.id)}
                        <option value={share.id}>{share.name}</option>
                    {/each}
                </select>
            </label>
        {/if}
        <!-- On a phone the magnifier of the top bar searches (Catalog-Phone.dc.html has no field here). -->
        <!-- A filter that is in use stays on screen when the window gets narrow: it still cuts the list. -->
        <div
            class={[
                'tr-catalog-search',
                filter === '' && !filterFocused && 'tr-only-wide',
            ]}
        >
            <input
                type="search"
                class="tr-field-input"
                aria-label={t('catalog.search')}
                placeholder={t('catalog.search')}
                enterkeyhint="search"
                autocomplete="off"
                autocapitalize="none"
                bind:value={filter}
                disabled={shares.length === 0}
                oninput={typed}
                onfocus={() => (filterFocused = true)}
                onblur={() => (filterFocused = false)}
            />
        </div>
        <Segmented
            id="tr-catalog-view"
            label={t('catalog.view')}
            bind:value={view}
            options={[
                { value: 'list', label: t('catalog.view.list') },
                { value: 'grid', label: t('catalog.view.grid') },
            ]}
        />
    </div>

    {#if shares.length === 0}
        {#if plexLibraryCount === 0}{@render nothing(true)}{/if}
    {:else}
        <nav class="tr-catalog-crumbs" aria-label={t('catalog.path')}>
            <button
                type="button"
                class="tr-link-button"
                onclick={() => climb(0)}
                aria-current={path === '' ? 'location' : undefined}
            >
                {shares.find((s) => s.id === shareId)?.name}
            </button>
            {#each crumbs as crumb, index (index)}
                <span aria-hidden="true">/</span>
                <button
                    type="button"
                    class="tr-link-button"
                    onclick={() => climb(index + 1)}
                    aria-current={
                        index === crumbs.length - 1 ? 'location' : undefined
                    }
                >
                    {crumb}
                </button>
            {/each}
        </nav>

        {#if letters.length > 0}
            <nav class="tr-catalog-letters" aria-label={t('catalog.letters')}>
                <button
                    type="button"
                    class="tr-catalog-letter"
                    aria-pressed={letter === null}
                    onclick={() => jumpTo(null)}
                >
                    {t('catalog.all')}
                </button>
                {#each letters as l (l)}
                    <button
                        type="button"
                        class="tr-catalog-letter"
                        aria-pressed={letter === l}
                        onclick={() => jumpTo(l)}
                        onpointerenter={() => warm(l)}
                        ontouchstart={() => warm(l)}
                    >
                        {l.toUpperCase()}
                    </button>
                {/each}
            </nav>
        {/if}

        <p class="tr-sub" role="status" aria-live="polite">
            {#if failure}
                {failure}
            {:else if loading && entries.length === 0}
                {t('catalog.loading')}
            {:else}
                {t('catalog.total', { n: total })}
            {/if}
        </p>

        {#if !loading && !failure && entries.length === 0}
            {#if filter || letter}
                <EmptyState title={t('catalog.empty.nothing_found')} />
            {:else if path === ''}
                {@render nothing(false)}
            {:else}
                <EmptyState title={t('catalog.empty.folder')} />
            {/if}
        {:else}
            {#if previous}
                <button
                    type="button"
                    class="tr-button"
                    disabled={loading}
                    onclick={before}
                >
                    {t('catalog.previous')}
                </button>
            {/if}
            <ul
                class="tr-catalog-list"
                data-view={view}
                aria-label={t('catalog.titles')}
                aria-busy={loading}
            >
                {#each entries as entry (entry.path)}
                    <li class="tr-catalog-item">
                        <button
                            type="button"
                            class="tr-catalog-entry"
                            onclick={() => open(entry)}
                        >
                            <span class="tr-catalog-name">{entry.name}</span>
                            <span class="tr-sub">
                                {counts(entry)}{#if entry.visibility === 'full'}
                                    {' · '}{formatBytes(
                                        entry.size_bytes,
                                        locale,
                                    )}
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
                    onclick={more}
                >
                    {t('catalog.more')}
                </button>
            {/if}
        {/if}
    {/if}

    {#if
        plexRead.state === 'answered' &&
        (plexLibraryCount > 0 || (shares.length > 0 && plexFailing.length > 0))
    }
        {@render plexLibraries()}
    {:else if plexRead.state === 'throttled' && shares.length > 0}
        <p class="tr-sub" role="status">{throttledText(plexRead.seconds)}</p>
    {/if}
</div>
