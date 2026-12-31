<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { untrack } from 'svelte';
    import RowCard from '@/components/RowCard.svelte';
    import { formatBytes } from '@/lib/catalog';
    import { folderShape, loadFolders } from '@/lib/connections';
    import type { FoldersAnswer } from '@/lib/connections';
    import { locale, t } from '@/lib/i18n';

    /**
     * "Ordner auf dieser Instanz" (Connection-Edit-Syncthing.dc.html), read-only: the folders of one Syncthing with
     * their state and the switch "Only with problems". The instance is asked in a request of its own once the page
     * is there, so a slow or unreachable instance never holds the page; an instance that does not answer is said
     * as such, in the words of the fixed list of failures, never in its own. Nothing here changes anything, and the
     * key of the connection is nowhere in the answer.
     */
    let {
        slug,
        source = '',
        load = loadFolders,
    }: { slug: string; source?: string; load?: typeof loadFolders } = $props();

    let loading = $state(true);
    let answer = $state<FoldersAnswer | null>(null);
    let noAnswer = $state(false);
    let problemsOnly = $state(false);
    // Answers of an older request must not overwrite a newer one.
    let latest = 0;

    // A satellite answers on its next fetch: the server says "pending" at once and the page asks again in a moment
    // (4 s apart, 15 times at most, well inside the rate limit) instead of a request waiting for it.
    const POLL_MS = 4000;
    const POLL_MAX = 15;
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function ask(polls = 0): Promise<void> {
        clearTimeout(timer);
        const mine = ++latest;
        loading = true;
        noAnswer = false;
        const result = await load(slug);
        if (mine !== latest) {
            return;
        }
        if (result !== null && result !== 'throttled' && 'pending' in result) {
            if (polls < POLL_MAX) {
                timer = setTimeout(() => void ask(polls + 1), POLL_MS);
            } else {
                loading = false;
                answer = { ok: false, error_class: 'satellite_timeout' };
            }

            return;
        }
        loading = false;
        if (result === 'throttled') {
            // The limit has its toast (lib/throttled.ts); what was shown before stays.
            return;
        }
        if (result === null) {
            noAnswer = true;
            answer = null;

            return;
        }
        answer = result;
    }

    // Asked again whenever the saved connection changes (address, satellite): the list of the old instance must not
    // stay beneath the new details, and an answer still on its way is dropped by `latest`. `source` names that state.
    $effect(() => {
        void source;
        untrack(() => void ask());

        // Leaving the page (or a new source) also drops a request on its way: it must not schedule the next poll.
        return () => {
            latest++;
            clearTimeout(timer);
        };
    });

    const all = $derived(
        answer && 'ok' in answer && answer.ok ? answer.folders : [],
    );
    // A folder whose state could not be read is not "without a problem": the filter says so.
    const unknownCount = $derived(
        all.filter((folder) => folder.state === 'unknown').length,
    );
    const shown = $derived(
        problemsOnly ? all.filter((folder) => folder.problem) : all,
    );
</script>

<section class="tr-panel" aria-labelledby="h-conn-folders" aria-busy={loading}>
    <div class="tr-panel-head">
        <h2 id="h-conn-folders" class="tr-panel-title">
            {t('connections.folders.title')}
        </h2>
        <button
            type="button"
            class="tr-button"
            onclick={() => void ask()}
            disabled={loading}
        >
            {t('connections.folders.again')}
        </button>
    </div>
    <p class="tr-sub">{t('connections.folders.lead')}</p>

    <label class="tr-check">
        <input
            type="checkbox"
            role="switch"
            class="tr-switch"
            bind:checked={problemsOnly}
        />
        <span class="font-bold">{t('connections.folders.problems_only')}</span>
    </label>

    <div role="status" class="flex flex-col gap-2">
        {#if loading}
            <span class="tr-sub">{t('connections.folders.loading')}</span>
        {:else if noAnswer}
            <span class="tr-error">{t('connections.folders.network')}</span>
        {:else if answer && 'ok' in answer && !answer.ok}
            <span class="tr-error">
                {t('connections.folders.failed')}
                {t(`connections.error.${answer.error_class}`)}
            </span>
        {:else if answer && 'ok' in answer && answer.ok}
            {#if answer.partial}
                <span class="tr-sub">{t('connections.folders.partial')}</span>
            {/if}
            {#if answer.truncated}
                <span class="tr-sub">{t('connections.folders.truncated')}</span>
            {/if}
            {#if answer.skipped}
                <span class="tr-sub">
                    {t('connections.folders.skipped', {
                        count: answer.skipped,
                    })}
                </span>
            {/if}
            {#if all.length === 0}
                <span class="tr-sub">{t('connections.folders.empty')}</span>
            {:else}
                <span class="tr-sub">
                    {t('connections.folders.count', {
                        shown: shown.length,
                        total: all.length,
                    })}
                </span>
            {/if}
        {/if}
    </div>

    {#if answer && 'ok' in answer && answer.ok && !loading && all.length > 0}
        {#if shown.length === 0}
            <p class="tr-sub">
                {unknownCount > 0
                    ? t('connections.folders.no_problems_unknown', {
                          count: unknownCount,
                      })
                    : t('connections.folders.no_problems')}
            </p>
        {:else}
            <ul class="tr-cardlist" aria-label={t('connections.folders.title')}>
                {#each shown as folder, index (`${index}:${folder.id}`)}
                    <RowCard
                        title={folder.label}
                        sub={
                            folder.label === folder.id
                                ? t(`connections.folders.type.${folder.type}`)
                                : `${folder.id} · ${t(`connections.folders.type.${folder.type}`)}`
                        }
                        detail={[
                            folder.pull_errors
                                ? t('connections.folders.pull_errors', {
                                      count: folder.pull_errors,
                                  })
                                : '',
                            folder.need_bytes
                                ? t('connections.folders.unsynced', {
                                      size: formatBytes(
                                          folder.need_bytes,
                                          locale(),
                                      ),
                                  })
                                : '',
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    >
                        {#snippet end()}
                            <span
                                class="tr-state tr-state--{folderShape(
                                    folder.state,
                                )}"
                            >
                                <svg
                                    width="12"
                                    height="12"
                                    viewBox="0 0 12 12"
                                    aria-hidden="true"
                                >
                                    {#if folderShape(folder.state) === 'ok'}
                                        <circle
                                            cx="6"
                                            cy="6"
                                            r="5"
                                            fill="currentColor"
                                        />
                                    {:else if
                                        folderShape(folder.state) === 'warn'
                                    }
                                        <path
                                            d="M6 1 L11 11 L1 11 Z"
                                            fill="currentColor"
                                        />
                                    {:else if
                                        folderShape(folder.state) === 'bad'
                                    }
                                        <rect
                                            x="1"
                                            y="1"
                                            width="10"
                                            height="10"
                                            rx="1"
                                            fill="currentColor"
                                        />
                                    {:else}
                                        <circle
                                            cx="6"
                                            cy="6"
                                            r="4.5"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.5"
                                        />
                                    {/if}
                                </svg>
                                <span>
                                    {t(
                                        `connections.folders.state.${folder.state}`,
                                    )}
                                </span>
                            </span>
                        {/snippet}
                    </RowCard>
                {/each}
            </ul>
        {/if}
    {/if}
</section>
