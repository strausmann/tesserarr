<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'status.title' };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import LiveIndicator from '@/components/LiveIndicator.svelte';
    import LiveLostNote from '@/components/LiveLostNote.svelte';
    import OpenLink from '@/components/OpenLink.svelte';
    import RowCard from '@/components/RowCard.svelte';
    import SatelliteMark from '@/components/SatelliteMark.svelte';
    import { bytesText, type BackupInventory } from '@/lib/backups';
    import { errorKey, type ConnectionRow } from '@/lib/connections';
    import { locale, t } from '@/lib/i18n';
    import { needsPolling, reloadSoon, useLive } from '@/lib/live.svelte';
    import { useReloadFailure } from '@/lib/reload-failure.svelte';
    import { ago } from '@/lib/satellites';
    import { throttledText } from '@/lib/throttled';
    import { useSearch } from '@/lib/search-bar.svelte';
    import {
        matchesSearch,
        stepOf,
        testAll,
        type StatusSatellite,
        type TestAllResult,
        type TestResult,
        type TestRun,
    } from '@/lib/status';

    // The status page (Status.dc.html): the satellites and the services of this instance, with the way each one is
    // doing, "Test all", the self-test and the backups taken before migrations. The files are listed, never offered:
    // a dump holds every table.
    let {
        connections,
        satellites,
        backups,
        test_run = null,
        test_result = null,
        can_see_shares = false,
        can_open = false,
        can_open_satellites = false,
        can_test = false,
    }: {
        connections: ConnectionRow[];
        satellites: StatusSatellite[];
        backups: BackupInventory;
        test_run?: TestRun | null;
        test_result?: TestResult | null;
        can_see_shares?: boolean;
        can_open?: boolean;
        can_open_satellites?: boolean;
        can_test?: boolean;
    } = $props();

    const SHOWN = ['satellites', 'connections', 'test_run', 'test_result'];

    // A satellite or a connection changed its state, or "Test all" took a step: the rows are asked again, nothing
    // travelled but ids, a state and two numbers.
    const live = useLive(
        'status',
        [
            '.connection.status.changed',
            '.satellite.status.changed',
            '.connection.test.progress',
        ],
        () => reloadSoon(SHOWN),
        SHOWN,
    );
    const failure = useReloadFailure();

    let now = $state(new Date());
    $effect(() => {
        const timer = setInterval(() => (now = new Date()), 5000);

        return () => clearInterval(timer);
    });

    const dateFormat = $derived(
        new Intl.DateTimeFormat(locale(), {
            dateStyle: 'medium',
            timeStyle: 'short',
        }),
    );
    const timeFormat = $derived(
        new Intl.DateTimeFormat(locale(), { timeStyle: 'short' }),
    );
    const when = (iso: string | null) =>
        iso ? ago(iso, now, locale()) : t('status.never');

    let starting = $state(false);
    let notice = $state<TestAllResult | null>(null);
    // The seconds the server asks to wait after "too many requests" (Retry-After), when it said so.
    let wait = $state<number | null>(null);
    const busy = $derived(starting || test_run !== null);

    async function runAll(): Promise<void> {
        if (busy) {
            return;
        }
        starting = true;
        notice = null;
        const result = await testAll(undefined, (seconds) => (wait = seconds));
        notice = result;
        // The run is on the server now (or another one is): ask for where it is instead of waiting for the poll. The
        // button stays shut until that answer is here, so there is no moment between the click and the run it opens.
        router.reload({ only: SHOWN, onFinish: () => (starting = false) });
    }

    const noticeKey = $derived(
        notice === null || notice === 'started'
            ? null
            : {
                  running: 'status.test_all.running',
                  nothing: 'status.test_all.none',
                  denied: 'status.test_all.denied',
                  failed: 'status.test_all.failed',
                  throttled: '',
              }[notice],
    );
    // What the page says of the run: the click was heard, the run waits for its first step, or it is at service n.
    const progress = $derived(
        test_run?.state === 'running'
            ? t('status.test_all.busy', {
                  n: stepOf(test_run),
                  total: test_run.total,
              })
            : test_run
              ? t('status.test_all.waiting')
              : starting
                ? t('status.test_all.starting')
                : '',
    );
    // How the last run ended, for a while after it: finished, stopped part-way, or never started.
    const resultNote = $derived(
        test_run ||
            starting ||
            (notice !== null && notice !== 'started') ||
            !test_result
            ? null
            : {
                  key: `status.test_all.${test_result.outcome === 'done' ? 'finished' : test_result.outcome}`,
                  bad: test_result.outcome !== 'done',
                  params: { done: test_result.done, total: test_result.total },
              },
    );

    const connectionSub = (c: ConnectionRow) =>
        [
            t(`connections.kind.${c.kind}`),
            c.version,
            c.via_satellite
                ? t('status.via.satellite', { name: c.via_satellite })
                : null,
            c.checked_at
                ? t('status.checked_ago', { when: when(c.checked_at) })
                : null,
        ]
            .filter(Boolean)
            .join(' · ');
    // The magnifier of the top bar on a phone (Status-Phone.dc.html): the services and satellites of this page, by
    // name, kind or the line below them. A hit opens the connection or the satellites, as the row does.
    useSearch(() => ({
        label: t('search.status.label'),
        hint: t('search.status.hint'),
        placeholder: t('search.status.placeholder'),
        lookup: async (query) => [
            ...connections
                .filter((c) =>
                    matchesSearch(
                        query,
                        c.name,
                        t(`connections.kind.${c.kind}`),
                        connectionSub(c),
                    ),
                )
                .map((c) => ({
                    key: `connection:${c.slug}`,
                    name: c.name,
                    tag: t(`connections.kind.${c.kind}`),
                    sub: connectionSub(c),
                    inert: !can_open,
                })),
            ...satellites
                .filter((s) =>
                    matchesSearch(
                        query,
                        s.name,
                        t('search.kind.satellite'),
                        s.version,
                    ),
                )
                .map((s) => ({
                    key: `satellite:${s.id}`,
                    name: s.name,
                    tag: t('search.kind.satellite'),
                    sub: [
                        s.version,
                        s.last_seen_at
                            ? when(s.last_seen_at)
                            : t('status.never'),
                    ]
                        .filter(Boolean)
                        .join(' · '),
                    inert: !can_open_satellites,
                })),
        ],
        onpick: (result) => {
            if (result.key.startsWith('connection:') && can_open) {
                router.visit(
                    `/admin/connections/${result.key.slice('connection:'.length)}`,
                );
            } else if (
                result.key.startsWith('satellite:') &&
                can_open_satellites
            ) {
                router.visit('/satellites');
            }
        },
    }));

    const failing = (c: ConnectionRow) =>
        c.state !== 'ok' && c.state !== 'unchecked';
