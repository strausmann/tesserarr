<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'connections.title' };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import OpenLink from '@/components/OpenLink.svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import type { ConnectionRow, Kind } from '@/lib/connections';
    import { errorKey } from '@/lib/connections';
    import { t } from '@/lib/i18n';

    // The overview (Connections.dc.html): one card per kind, a row per
    // instance, no default instance. A row opens the detail page; the dashed
    // line adds one of that kind (only for those who may manage them).
    let {
        groups,
        can_manage,
    }: {
        groups: { kind: Kind; items: ConnectionRow[] }[];
        can_manage: boolean;
    } = $props();

    function detail(c: ConnectionRow): string {
        if (c.state === 'ok' || c.state === 'unchecked') {
            return '';
        }

        return c.reauth_required ? t('connections.reauth') : '';
    }
</script>

<AppHead title={t('connections.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('connections.title')}</h1>
            <p class="tr-lead">{t('connections.lead')}</p>
        </div>
    </header>

    <section aria-labelledby="h-conn-kinds" class="flex flex-col gap-3">
        <h2 id="h-conn-kinds" class="tr-panel-title">
            {t('connections.by_kind')}
        </h2>
        <div class="tr-kind-grid">
            {#each groups as group (group.kind)}
                <section
                    class="tr-panel tr-kind-card"
                    aria-labelledby="h-kind-{group.kind}"
                >
                    <h3 id="h-kind-{group.kind}" class="tr-panel-title">
                        {t(`connections.kind.${group.kind}`)}
                    </h3>
                    {#if group.items.length === 0}
                        <p class="tr-sub">{t('connections.none')}</p>
                    {:else}
                        <ul class="tr-kind-list">
                            {#each group.items as c (c.slug)}
                                <li class="tr-kind-item">
                                    <Link
                                        href="/admin/connections/{c.slug}"
                                        class="tr-kind-row"
                                    >
                                        <span class="tr-sub-block">
                                            <span class="font-bold">
                                                {c.name}
                                            </span>
                                            <span class="tr-sub">
                                                <code>
                                                    {c.slug}
                                                </code>{c.via_satellite
                                                    ? ` · ${t('connections.via', { name: c.via_satellite })}`
                                                    : ''}
                                            </span>
                                        </span>
                                        <span
                                            class="tr-sub-block tr-kind-state"
                                        >
                                            <ConnectionState
                                                state={c.state}
                                                detail={detail(c)}
                                            />
                                            {#if c.state === 'ok' && c.version}
                                                <span class="tr-sub">
                                                    {t('connections.version', {
                                                        version: c.version,
                                                    })}
                                                </span>
                                            {:else if
                                                c.state !== 'ok' &&
                                                c.state !== 'unchecked'
                                            }
                                                <span class="tr-sub">
                                                    {t(errorKey(c))}
                                                </span>
                                            {/if}
                                        </span>
                                    </Link>
                                    <OpenLink
                                        href={c.open_url ?? null}
                                        label={t('connections.open.named', {
                                            name: c.name,
                                        })}
                                        hint={null}
                                    />
                                </li>
                            {/each}
                        </ul>
                    {/if}
                    {#if can_manage}
                        <Link
                            href="/admin/connections/new/{group.kind}"
                            class="tr-kind-add"
                        >
                            +
                            {t('connections.add', {
                                kind: t(`connections.kind.${group.kind}`),
                            })}
                        </Link>
                    {/if}
                </section>
            {/each}
        </div>
    </section>
</div>
