<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import { onDestroy, onMount, untrack } from 'svelte';
    import PlexFolderRow from '@/components/media-shares/PlexFolderRow.svelte';
    import { t } from '@/lib/i18n';
    import { isThrottledError } from '@/lib/throttled';
    import {
        CHECK_DELAY_MS,
        MAX_CHECK_ROWS,
        MAX_IMPORT_ROWS,
        checkRows,
        errorKind,
        fetchProposal,
        forgetPair,
        importRows,
        needsFix,
        rowsOf,
        type Pair,
        type RowModel,
        type ServerProposal,
    } from '@/lib/plex-shares';

    /**
     * The Plex libraries as proposals for media shares (MediaShare-FromPlex.dc.html, task 22b). Each server is asked on its
     * own, one call per server, so a server that is slow or down never holds back the others or the page; each shows its
     * own "loading" and its own error. Nothing is ticked on its own. The page translates nothing and applies no rule:
     * what the person types is sent to the server (debounced), what comes back is shown, and the server checks every row
     * again when the shares are created.
     *
     * `returnTo` is the way back that the guided setup passed; the server checks it once more and answers with the path
     * it accepts. `embedded` is the setup step: there the answer is not a navigation but `oncreated`.
     */
    let {
        connections,
        returnTo = null,
        embedded = false,
        onmanual,
        oncreated,
    }: {
        connections: { id: number; slug: string; name: string }[];
        returnTo?: string | null;
        embedded?: boolean;
        onmanual?: () => void;
        oncreated?: () => void;
    } = $props();

    type Library = {
        key: string;
        title: string;
        type: string;
        rows: RowModel[];
    };
    type Server = {
        slug: string;
        name: string;
        status: 'loading' | 'ready' | 'error';
        error: string | null;
        libraries: Library[];
        prefixes: ServerProposal['prefixes'];
        draft: Pair[];
        /** A check is scheduled or running: the rows may still change (a follow-up check after an accepted pair). */
        pending: boolean;
    };

    let servers = $state<Server[]>(
        untrack(() =>
            connections.map((connection) => ({
                slug: connection.slug,
                name: connection.name,
                status: 'loading' as const,
                error: null,
                libraries: [],
                prefixes: [],
                draft: [],
                pending: false,
            })),
        ),
    );
    let remember = $state(true);
    let creating = $state(false);
    let failed = $state<string | null>(null);

    // Timers and counters of the debounced check: bookkeeping of this page, never shown.
    const timers = new Map<string, ReturnType<typeof setTimeout>>();
    const generation = new Map<string, number>();

    const allRows = $derived(
        servers.flatMap((server) =>
            server.libraries.flatMap((library) => library.rows),
        ),
    );
    const selected = $derived(allRows.filter((row) => row.selected));
    const fixes = $derived(selected.filter(needsFix).length);
    const tooMany = $derived(
        servers.some(
            (server) =>
                server.libraries
                    .flatMap((library) => library.rows)
                    .filter((row) => row.selected).length > MAX_IMPORT_ROWS,
        ),
    );
    const waiting = $derived(
        selected.some((row) => row.checking) ||
            servers.some(
                (server) =>
                    server.pending &&
                    server.libraries.some((library) =>
                        library.rows.some((row) => row.selected),
                    ),
            ),
    );

    async function load(server: Server): Promise<void> {
        server.status = 'loading';
        server.error = null;
        try {
            const proposal = await fetchProposal(server.slug);
            server.libraries = rowsOf(proposal);
            server.prefixes = proposal.prefixes;
            server.error = proposal.error;
            server.status = proposal.error === null ? 'ready' : 'error';
        } catch {
            server.error = 'unreachable';
            server.status = 'error';
        }
    }

    onMount(() => {
        for (const server of servers) {
            void load(server);
        }
    });

    onDestroy(() => {
        for (const timer of timers.values()) {
            clearTimeout(timer);
        }
    });

    const rowsOfServer = (server: Server): RowModel[] =>
        server.libraries.flatMap((library) => library.rows);

    function schedule(server: Server, row: RowModel | null): void {
        server.pending = true;
        // An answer still on its way was asked before this change: it must neither overwrite the rows nor lift the block.
        generation.set(server.slug, (generation.get(server.slug) ?? 0) + 1);
        if (row) {
            row.checking = true;
        }
        clearTimeout(timers.get(server.slug));
        timers.set(
            server.slug,
            setTimeout(() => void check(server), CHECK_DELAY_MS),
        );
    }

    function draftOf(server: Server): Pair[] {
        const pairs = new Map<string, Pair>();
        for (const row of rowsOfServer(server)) {
            if (row.pair && row.pairAccepted) {
                pairs.set(row.pair.from, row.pair);
            }
        }

        return [...pairs.values()];
    }

    async function check(server: Server): Promise<void> {
        const rows = rowsOfServer(server);
        const sent =
            rows.length <= MAX_CHECK_ROWS
                ? rows
                : rows.filter((row) => row.selected || row.checking);
        const mine = generation.get(server.slug) ?? 0;
        const draft = draftOf(server);
        try {
            const answers = await checkRows(
                server.slug,
                sent.map((row) => ({
                    plex_path: row.plexPath,
                    local_path: row.touched ? row.local : null,
                    name: row.name,
                    selected: row.selected,
                })),
                draft,
            );
            if (generation.get(server.slug) !== mine) {
                return; // a newer check is on its way; this answer is stale
            }
            sent.forEach((row, index) => {
                const answer = answers[index];
                row.state = answer.state;
                row.nameState = answer.name_state;
                row.existing = answer.existing_share;
                row.pair = answer.pair;
                if (!row.touched) {
                    row.local = answer.local_path ?? '';
                    row.source = answer.source;
                }
                row.checking = false;
            });
            server.draft = draft;
            server.pending = false;
            failed = null;
            // A pair that was just offered changes what the untouched rows say: ask once more. Until that answer is
            // in, the selected rows still show the old mapping, so creating stays blocked (pending).
            if (JSON.stringify(draftOf(server)) !== JSON.stringify(draft)) {
                schedule(server, null);
            }
        } catch {
            for (const row of sent) {
                row.checking = false;
            }
            // The rows still show the answer before the change: creating stays blocked (pending) until a check
            // succeeds, which any edit or tick of a row asks for again.
            if (generation.get(server.slug) === mine) {
                failed = t('media_shares.plex.failed');
            }
        }
    }

    function edited(row: RowModel): void {
        // An emptied field is no entry: the server's own answer (stored pair, same path) refills it.
        row.touched = row.local.trim() !== '';
        row.worked = true;
        renamed(row);
    }

    /** A new name is checked like a new path, but leaves the path the server's to work out. */
    function renamed(row: RowModel): void {
        const server = servers.find((candidate) => candidate.slug === row.slug);
        if (server) {
            schedule(server, row);
        }
    }

    function toggled(row: RowModel): void {
        row.selected = !row.selected;
        row.worked = true;
        const server = servers.find((candidate) => candidate.slug === row.slug);
        // Unticking asks again too: the server counts only ticked rows, so the row that was blocked by the one
        // just unticked (same folder, same name) is free only after a new answer.
        if (server) {
            schedule(server, row.selected ? row : null);
        }
    }

    function accepted(row: RowModel): void {
        const server = servers.find((candidate) => candidate.slug === row.slug);
        if (server) {
            schedule(server, null);
        }
    }

    async function drop(server: Server, id: number): Promise<void> {
        try {
            server.prefixes = await forgetPair(server.slug, id);
            await load(server);
        } catch (error) {
            // The rate limit has its toast (lib/throttled.ts): no fault of its own.
            if (!isThrottledError(error)) {
                failed = t('media_shares.plex.failed');
            }
        }
    }

    async function create(): Promise<void> {
        creating = true;
        failed = null;
        let redirect: string | null = null;
        // The servers whose shares exist already: one transaction each, so a later failure leaves them standing.
        const made: string[] = [];
        const report = (reason: string): string =>
            made.length > 0
                ? t('media_shares.plex.partial', { names: made.join(', ') })
                : reason;
        try {
            for (const server of servers) {
                const rows = rowsOfServer(server).filter((row) => row.selected);
                if (rows.length === 0) {
                    continue;
                }
                const result = await importRows(
                    server.slug,
                    rows.map((row) => ({
                        section_key: row.sectionKey,
                        plex_path: row.plexPath,
                        local_path: row.local,
                        name: row.name,
                        kind: row.kind,
                    })),
                    remember,
                    embedded ? null : returnTo,
                );
                if (!result.ok) {
                    rows.forEach((row, index) => {
                        const wrong = result.rows[String(index)];
                        if (wrong) {
                            row.state = wrong.state;
                            row.nameState = wrong.name_state;
                        }
                    });
                    failed = report(
                        t(`media_shares.plex.refused.${result.reason}`),
                    );
                    return;
                }
                redirect = result.redirect ?? redirect;
                made.push(server.name);
                await load(server);
            }
        } catch (error) {
            if (!isThrottledError(error)) {
                failed = report(t('media_shares.plex.failed'));
            }
            return;
        } finally {
            creating = false;
        }

        if (embedded) {
            oncreated?.();
        } else {
            router.visit(redirect ?? '/media-shares');
        }
    }
