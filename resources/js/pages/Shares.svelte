<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import { onDestroy, onMount } from 'svelte';
    import OpenLink from '@/components/OpenLink.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import { formatBytes, readView, writeView } from '@/lib/catalog';
    import { locale, t } from '@/lib/i18n';
    import {
        DEFAULT_SORT,
        SORT_KEYS,
        formatChanged,
        formatCount,
        nextSort,
        searchQuery,
        sortRows,
        sumRows,
        visibleRows,
        type ShareRow,
        type Sort,
        type SortKey,
    } from '@/lib/shares';

    // The friend's list of shares (Friend-Home.dc.html, "Deine Freigaben", task
    // 21a): one row per share with its key figures, a sum line, a search over
    // share and top level folder names, a sort and a list/tile switch. The
    // server cut every number to what the account may see; this page counts
    // nothing of its own except the sums over the rows it shows. The count is
    // "folders", never "titles": titles need the Plex assignment (0.2.0), and
    // so does the quality column, which says so.
    let { shares = [] }: { shares?: ShareRow[] } = $props();

    let text = $state('');
    let sort = $state<Sort>(DEFAULT_SORT);
    let view = $state<string>('list');
    let matches = $state<number[] | null>(null);
    let searching = $state(false);
    let failed = $state(false);
    let timer: ReturnType<typeof setTimeout> | null = null;
    let sequence = 0;
    let viewRead = false;
    let now = $state(new Date());

    const lang = $derived(locale());
    const shown = $derived(sortRows(visibleRows(shares, matches), sort, lang));
    const totals = $derived(sumRows(shown));
    const allNew = $derived(sumRows(shares).new_since_last_visit);
    const asked = $derived(searchQuery(text));

    onMount(() => {
        view = readView(window.localStorage);
        viewRead = true;
        now = new Date();
    });

    $effect(() => {
        // Written only after the stored choice was read, so a first visit never overwrites it.
        const chosen = view === 'grid' ? 'grid' : 'list';
        if (viewRead) writeView(window.localStorage, chosen);
    });

    onDestroy(() => {
        if (timer) clearTimeout(timer);
        sequence++;
    });

    // The server answers a search with the ids of the matching shares; the rows and their figures stay those
    // of the first load, so a search never resets "new".
    function ask(): void {
        const q = searchQuery(text);
        const mine = ++sequence;
        failed = false;
        if (q === null) {
            matches = null;
            searching = false;

            return;
        }
        searching = true;
        // An answer that did not come shows everything and says so, rather than a list that is out of date.
        const unanswered = () => {
            if (mine !== sequence) return;
            matches = null;
            failed = true;
        };
        // With a message standing on a field the answer counts as refused (lib/refusals.ts keeps the messages over a
        // reload), so what it brought is noted as it arrives.
        let answered: unknown;
        const take = (answer: unknown) => {
            if (mine !== sequence) return;
            matches = Array.isArray(answer) ? (answer as number[]) : null;
        };
        router.reload({
            data: { q },
            only: ['matches'],
            preserveUrl: true,
            onBeforeUpdate: (page: { props: Record<string, unknown> }) => {
                answered = page.props.matches;
            },
            onSuccess: (page: { props: Record<string, unknown> }) =>
                take(page.props.matches),
            onError: () =>
                Array.isArray(answered) ? take(answered) : unanswered(),
            onNetworkError: unanswered,
            onHttpException: unanswered,
            onFinish: () => {
                if (mine === sequence) searching = false;
            },
        });
    }

    function typed(): void {
        if (timer) clearTimeout(timer);
        timer = setTimeout(ask, 250);
    }

    function clear(): void {
        text = '';
        if (timer) clearTimeout(timer);
        ask();
        document.getElementById('shares-q')?.focus();
    }

    function press(key: SortKey): void {
        sort = nextSort(sort, key);
    }

    // Only the opening page of Plex Web is worded "Open Plex"; a link into the library is "Open in Plex".
    function isPlexHome(url: string): boolean {
        return url === 'https://app.plex.tv/desktop/';
    }

    function changed(row: ShareRow): string {
        const when = formatChanged(row.last_changed_at, now, lang);

        return when === null
            ? t('shares.changed.never')
            : t('shares.changed', { when });
    }
</script>

