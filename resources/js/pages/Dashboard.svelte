<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'dashboard.title' };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import LiveIndicator from '@/components/LiveIndicator.svelte';
    import LiveLostNote from '@/components/LiveLostNote.svelte';
    import RowCard from '@/components/RowCard.svelte';
    import SatelliteMark from '@/components/SatelliteMark.svelte';
    import SetupCard from '@/components/setup/SetupCard.svelte';
    import { errorKey } from '@/lib/connections';
    import { daysLeft, type InvitationRow } from '@/lib/invitations';
    import { locale, t } from '@/lib/i18n';
    import { reloadSoon, useLive } from '@/lib/live.svelte';
    import { useReloadFailure } from '@/lib/reload-failure.svelte';
    import { ago } from '@/lib/satellites';
    import type { CardData } from '@/lib/setup';
    import {
        connectionCounts,
        failures,
        satelliteCounts,
        type Health,
    } from '@/lib/status';

    type AuditLine = {
        id: number;
        at: string;
        who: string;
        source: 'ui' | 'cli' | 'api';
        action: string;
        subject: string | null;
        outcome: 'done' | 'denied';
    };

    // The operator's home (Dashboard.dc.html). Each section arrives only when the account may see it: the server does
    // not send the prop otherwise, so a missing prop is a section that is not drawn (and says nothing about its data).
    // "Empty" is a prop that is there with nothing in it.
    let {
        setup = null,
        health,
        invitations,
        audit,
    }: {
        setup?: CardData | null;
        health?: Health;
        invitations?: { total: number; items: InvitationRow[] };
        audit?: AuditLine[];
    } = $props();

    // A permission does not change while the page is open, and a reload keeps what was delivered: read once.
    // svelte-ignore state_referenced_locally
    const SHOWN = [
        health ? 'health' : null,
        invitations ? 'invitations' : null,
        audit ? 'audit' : null,
    ].filter((p): p is string => p !== null);

    // The live channel is the status channel: only an account that sees the health may listen to it. The others keep
    // what they were given until the page is opened again.
    // svelte-ignore state_referenced_locally
    const live = health
        ? useLive(
              'status',
              [
                  '.connection.status.changed',
                  '.satellite.status.changed',
                  '.connection.test.progress',
              ],
              () => reloadSoon(SHOWN),
              SHOWN,
          )
        : null;
    const failure = useReloadFailure();

    let now = $state(new Date());
    $effect(() => {
        const timer = setInterval(() => (now = new Date()), 5000);

        return () => clearInterval(timer);
    });

    const dateFormat = $derived(
        new Intl.DateTimeFormat(locale(), {
            dateStyle: 'short',
            timeStyle: 'short',
        }),
    );
    const timeFormat = $derived(
        new Intl.DateTimeFormat(locale(), { timeStyle: 'short' }),
    );

    const satellites = $derived(health?.satellites ?? []);
    const connections = $derived(health?.connections ?? []);
    const satelliteTiles = $derived(satelliteCounts(satellites));
    const connectionTiles = $derived(connectionCounts(connections));
    const failed = $derived(failures(connections));
    // The phone names the failed connections, at most this many; the rest is counted and the status page lists it.
    const NAMED = 3;
    const nothingShown = $derived(!setup && !health && !invitations && !audit);

    function invitationLabel(row: InvitationRow): string {
        if (row.kind === 'recovery') {
            return t('invitations.recovery_for', { name: row.for_user ?? '' });
        }

        return row.note ?? t('dashboard.invitations.nameless');
    }

    function left(row: InvitationRow): string {
        const days = daysLeft(row.expires_at, now);

        return days === 0
            ? t('invitations.expired')
            : t(days === 1 ? 'invitations.left_one' : 'invitations.left', {
                  days: String(days),
              });
    }

    const invitationMeta = (row: InvitationRow) =>
        [row.created_by, left(row), t(`invitations.via.${row.via}`)]
            .filter(Boolean)
            .join(' · ');
    const what = (line: AuditLine) =>
        t(`audit.action.${line.action}`) +
        (line.subject ? `: ${line.subject}` : '');
</script>