</script>

<div class="tr-plexprop" aria-live="polite">
    {#each servers as server (server.slug)}
        <section
            class="tr-panel tr-plexsrv"
            aria-labelledby="tr-plexsrv-{server.slug}"
        >
            <header class="tr-plexsrv-head">
                <h2
                    id="tr-plexsrv-{server.slug}"
                    class="tr-panel-title tr-plexsrv-name"
                >
                    {server.name}
                </h2>
                {#if server.status === 'ready'}
                    <span class="tr-sub">
                        {t('media_shares.plex.libraries', {
                            count: server.libraries.length,
                        })}
                    </span>
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => load(server)}
                    >
                        {t('media_shares.plex.reload')}
                    </button>
                {/if}
            </header>

            {#if server.status === 'loading'}
                <p class="tr-sub" role="status">
                    {t('media_shares.plex.loading')}
                </p>
            {:else if server.status === 'error'}
                <div role="alert" class="tr-plexsrv-error">
                    <span class="tr-state tr-state--bad">
                        <svg
                            width="12"
                            height="12"
                            viewBox="0 0 12 12"
                            aria-hidden="true"
                        >
                            <rect
                                x="1"
                                y="1"
                                width="10"
                                height="10"
                                rx="1"
                                fill="currentColor"
                            />
                        </svg>
                        <span>
                            {t(
                                `media_shares.plex.error.${errorKind(server.error ?? '')}.title`,
                            )}
                        </span>
                    </span>
                    <p>
                        {t(
                            `media_shares.plex.error.${errorKind(server.error ?? '')}.body`,
                        )}
                    </p>
                    <div class="tr-actions">
                        {#if errorKind(server.error ?? '') === 'reauth'}
                            <Link
                                class="tr-button tr-button--primary"
                                href={`/admin/connections/${server.slug}`}
                            >
                                {t('media_shares.plex.open_connection')}
                            </Link>
                        {:else}
                            <button
                                type="button"
                                class="tr-button tr-button--primary"
                                onclick={() => load(server)}
                            >
                                {t('media_shares.plex.retry')}
                            </button>
                        {/if}
                        <button
                            type="button"
                            class="tr-button"
                            onclick={() => onmanual?.()}
                        >
                            {t('media_shares.plex.by_hand')}
                        </button>
                    </div>
                </div>
            {:else}
                {#if server.prefixes.length > 0}
                    <details class="tr-plexsrv-mem">
                        <summary>
                            {t('media_shares.plex.remembered', {
                                count: server.prefixes.length,
                            })}
                        </summary>
                        <ul>
                            {#each server.prefixes as pair (pair.id)}
                                <li>
                                    <span class="tr-code">{pair.from}</span> →
                                    <span class="tr-code">{pair.to}</span>
                                    <button
                                        type="button"
                                        class="tr-button tr-button--danger"
                                        aria-label={t(
                                            'media_shares.plex.forget',
                                            { path: pair.from },
                                        )}
                                        onclick={() => drop(server, pair.id)}
                                    >
                                        {t('media_shares.remove_short')}
                                    </button>
                                </li>
                            {/each}
                        </ul>
                    </details>
                {/if}
                {#if server.libraries.length === 0}
                    <div class="tr-empty">
                        <p class="tr-empty-title">
                            {t('media_shares.plex.none.title')}
                        </p>
                        <p class="tr-empty-body">
                            {t('media_shares.plex.none.body')}
                        </p>
                    </div>
                {:else}
                    {#each server.libraries as library (library.key)}
                        <div class="tr-plexlib">
                            <div class="tr-plexlib-head">
                                <h3 class="tr-plexlib-title">
                                    {library.title}
                                </h3>
                                <span class="tr-tag">
                                    {t(
                                        `media_shares.plex.type.${['movie', 'show', 'artist'].includes(library.type) ? library.type : 'other'}`,
                                    )}
                                </span>
                                {#if library.rows.length > 1}
                                    <span class="tr-sub">
                                        {t('media_shares.plex.folders', {
                                            count: library.rows.length,
                                        })}
                                    </span>
                                {/if}
                            </div>
                            {#if library.rows.length === 0}
                                <p class="tr-sub">
                                    {t('media_shares.plex.no_folder')}
                                </p>
                            {/if}
                            {#each library.rows as row, index (row.id)}
                                <PlexFolderRow
                                    bind:row={library.rows[index]}
                                    onedit={edited}
                                    onrename={renamed}
                                    ontoggle={toggled}
                                    onaccept={accepted}
                                />
                            {/each}
                        </div>
                    {/each}
                {/if}
            {/if}
        </section>
    {/each}

    <label class="tr-check tr-plexprop-remember">
        <input type="checkbox" bind:checked={remember} />
        <span>{t('media_shares.plex.remember')}</span>
    </label>

    <div class="tr-grant-bar tr-plexprop-bar">
        <span class="tr-plexprop-count" data-count>
            {#if selected.length === 0}
                {t('media_shares.plex.nothing')}
            {:else if fixes > 0}
                {t('media_shares.plex.selected_fix', {
                    count: selected.length,
                    fixes,
                })}
            {:else if tooMany}
                {t('media_shares.plex.too_many', { max: MAX_IMPORT_ROWS })}
            {:else}
                {t('media_shares.plex.selected', { count: selected.length })}
            {/if}
        </span>
        <button
            type="button"
            class="tr-button tr-button--primary"
            disabled={
                selected.length === 0 ||
                fixes > 0 ||
                tooMany ||
                waiting ||
                creating
            }
            onclick={create}
        >
            {t('media_shares.plex.create', { count: selected.length })}
        </button>
    </div>
    {#if failed}
        <p class="tr-field-error" role="alert">{failed}</p>
    {/if}
</div>