</script>

<AppHead title={t('status.title')} />

{#snippet testButton()}
    <button
        type="button"
        class="tr-button tr-only-wide"
        disabled={busy}
        onclick={runAll}
    >
        {t('status.test_all')}
    </button>
    <button
        type="button"
        class="tr-button tr-only-narrow"
        disabled={busy}
        onclick={runAll}
    >
        {t('status.test_all.phone')}
    </button>
{/snippet}

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title tr-only-wide">{t('status.heading')}</h1>
            <!-- Status-Phone.dc.html calls the page "Status" (its app bar); the bar of the frame shows that, so this one is for the outline. -->
            <h1 class="tr-only-narrow sr-only">{t('status.title')}</h1>
            <p class="tr-lead">{t('status.lead')}</p>
        </div>
        <span class="tr-actions">
            <LiveIndicator status={live.status()} />
            {#if needsPolling(live.status())}
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => router.reload({ only: SHOWN })}
                >
                    {t('live.ask_now')}
                </button>
            {/if}
        </span>
    </header>

    <LiveLostNote status={live.status()} since={failure.shown()} {now} />

    {#if failure.since()}
        <p class="tr-error" role="alert">
            {t('live.failed', {
                time: timeFormat.format(failure.since() as Date),
            })}
        </p>
    {/if}

    <section aria-labelledby="h-status-satellites" class="flex flex-col gap-3">
        <div>
            <h2 id="h-status-satellites" class="tr-panel-title">
                {t('status.satellites')}
            </h2>
        </div>
        {#if satellites.length === 0}
            <EmptyState
                title={t('status.satellites_empty')}
                body={t('status.satellites_empty_body')}
            />
        {:else}
            <div class="tr-table-wrap tr-wide-table">
                <table class="tr-table" aria-label={t('status.satellites')}>
                    <thead>
                        <tr>
                            <th scope="col">{t('status.col.satellite')}</th>
                            <th scope="col">{t('status.col.state')}</th>
                            <th scope="col">{t('status.col.last_seen')}</th>
                            <th scope="col">{t('status.col.version')}</th>
                            {#if can_see_shares}
                                <th scope="col">{t('status.col.shares')}</th>
                            {/if}
                            {#if can_open_satellites}
                                <th scope="col">{t('status.col.open')}</th>
                            {/if}
                        </tr>
                    </thead>
                    <tbody>
                        {#each satellites as s (s.id)}
                            <tr>
                                <th scope="row">{s.name}</th>
                                <td><SatelliteMark state={s.state} /></td>
                                <td>{when(s.last_seen_at)}</td>
                                <td>{s.version ?? '–'}</td>
                                {#if can_see_shares}
                                    <td>
                                        {s.shares?.length
                                            ? s.shares.join(', ')
                                            : t('status.shares_none')}
                                    </td>
                                {/if}
                                {#if can_open_satellites}
                                    <td>
                                        <Link
                                            href="/satellites"
                                            class="tr-row-link font-bold"
                                            aria-label={t(
                                                'status.satellite.open',
                                                { name: s.name },
                                            )}
                                        >
                                            {t('status.col.open')}
                                        </Link>
                                    </td>
                                {/if}
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
            <ul
                class="tr-cardlist tr-narrow-list"
                aria-label={t('status.satellites')}
            >
                {#each satellites as s (s.id)}
                    <RowCard
                        title={s.name}
                        sub={[
                            s.version,
                            can_see_shares && s.shares?.length
                                ? s.shares.join(', ')
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                        href={can_open_satellites ? '/satellites' : null}
                    >
                        {#snippet end()}
                            <SatelliteMark
                                state={s.state}
                                detail={
                                    s.last_seen_at ? when(s.last_seen_at) : ''
                                }
                            />
                        {/snippet}
                    </RowCard>
                {/each}
            </ul>
            <p class="tr-sub">{t('status.satellites_note')}</p>
        {/if}
    </section>

    <section aria-labelledby="h-status-conn" class="flex flex-col gap-3">
        <div class="tr-section-links">
            <h2 id="h-status-conn" class="tr-panel-title">
                {t('status.services')}
            </h2>
            {#if can_test && connections.length > 0}{@render testButton()}{/if}
        </div>
        {#if progress}
            <p class="tr-note" role="status" data-test-all-progress>
                {progress}
            </p>
        {:else if resultNote}
            <p
                class={resultNote.bad ? 'tr-error' : 'tr-note'}
                role={resultNote.bad ? 'alert' : 'status'}
                data-test-all-result
            >
                {t(resultNote.key, resultNote.params)}
            </p>
        {:else if notice === 'throttled'}
            <p class="tr-note" role="status" data-test-all-throttled>
                {throttledText(wait)}
            </p>
        {:else if noticeKey}
            <p
                class={
                    notice === 'running' || notice === 'nothing'
                        ? 'tr-note'
                        : 'tr-error'
                }
                role={
                    notice === 'running' || notice === 'nothing'
                        ? 'status'
                        : 'alert'
                }
            >
                {t(noticeKey)}
            </p>
        {/if}
        {#if connections.length === 0}
            <EmptyState
                title={t('status.services_empty')}
                body={t('connections.lead')}
            />
        {:else}
            <div class="tr-table-wrap tr-wide-table">
                <table class="tr-table" aria-label={t('status.services')}>
                    <thead>
                        <tr>
                            <th scope="col">{t('status.col.service')}</th>
                            <th scope="col">{t('status.col.state')}</th>
                            <th scope="col">{t('status.col.version')}</th>
                            <th scope="col">{t('status.col.via')}</th>
                            <th scope="col">{t('status.col.checked')}</th>
                            {#if can_open}
                                <th scope="col">{t('status.col.open')}</th>
                            {/if}
                        </tr>
                    </thead>
                    <tbody>
                        {#each connections as c (c.slug)}
                            <tr>
                                <th scope="row">
                                    {#if can_open}
                                        <Link
                                            href="/admin/connections/{c.slug}"
                                            class="tr-row-link font-bold"
                                        >
                                            {c.name}
                                        </Link>
                                    {:else}
                                        <span class="font-bold">{c.name}</span>
                                    {/if}
                                    <span class="tr-sub">
                                        {t(`connections.kind.${c.kind}`)}
                                    </span>
                                </th>
                                <td>
                                    {#if test_run?.current === c.slug}
                                        <span class="tr-test-row" data-testing>
                                            {t('status.row.testing')}
                                        </span>
                                    {:else if
                                        test_run?.pending?.includes(c.slug)
                                    }
                                        <span class="tr-test-row" data-pending>
                                            {t('status.row.pending')}
                                        </span>
                                    {:else}
                                        <span class="tr-sub-block">
                                            <ConnectionState state={c.state} />
                                            {#if
                                                c.state !== 'ok' &&
                                                c.state !== 'unchecked'
                                            }
                                                <span class="tr-sub">
                                                    {t(errorKey(c))}
                                                </span>
                                            {/if}
                                        </span>
                                    {/if}
                                </td>
                                <td>{c.version ?? '–'}</td>
                                <td>
                                    {c.via_satellite ?? t('status.via.central')}
                                </td>
                                <td>{when(c.checked_at)}</td>
                                {#if can_open}
                                    <td>
                                        <OpenLink
                                            href={c.open_url ?? null}
                                            label={t('connections.open.named', {
                                                name: c.name,
                                            })}
                                            hint={t('status.open.none')}
                                        />
                                    </td>
                                {/if}
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
            <ul
                class="tr-cardlist tr-narrow-list"
                aria-label={t('status.services')}
            >
                {#each connections as c (c.slug)}
                    {#snippet openService()}
                        <OpenLink
                            href={c.open_url ?? null}
                            label={t('connections.open.named', {
                                name: c.name,
                            })}
                        />
                    {/snippet}
                    <!-- From 720 px the card list stands in for the table (narrow laptops, tablets): it keeps the table's "Open". -->
                    <RowCard
                        title={c.name}
                        sub={connectionSub(c)}
                        detail={
                            failing(c) &&
                            test_run?.current !== c.slug &&
                            !test_run?.pending?.includes(c.slug)
                                ? t(errorKey(c))
                                : ''
                        }
                        href={can_open ? `/admin/connections/${c.slug}` : null}
                        aside={can_open && c.open_url ? openService : undefined}
                    >
                        {#snippet end()}
                            {#if test_run?.current === c.slug}
                                <span class="tr-test-row" data-testing>
                                    {t('status.row.testing')}
                                </span>
                            {:else if test_run?.pending?.includes(c.slug)}
                                <span class="tr-test-row" data-pending>
                                    {t('status.row.pending')}
                                </span>
                            {:else}
                                <ConnectionState state={c.state} />
                            {/if}
                        {/snippet}
                    </RowCard>
                {/each}
            </ul>
        {/if}
    </section>

    <section aria-labelledby="h-status-selftest" class="flex flex-col gap-1">
        <h2 id="h-status-selftest" class="tr-panel-title">
            {t('status.selftest')}
        </h2>
        <p class="tr-sub">{t('status.selftest_lead')}</p>
        <p class="tr-sub">
            {t('status.selftest_command')}
            <code class="tr-code">php artisan tesserarr:selftest</code>
        </p>
        <p>
            <Link
                href="/admin/selftest"
                class="tr-row-link tr-block-link font-bold"
            >
                {t('status.selftest_open')}
            </Link>
        </p>
    </section>

    <section aria-labelledby="h-status-backups" class="flex flex-col gap-3">
        <div>
            <h2 id="h-status-backups" class="tr-panel-title">
                {t('status.backups')}
            </h2>
            <p class="tr-sub">{t('status.backups_lead')}</p>
        </div>
        {#if backups.warning}
            <p class="tr-error" role="alert">
                {t(`status.backups_warn.${backups.warning}`)}
            </p>
        {/if}
        {#if backups.files.length === 0}
            <EmptyState
                title={t('status.backups_empty')}
                body={t('status.backups_kept', { keep: backups.keep })}
            />
        {:else}
            <div class="tr-table-wrap">
                <table class="tr-table" aria-label={t('status.backups')}>
                    <thead>
                        <tr>
                            <th scope="col">{t('status.col.when')}</th>
                            <th scope="col">{t('status.col.version')}</th>
                            <th scope="col">{t('status.col.size')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {#each backups.files as f (f.name)}
                            <tr>
                                <th scope="row">
                                    {dateFormat.format(new Date(f.created_at))}
                                </th>
                                <td>{f.app_version}</td>
                                <td>{bytesText(f.bytes, locale())}</td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
            <p class="tr-sub">
                {t('status.backups_total', {
                    count: backups.files.length,
                    size: bytesText(backups.total_bytes, locale()),
                })}
                · {t('status.backups_kept', { keep: backups.keep })}
                {#if backups.free_bytes !== null}
                    ·
                    {t('status.backups_free', {
                        size: bytesText(backups.free_bytes, locale()),
                    })}
                {/if}
            </p>
        {/if}
    </section>
</div>