{#snippet counts(items: { label: string; value: number }[])}
    <ul class="tr-tiles">
        {#each items as item (item.label)}
            <li class="tr-tile">
                <span class="tr-tile-count">{item.value}</span>
                <span class="tr-sub">{item.label}</span>
            </li>
        {/each}
    </ul>
{/snippet}

<AppHead title={t('dashboard.title')} />

<div class="tr-page">
    <header class="tr-page-header tr-page-header--bare">
        <!-- The app bar of a phone says "Startseite" already: the heading is for the outline there. -->
        <h1 class="tr-page-title">{t('dashboard.title')}</h1>
        {#if health}
            <Link href="/status" class="tr-button tr-only-wide">
                {t('dashboard.status_link')}
            </Link>
        {/if}
    </header>

    {#if failure.since()}
        <p class="tr-error" role="alert">
            {t('live.failed', {
                time: timeFormat.format(failure.since() as Date),
            })}
        </p>
    {/if}

    {#if setup}
        <SetupCard card={setup} />
    {/if}

    {#if nothingShown}
        <section class="tr-panel" aria-labelledby="h-nothing">
            <h2 id="h-nothing" class="tr-panel-title">
                {t('dashboard.nothing.title')}
            </h2>
            <p class="tr-sub">{t('dashboard.nothing.body')}</p>
        </section>
    {/if}

    {#if health}
        <section class="tr-panel" aria-labelledby="h-health">
            <div class="tr-section-links">
                <h2 id="h-health" class="tr-panel-title">
                    {t('dashboard.health.title')}
                </h2>
                {#if live}<LiveIndicator status={live.status()} />{/if}
            </div>
            {#if live}
                <LiveLostNote
                    status={live.status()}
                    since={failure.shown()}
                    {now}
                />
            {/if}

            {#if satellites.length === 0 && connections.length === 0}
                <EmptyState
                    title={t('dashboard.health.empty.title')}
                    body={t('dashboard.health.empty.body')}
                />
            {:else}
                <div class="tr-only-wide flex flex-col gap-4">
                    {#if satellites.length > 0}
                        <div class="flex flex-col gap-2">
                            <h3 class="tr-sub font-bold">
                                {t('dashboard.health.satellites')}
                            </h3>
                            <ul class="tr-health">
                                {#each satellites as s (s.id)}
                                    <li class="tr-health-row">
                                        <span class="font-bold">{s.name}</span>
                                        <SatelliteMark
                                            state={s.state}
                                            detail={
                                                s.last_seen_at
                                                    ? ago(
                                                          s.last_seen_at,
                                                          now,
                                                          locale(),
                                                      )
                                                    : ''
                                            }
                                        />
                                    </li>
                                {/each}
                            </ul>
                        </div>
                    {/if}
                    {#if connections.length > 0}
                        <div class="flex flex-col gap-2">
                            <h3 class="tr-sub font-bold">
                                {t('dashboard.health.connections')}
                            </h3>
                            <ul class="tr-health">
                                {#each connections as c (c.slug)}
                                    <li class="tr-health-row">
                                        <span class="font-bold">{c.name}</span>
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
                                    </li>
                                {/each}
                            </ul>
                        </div>
                    {/if}
                    <p>
                        <Link
                            href="/status"
                            class="tr-row-link tr-block-link font-bold"
                        >
                            {t('dashboard.health.to_status')}
                        </Link>
                    </p>
                </div>

                <div class="tr-only-narrow flex flex-col gap-3">
                    {#if satellites.length > 0}
                        <h3 class="tr-sub font-bold">
                            {t('dashboard.health.satellites')}
                        </h3>
                        {@render counts([
                            {
                                label: t('satellites.state.online'),
                                value: satelliteTiles.good,
                            },
                            {
                                label: t('satellites.state.stale'),
                                value: satelliteTiles.middle,
                            },
                            {
                                label: t('satellites.state.offline'),
                                value: satelliteTiles.bad,
                            },
                        ])}
                        {#if satelliteTiles.waiting > 0}
                            <p class="tr-sub">
                                {t('dashboard.health.waiting', {
                                    count: satelliteTiles.waiting,
                                })}
                            </p>
                        {/if}
                    {/if}
                    {#if connections.length > 0}
                        <h3 class="tr-sub font-bold">
                            {t('dashboard.health.connections_count', {
                                count: connections.length,
                            })}
                        </h3>
                        {@render counts([
                            {
                                label: t('dashboard.health.ok'),
                                value: connectionTiles.good,
                            },
                            {
                                label: t('dashboard.health.failed'),
                                value: connectionTiles.bad,
                            },
                            {
                                label: t('dashboard.health.unset'),
                                value: connectionTiles.middle,
                            },
                        ])}
                    {/if}
                    {#each failed.slice(0, NAMED) as c (c.slug)}
                        <p class="tr-error">{c.name}: {t(errorKey(c))}</p>
                    {/each}
                    {#if failed.length > NAMED}
                        <p class="tr-error">
                            <Link
                                href="/status"
                                class="tr-row-link tr-block-link"
                            >
                                {t('dashboard.health.more_failures', {
                                    count: failed.length - NAMED,
                                })}
                            </Link>
                        </p>
                    {/if}
                    <p>
                        <Link
                            href="/status"
                            class="tr-row-link tr-block-link min-w-11 justify-center font-bold"
                            aria-label={t('dashboard.health.all_label')}
                        >
                            {t('dashboard.health.all')}
                        </Link>
                    </p>
                </div>
            {/if}
        </section>
    {/if}

    {#if invitations}
        <section class="tr-panel" aria-labelledby="h-invitations">
            <div class="tr-section-links">
                <h2 id="h-invitations" class="tr-panel-title">
                    {t('dashboard.invitations.title')}
                </h2>
                <Link href="/users" class="tr-row-link tr-block-link font-bold">
                    {t('dashboard.invitations.all')}
                </Link>
            </div>
            {#if invitations.items.length === 0}
                <EmptyState
                    title={t('dashboard.invitations.empty.title')}
                    body={t('dashboard.invitations.empty.body')}
                />
            {:else}
                <ul class="tr-cardlist">
                    {#each invitations.items as row (row.id)}
                        <RowCard
                            title={invitationLabel(row)}
                            sub={invitationMeta(row)}
                            href="/users"
                        />
                    {/each}
                </ul>
                {#if invitations.total > invitations.items.length}
                    <p class="tr-sub">
                        {t('dashboard.invitations.more', {
                            count: invitations.total - invitations.items.length,
                        })}
                    </p>
                {/if}
                <p class="tr-sub">{t('dashboard.invitations.footer')}</p>
            {/if}
        </section>
    {/if}

    {#if audit}
        <section class="tr-panel" aria-labelledby="h-audit">
            <div class="tr-section-links">
                <h2 id="h-audit" class="tr-panel-title">
                    {t('dashboard.audit.title')}
                </h2>
                <Link href="/audit" class="tr-row-link tr-only-wide font-bold">
                    {t('dashboard.audit.open')}
                </Link>
                <Link
                    href="/audit"
                    class="tr-row-link tr-block-link tr-only-narrow font-bold"
                >
                    {t('dashboard.audit.open')}
                </Link>
            </div>
            {#if audit.length === 0}
                <EmptyState
                    title={t('dashboard.audit.empty.title')}
                    body={t('dashboard.audit.empty.body')}
                />
            {:else}
                <div class="tr-table-wrap tr-only-wide">
                    <table
                        class="tr-table"
                        aria-label={t('dashboard.audit.title')}
                    >
                        <thead>
                            <tr>
                                <th scope="col">
                                    {t('dashboard.audit.col.time')}
                                </th>
                                <th scope="col">
                                    {t('dashboard.audit.col.who')}
                                </th>
                                <th scope="col">
                                    {t('dashboard.audit.col.origin')}
                                </th>
                                <th scope="col">
                                    {t('dashboard.audit.col.what')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {#each audit as line (line.id)}
                                <tr>
                                    <td class="tr-nowrap">
                                        {dateFormat.format(new Date(line.at))}
                                    </td>
                                    <td>{line.who}</td>
                                    <td>{t(`audit.source.${line.source}`)}</td>
                                    <td>
                                        {what(line)}
                                        {#if line.outcome === 'denied'}
                                            <span class="tr-tag tr-tag--bad">
                                                {t('audit.outcome.denied')}
                                            </span>
                                        {/if}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                </div>
                <ul class="tr-cardlist tr-only-narrow">
                    {#each audit as line (line.id)}
                        <RowCard
                            title={what(line)}
                            sub={`${line.who} · ${t(`audit.source.${line.source}`)} · ${dateFormat.format(new Date(line.at))}`}
                        >
                            {#snippet end()}
                                {#if line.outcome === 'denied'}
                                    <span class="tr-tag tr-tag--bad">
                                        {t('audit.outcome.denied')}
                                    </span>
                                {/if}
                            {/snippet}
                        </RowCard>
                    {/each}
                </ul>
            {/if}
        </section>
    {/if}
</div>