{#if shares.length === 0}
    <EmptyState
        title={t('friend.shares.empty.title')}
        body={t('friend.shares.empty.body')}
    />
{:else}
    <div class="tr-shares">
        {#if allNew > 0}
            <p class="tr-shares-news">
                {allNew === 1
                    ? t('shares.news.one')
                    : t('shares.news', { n: formatCount(allNew, lang) })}
            </p>
        {/if}

        <div role="search" class="tr-shares-search">
            <label for="shares-q" class="tr-field-label">
                {t('shares.search')}
            </label>
            <div class="tr-shares-input">
                <input
                    id="shares-q"
                    type="search"
                    class="tr-field-input"
                    placeholder={t('shares.search.placeholder')}
                    enterkeyhint="search"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    maxlength="80"
                    bind:value={text}
                    oninput={typed}
                />
                {#if text !== ''}
                    <button
                        type="button"
                        class="tr-shares-clear"
                        aria-label={t('shares.clear')}
                        onmousedown={(event) => event.preventDefault()}
                        onclick={clear}
                    >
                        <svg
                            width="18"
                            height="18"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            aria-hidden="true"
                        >
                            <path d="M6 6l12 12M18 6L6 18" />
                        </svg>
                    </button>
                {/if}
            </div>
            {#if failed}
                <p class="tr-field-hint" role="status">
                    {t('shares.search.failed')}
                </p>
            {/if}
        </div>

        <div class="tr-shares-bar">
            <p
                class="tr-shares-sum"
                role="status"
                aria-live="polite"
                aria-busy={searching}
            >
                <span>
                    {formatCount(totals.folder_count, lang)}
                    {t('shares.folders')}
                </span>
                <span aria-hidden="true">·</span>
                <span>{formatBytes(totals.total_size_bytes, lang)}</span>
                {#if totals.new_since_last_visit > 0}
                    <span aria-hidden="true">·</span>
                    <span>
                        {t('shares.new.some', {
                            n: formatCount(totals.new_since_last_visit, lang),
                        })}
                    </span>
                {/if}
            </p>
            <div class="tr-shares-controls">
                <div
                    class="tr-shares-sort"
                    role="group"
                    aria-label={t('shares.sort')}
                >
                    {#each SORT_KEYS as key (key)}
                        <button
                            type="button"
                            class="tr-shares-sortbutton"
                            aria-pressed={sort.key === key}
                            onclick={() => press(key)}
                        >
                            {t(`shares.sort.${key}`)}{#if sort.key === key}
                                <span
                                    aria-hidden="true"
                                    class="tr-shares-arrow"
                                >
                                    {sort.direction === 'asc' ? '↑' : '↓'}
                                </span>
                            {/if}
                        </button>
                    {/each}
                </div>
                <Segmented
                    id="tr-shares-view"
                    label={t('shares.view')}
                    bind:value={view}
                    options={[
                        { value: 'list', label: t('shares.view.list') },
                        { value: 'grid', label: t('shares.view.tiles') },
                    ]}
                />
            </div>
        </div>

        {#if shown.length === 0}
            <EmptyState title={t('shares.search.none', { q: asked ?? '' })} />
        {:else}
            <ul
                class="tr-shares-list"
                data-view={view}
                aria-label={t('shares.list')}
            >
                {#each shown as row (row.id)}
                    <li class="tr-share">
                        <div class="tr-share-head">
                            <Link
                                href={`/catalog?share=${row.id}`}
                                class="tr-share-name"
                                aria-label={t('shares.open', {
                                    name: row.name,
                                })}
                            >
                                {row.name}
                            </Link>
                            <span class="tr-sub">
                                {t(`shares.kind.${row.content_kind}`)} ·
                                {changed(row)}
                            </span>
                            {#if row.plex_url}
                                <OpenLink
                                    href={row.plex_url}
                                    label={
                                        isPlexHome(row.plex_url)
                                            ? t('shares.plex.home.named', {
                                                  name: row.name,
                                              })
                                            : t('shares.plex.open.named', {
                                                  name: row.name,
                                              })
                                    }
                                    text={
                                        isPlexHome(row.plex_url)
                                            ? t('shares.plex.home')
                                            : t('shares.plex.open')
                                    }
                                />
                            {/if}
                        </div>
                        <dl class="tr-share-facts">
                            <div>
                                <dt>{t('shares.folders')}</dt>
                                <dd>{formatCount(row.folder_count, lang)}</dd>
                            </div>
                            <div>
                                <dt>{t('shares.size')}</dt>
                                <dd>
                                    {formatBytes(row.total_size_bytes, lang)}
                                </dd>
                            </div>
                            <div>
                                <dt>{t('shares.quality')}</dt>
                                <dd class="tr-share-later">
                                    {row.quality ?? t('shares.quality.later')}
                                </dd>
                            </div>
                            <div>
                                <dt>{t('shares.scope')}</dt>
                                <dd>{t(`shares.scope.${row.scope}`)}</dd>
                            </div>
                            <div>
                                <dt>{t('shares.new')}</dt>
                                <dd>
                                    {#if row.new_since_last_visit > 0}
                                        <span
                                            class="tr-share-dot"
                                            aria-hidden="true"
                                        ></span>
                                    {/if}
                                    {row.new_since_last_visit > 0
                                        ? t('shares.new.some', {
                                              n: formatCount(
                                                  row.new_since_last_visit,
                                                  lang,
                                              ),
                                          })
                                        : t('shares.new.none')}
                                </dd>
                            </div>
                        </dl>
                    </li>
                {/each}
            </ul>
        {/if}
    </div>
{/if}
