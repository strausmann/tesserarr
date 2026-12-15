<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'status.title' };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import LiveIndicator from '@/components/LiveIndicator.svelte';
    import type { ConnectionRow } from '@/lib/connections';
    import OpenLink from '@/components/OpenLink.svelte';
    import { errorKey } from '@/lib/connections';
    import { bytesText, type BackupInventory } from '@/lib/backups';
    import { locale, t } from '@/lib/i18n';
    import { reloadSoon, useLive } from '@/lib/live.svelte';

    // The status page (Status.dc.html), as far as task 19 goes: the last test
    // of every connection and the backups taken before migrations; the self-test (task 23) has its own page. The files are
    // listed, never offered: a dump holds every table.
    let { connections, backups, can_open = false }: { connections: ConnectionRow[]; backups: BackupInventory; can_open?: boolean } = $props();

    // A connection changed its state (task 22): the rows are asked again, nothing travelled but the id and the state.
    const live = useLive('status', '.connection.status.changed', () => reloadSoon(['connections']));

    const dateFormat = $derived(new Intl.DateTimeFormat(locale(), { dateStyle: 'medium', timeStyle: 'short' }));
</script>

<AppHead title={t('status.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('status.title')}</h1>
            <p class="tr-lead">{t('status.lead')}</p>
        </div>
        <LiveIndicator status={live.status()} />
    </header>

    <section aria-labelledby="h-status-selftest" class="flex flex-col gap-1">
        <h2 id="h-status-selftest" class="tr-panel-title">{t('status.selftest')}</h2>
        <p class="tr-sub">{t('status.selftest_lead')}</p>
        <p><Link href="/admin/selftest" class="tr-row-link font-bold">{t('selftest.title')}</Link></p>
    </section>

    <section aria-labelledby="h-status-conn" class="flex flex-col gap-3">
        <h2 id="h-status-conn" class="tr-panel-title">{t('status.connections')}</h2>
        {#if connections.length === 0}
            <EmptyState title={t('status.connections_empty')} body={t('connections.lead')} />
        {:else}
            <div class="tr-table-wrap">
                <table class="tr-table" aria-label={t('status.connections')}>
                    <thead>
                        <tr>
                            <th scope="col">{t('status.col.connection')}</th>
                            <th scope="col">{t('status.col.state')}</th>
                            <th scope="col">{t('status.col.version')}</th>
                            {#if can_open}<th scope="col">{t('status.col.open')}</th>{/if}
                        </tr>
                    </thead>
                    <tbody>
                        {#each connections as c (c.slug)}
                            <tr>
                                <th scope="row">
                                    <Link href="/admin/connections/{c.slug}" class="tr-row-link font-bold">{c.name}</Link>
                                    <span class="tr-sub">{t(`connections.kind.${c.kind}`)}</span>
                                </th>
                                <td>
                                    <span class="tr-sub-block">
                                        <ConnectionState state={c.state} />
                                        {#if c.state !== 'ok' && c.state !== 'unchecked'}
                                            <span class="tr-sub">{t(errorKey(c))}</span>
                                        {/if}
                                    </span>
                                </td>
                                <td>{c.version ?? '–'}</td>
                                {#if can_open}
                                    <td><OpenLink href={c.open_url ?? null} label={t('connections.open.named', { name: c.name })} hint={t('status.open.none')} /></td>
                                {/if}
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
        {/if}
    </section>

    <section aria-labelledby="h-status-backups" class="flex flex-col gap-3">
        <div>
            <h2 id="h-status-backups" class="tr-panel-title">{t('status.backups')}</h2>
            <p class="tr-sub">{t('status.backups_lead')}</p>
        </div>
        {#if backups.warning}
            <p class="tr-error" role="alert">{t(`status.backups_warn.${backups.warning}`)}</p>
        {/if}
        {#if backups.files.length === 0}
            <EmptyState title={t('status.backups_empty')} body={t('status.backups_kept', { keep: backups.keep })} />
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
                                <th scope="row">{dateFormat.format(new Date(f.created_at))}</th>
                                <td>{f.app_version}</td>
                                <td>{bytesText(f.bytes, locale())}</td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
            <p class="tr-sub">
                {t('status.backups_total', { count: backups.files.length, size: bytesText(backups.total_bytes, locale()) })}
                · {t('status.backups_kept', { keep: backups.keep })}
                {#if backups.free_bytes !== null}· {t('status.backups_free', { size: bytesText(backups.free_bytes, locale()) })}{/if}
            </p>
        {/if}
    </section>
</div>
