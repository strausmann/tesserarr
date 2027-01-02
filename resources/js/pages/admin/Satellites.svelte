<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'satellites.title' };
</script>

<script lang="ts">
    import Check from '@lucide/svelte/icons/check';
    import Copy from '@lucide/svelte/icons/copy';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import { router } from '@inertiajs/svelte';
    import { onMount } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import LiveIndicator from '@/components/LiveIndicator.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import RowActions from '@/components/ui/RowActions.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { copyText } from '@/lib/clipboard';
    import { locale, t } from '@/lib/i18n';
    import { showRefusal } from '@/lib/refusals';
    import { reloadSoon, useLive } from '@/lib/live.svelte';
    import type { SatelliteRow } from '@/lib/satellites';
    import {
        ago,
        composeFor,
        kindOf,
        probeSatellite,
        registerSatellite,
        revokeSatellite,
    } from '@/lib/satellites';

    // The satellites (Satellites.dc.html): where they run, whether they are
    // alive, what they did last. The token of a new satellite is held here, in
    // memory, and shown once; it is never a prop. The list follows the
    // announcements of the server (task 22), so "waiting for the first report"
    // turns into "online" without a reload; without a socket it asks every 30
    // seconds (lib/live.svelte.ts).
    let {
        satellites,
        central_url,
        version,
        refresh_seconds = 10,
        send = undefined,
        copy = undefined,
    }: {
        satellites: SatelliteRow[];
        central_url: string;
        version: string;
        refresh_seconds?: number;
        send?: typeof fetch;
        copy?: (text: string) => Promise<void>;
    } = $props();

    const listColumns = $derived<DataColumn[]>([
        { key: 'state', header: t('satellites.col.state') },
        { key: 'last_job', header: t('satellites.col.last_job') },
    ]);

    let selectedId = $state<number | null>(null);
    const selected = $derived(
        satellites.find((s) => s.id === selectedId) ?? satellites[0] ?? null,
    );

    const live = useLive(
        'satellites',
        ['.satellite.status.changed', '.satellite.job.finished'],
        () => reloadSoon(['satellites']),
    );

    // The "last seen 12 s ago" of every row moves on its own.
    let now = $state(new Date());
    onMount(() => {
        const timer = setInterval(() => {
            now = new Date();
        }, refresh_seconds * 1000);

        return () => clearInterval(timer);
    });

    const dateFormat = $derived(
        new Intl.DateTimeFormat(locale(), { dateStyle: 'medium' }),
    );
    const when = (iso: string | null) =>
        iso ? ago(iso, now, locale()) : t('satellites.never');

    function stateText(s: SatelliteRow): string {
        const label = t(`satellites.state.${s.state}`);

        return s.state === 'online' ||
            s.state === 'stale' ||
            s.state === 'offline'
            ? `${label} · ${ago(s.last_seen_at, now, locale())}`
            : label;
    }

    function jobText(s: SatelliteRow): string {
        if (!s.last_job) {
            return '–';
        }

        return t('satellites.job_line', {
            type: t(`satellites.job_type.${s.last_job.type}`),
            status: t(`satellites.job_status.${s.last_job.status}`),
            when: ago(s.last_job.at, now, locale()),
        });
    }

    function metaText(s: SatelliteRow): string {
        if (s.state === 'waiting') {
            return t('satellites.registered_at', {
                date: s.registered_at
                    ? dateFormat.format(new Date(s.registered_at))
                    : '–',
            });
        }

        return [
            s.version,
            t('satellites.registered_at', {
                date: s.registered_at
                    ? dateFormat.format(new Date(s.registered_at))
                    : '–',
            }),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    // --- register ------------------------------------------------------------

    let registering = $state(false);
    let newName = $state('');
    let registerError = $state<string | null>(null);
    let fieldError = $state<string | null>(null);
    let registerForm = $state<HTMLFormElement>();
    let busy = $state(false);
    let issued = $state<{ satellite: SatelliteRow; plainText: string } | null>(
        null,
    );
    let copied = $state<string | null>(null);

    async function register(): Promise<void> {
        if (busy) {
            return;
        }
        // Held before anything is awaited: the binding is emptied when the page goes (lib/refusals.ts).
        const sentFrom = registerForm ?? null;
        // A token is a credential: it needs a fresh second factor, like any API token.
        if (
            !(await ensureConfirmed(
                'issue_token',
                t('confirmation.action.issue_token'),
            ))
        ) {
            return;
        }
        busy = true;
        registerError = null;
        fieldError = null;
        const result = await registerSatellite(newName, send);
        busy = false;

        if (result.ok) {
            issued = {
                satellite: result.satellite,
                plainText: result.plainText,
            };
            selectedId = result.satellite.id;
            registering = false;
            newName = '';
            router.reload({ only: ['satellites'] });

            return;
        }
        if (result.reason === 'validation') {
            fieldError = result.errors.name ?? t('satellites.register_failed');
            void showRefusal({ name: fieldError }, sentFrom);
        } else if (result.reason !== 'throttled') {
            // The rate limit has its toast (lib/throttled.ts): no fault of its own to report.
            registerError = t(
                result.reason === 'signed_out'
                    ? 'tokens.signed_out'
                    : 'satellites.register_failed',
            );
            void showRefusal({ form: registerError }, sentFrom);
        }
    }

    async function copyIt(key: string, text: string): Promise<void> {
        try {
            await (copy ?? copyText)(text);
            copied = key;
        } catch {
            copied = null;
        }
    }

    const compose = $derived(
        composeFor({
            centralUrl: central_url,
            version,
            roots: `${
                (issued?.satellite.name ?? 'media')
                    .toLowerCase()
                    .replace(/[^a-z0-9]+/g, '-')
                    .replace(/^-|-$/g, '') || 'media'
            }=/media`,
        }),
    );

    // --- probe ---------------------------------------------------------------

    let probeNote = $state<{ id: number; text: string; bad: boolean } | null>(
        null,
    );

    async function probe(s: SatelliteRow): Promise<void> {
        const result = await probeSatellite(s.id, send);
        if (result === 'throttled') {
            return;
        }
        probeNote = {
            id: s.id,
            text: t(`satellites.probe_${result}`, { name: s.name }),
            bad: result !== 'sent',
        };
        router.reload({ only: ['satellites'] });
    }

    // --- revoke --------------------------------------------------------------

    let confirming = $state(false);
    let revokeError = $state<string | null>(null);

    async function revoke(): Promise<void> {
        if (!selected) {
            return;
        }
        revokeError = null;
        const revoked = await revokeSatellite(selected.id, send);
        if (revoked === 'throttled') {
            return;
        }
        if (revoked) {
            confirming = false;
            if (issued?.satellite.id === selected.id) {
                issued = null;
            }
            selectedId = null;
            router.reload({ only: ['satellites'] });
        } else {
            revokeError = t('satellites.revoke_failed');
        }
    }
</script>

<AppHead title={t('satellites.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('satellites.title')}</h1>
            <p class="tr-lead">{t('satellites.lead')}</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <LiveIndicator status={live.status()} />
            <button
                type="button"
                class="tr-button tr-button--primary"
                onclick={() => (registering = true)}
            >
                {t('satellites.register')}
            </button>
        </div>
    </header>

    {#if issued}
        <section class="tr-panel tr-panel--accent" aria-labelledby="h-sat-new">
            <div class="tr-panel-head">
                <h2 id="h-sat-new" class="tr-panel-title">
                    {t('satellites.issued', { name: issued.satellite.name })}
                </h2>
                <span class="tr-sub">{t('satellites.token_once')}</span>
            </div>
            <div class="flex flex-col gap-1.5">
                <span id="sat-tok-l" class="tr-field-label">
                    {t('satellites.token')}
                </span>
                <div class="tr-token-secret">
                    <code class="tr-code" aria-labelledby="sat-tok-l">
                        {issued.plainText}
                    </code>
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => copyIt('token', issued!.plainText)}
                    >
                        {copied === 'token'
                            ? t('tokens.copied')
                            : t('tokens.copy')}
                    </button>
                </div>
                <p class="tr-sub">{t('satellites.token_file_hint')}</p>
            </div>
            <div class="flex flex-col gap-1.5">
                <div class="flex items-center justify-between gap-3">
                    <span id="sat-cmp-l" class="tr-field-label">
                        {t('satellites.compose')}
                    </span>
                    <button
                        type="button"
                        class="tr-icon-button"
                        aria-label={t('satellites.copy_compose')}
                        title={t('satellites.copy_compose')}
                        onclick={() => copyIt('compose', compose)}
                    >
                        {#if copied === 'compose'}
                            <Check size={18} aria-hidden="true" />
                        {:else}
                            <Copy size={18} aria-hidden="true" />
                        {/if}
                    </button>
                </div>
                <pre class="tr-pre" aria-labelledby="sat-cmp-l">{compose}</pre>
            </div>
            <p class="tr-sub">
                {t('satellites.after_run', { name: issued.satellite.name })}
            </p>
        </section>
    {/if}

    <section aria-labelledby="h-sat-list" class="flex flex-col gap-3">
        <h2 id="h-sat-list" class="tr-panel-title">{t('satellites.list')}</h2>

        {#if satellites.length === 0}
            <EmptyState
                title={t('satellites.empty.title')}
                body={t('satellites.empty.body')}
            />
        {:else}
            <DataList
                label={t('satellites.list')}
                rows={satellites}
                rowKey={(s) => s.id}
                columns={listColumns}
                titleHeader={t('satellites.col.satellite')}
                actionsHeader={t('satellites.col.actions')}
                open={{
                    href: () => '#satellite-detail',
                    label: (s) => t('row.open', { name: s.name }),
                    onclick: (s) => (selectedId = s.id),
                }}
                current={(s) => selected?.id === s.id}
            >
                {#snippet title(s)}
                    <a
                        href="#satellite-detail"
                        class="tr-row-link font-bold"
                        onclick={() => (selectedId = s.id)}
                    >
                        {s.name}
                    </a>
                    <span class="tr-sub">{metaText(s)}</span>
                {/snippet}
                <!-- A phone: the name and its version, the state, the last job, one line each. -->
                {#snippet summary(s)}
                    {@render title(s)}
                    <span class="tr-card-meta">
                        {@render cell(s, { key: 'state', header: '' })}
                    </span>
                    <span class="tr-sub tr-card-meta">{jobText(s)}</span>
                {/snippet}
                {#snippet cell(s, column)}
                    {#if column.key === 'state'}
                        <span class="tr-state tr-state--{kindOf(s.state)}">
                            <svg
                                width="12"
                                height="12"
                                viewBox="0 0 12 12"
                                aria-hidden="true"
                            >
                                {#if kindOf(s.state) === 'ok'}
                                    <circle
                                        cx="6"
                                        cy="6"
                                        r="5"
                                        fill="currentColor"
                                    />
                                {:else if kindOf(s.state) === 'warn'}
                                    <path
                                        d="M6 1 L11 11 L1 11 Z"
                                        fill="currentColor"
                                    />
                                {:else if kindOf(s.state) === 'bad'}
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
                            <span>{stateText(s)}</span>
                        </span>
                    {:else}
                        <span class="tr-sub-block">
                            <span>{jobText(s)}</span>
                            <span class="tr-sub">
                                {t('satellites.used', {
                                    when: when(s.token_last_used_at),
                                })}
                            </span>
                        </span>
                    {/if}
                {/snippet}
                {#snippet actions(s)}
                    {#if s.state !== 'revoked'}
                        <RowActions
                            name={s.name}
                            actions={[
                                {
                                    key: 'probe',
                                    label: t('satellites.probe_label', {
                                        name: s.name,
                                    }),
                                    icon: RefreshCw,
                                    onclick: () => probe(s),
                                },
                            ]}
                        />
                    {/if}
                {/snippet}
            </DataList>
            <p class="tr-sub">{t('satellites.row_hint')}</p>
            {#if probeNote}
                <p class={probeNote.bad ? 'tr-error' : 'tr-sub'} role="status">
                    {probeNote.text}
                </p>
            {/if}
        {/if}
    </section>

    {#if selected}
        <section
            id="satellite-detail"
            class="tr-panel"
            aria-labelledby="h-sat-detail"
        >
            <div class="tr-panel-head">
                <h2 id="h-sat-detail" class="tr-panel-title">
                    {t('satellites.detail', { name: selected.name })}
                </h2>
                <span class="tr-sub">{metaText(selected)}</span>
            </div>
            <dl class="tr-facts">
                <dt>{t('satellites.col.state')}</dt>
                <dd>{stateText(selected)}</dd>
                <dt>{t('satellites.col.last_job')}</dt>
                <dd>{jobText(selected)}</dd>
                <dt>{t('satellites.token_used')}</dt>
                <dd>{when(selected.token_last_used_at)}</dd>
                <dt>{t('satellites.shares')}</dt>
                <dd>
                    {selected.shares.length > 0
                        ? selected.shares.join(', ')
                        : t('satellites.no_shares')}
                </dd>
                {#if selected.roots.length > 0}
                    <dt>{t('satellites.roots')}</dt>
                    <dd>{selected.roots.join(', ')}</dd>
                {/if}
                {#if selected.capabilities.length > 0}
                    <dt>{t('satellites.capabilities')}</dt>
                    <dd>
                        {selected.capabilities
                            .map((c) => t(`satellites.job_type.${c}`))
                            .join(', ')}
                    </dd>
                {/if}
            </dl>
            {#if selected.state !== 'revoked'}
                <div>
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => probe(selected)}
                    >
                        {t('satellites.probe')}
                    </button>
                </div>

                <section class="tr-danger-zone" aria-labelledby="h-sat-danger">
                    <div>
                        <h3 id="h-sat-danger" class="tr-panel-title">
                            {t('satellites.danger')}
                        </h3>
                        <p class="text-ink-2">{t('satellites.danger_text')}</p>
                    </div>
                    <button
                        type="button"
                        class="tr-button tr-button--danger"
                        onclick={() => (confirming = true)}
                    >
                        {t('satellites.revoke', { name: selected.name })}
                    </button>
                </section>
            {/if}
        </section>
    {/if}
</div>

<Dialog bind:open={registering} title={t('satellites.register')}>
    <form
        id="tr-satellite-register"
        bind:this={registerForm}
        class="flex flex-col gap-3"
        onsubmit={(e) => {
            e.preventDefault();
            register();
        }}
    >
        <Field
            purpose="name"
            label={t('satellites.name_label')}
            bind:value={newName}
            hint={t('satellites.name_hint')}
            error={fieldError}
            required
        />
        {#if registerError}
            <p class="tr-error" role="alert">{registerError}</p>
        {/if}
    </form>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (registering = false)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="submit"
            form="tr-satellite-register"
            class="tr-button tr-button--primary"
            disabled={busy}
        >
            {t('satellites.register')}
        </button>
    {/snippet}
</Dialog>

<Dialog
    open={confirming && selected !== null}
    title={t('satellites.revoke_title', { name: selected?.name ?? '' })}
    onclose={() => (confirming = false)}
>
    <p>{t('satellites.revoke_confirm')}</p>
    {#if revokeError}
        <p class="tr-error" role="alert">{revokeError}</p>
    {/if}
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (confirming = false)}
        >
            {t('tokens.keep')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={revoke}
        >
            {t('satellites.revoke_now')}
        </button>
    {/snippet}
</Dialog>
