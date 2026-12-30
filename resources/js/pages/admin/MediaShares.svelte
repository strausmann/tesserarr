<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'media_shares.title' };
</script>

<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import { Link, page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import RowActions from '@/components/ui/RowActions.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import Field from '@/components/ui/Field.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { t } from '@/lib/i18n';

    // The media shares (Shares.dc.html, "Medienfreigaben"): a name and the
    // root folder on this server. A new share is made on its own page (/media-shares/new, task 22b). The rules on a share (task 20) and the
    // folder browser (task 21) are on the page the row opens; so is the danger zone that removes the share (issue #282:
    // a removal is never an action of a row). A satellite share has
    // no choice here yet (task 18), and the root of a share is not changed
    // afterwards, so the edit dialog only renames. The path mappings of a
    // share are not part of the page props and are not shown (Spec 16.17 e).
    type Share = {
        id: number;
        name: string;
        site_type: 'central' | 'satellite';
        content_kind: 'movies' | 'series' | 'music' | 'other';
        root_path: string | null;
        root_name: string | null;
        readable: boolean;
        /** The folder lies on a path that is forbidden today (task 22b); the share stays and says so. */
        forbidden: boolean;
    };

    let { shares }: { shares: Share[] } = $props();

    // What a share holds labels its row in the friend's list (task 21a); until it is set, it is "mixed".
    const kinds = $derived(
        (['movies', 'series', 'music', 'other'] as const).map((kind) => ({
            value: kind,
            label: t(`shares.kind.${kind}`),
        })),
    );

    const columns = $derived<DataColumn[]>([
        { key: 'site', header: t('media_shares.col.site') },
        { key: 'kind', header: t('media_shares.col.kind') },
        { key: 'root', header: t('media_shares.col.root') },
    ]);

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );

    // The rules page needs `grants.manage`. A role that manages shares alone has no page a row could open, so its
    // removal is in the danger zone of the edit dialog instead (issue #282: a removal is never an action of a row).
    const canOpenRules = $derived(
        ((page.props as { permissions?: string[] }).permissions ?? []).includes(
            'grants.manage',
        ),
    );
    let asking = $state(false);

    function removeShare(): void {
        if (renaming) {
            router.delete(`/media-shares/${renaming.id}`, {
                onFinish: () => {
                    asking = false;
                    renaming = null;
                },
            });
        }
    }

    let renaming = $state<Share | null>(null);
    let renamed = $state('');
    let renamedKind = $state<string>('other');

    function openRename(share: Share): void {
        renamed = share.name;
        renamedKind = share.content_kind;
        asking = false;
        renaming = share;
    }

    function rename(): void {
        if (renaming) {
            router.put(
                `/media-shares/${renaming.id}`,
                { name: renamed, content_kind: renamedKind },
                { preserveScroll: true, onSuccess: () => (renaming = null) },
            );
        }
    }
</script>

<AppHead title={t('media_shares.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('media_shares.title')}</h1>
            <p class="tr-lead">{t('media_shares.lead')}</p>
        </div>
        <Link class="tr-button tr-button--primary" href="/media-shares/new">
            {t('media_shares.create')}
        </Link>
    </header>

    {#if errors.share}
        <p class="tr-sub" role="alert">{errors.share}</p>
    {/if}

    {#if shares.length === 0}
        <EmptyState
            title={t('media_shares.empty.title')}
            body={t('media_shares.empty.body')}
        />
    {:else}
        <DataList
            label={t('media_shares.list')}
            rows={shares}
            rowKey={(share) => share.id}
            {columns}
            titleHeader={t('media_shares.col.name')}
            actionsHeader={t('media_shares.col.actions')}
            open={
                canOpenRules
                    ? {
                          href: (share) => `/media-shares/${share.id}/grants`,
                          label: (share) =>
                              t('media_shares.rules', { name: share.name }),
                      }
                    : undefined
            }
        >
            {#snippet title(share)}
                {#if canOpenRules}
                    <Link
                        class="tr-row-link font-bold"
                        href={`/media-shares/${share.id}/grants`}
                        aria-label={t('media_shares.rules', {
                            name: share.name,
                        })}
                    >
                        {share.name}
                    </Link>
                {:else}
                    <span class="font-bold">{share.name}</span>
                {/if}
            {/snippet}
            <!-- A phone: the name, "this server · movies" and the folder under it, one line each. -->
            {#snippet summary(share)}
                {@render title(share)}
                <span class="tr-sub tr-card-meta">
                    <span class="sr-only">
                        {t('media_shares.col.site')}:
                    </span>{t(`media_shares.site.${share.site_type}`)}{
                        ' · '
                    }<span class="sr-only">
                        {t('media_shares.col.kind')}:
                    </span>{t(`shares.kind.${share.content_kind}`)}
                </span>
                <span class="tr-sub tr-card-meta">
                    <code class="tr-code">
                        {share.root_path ?? share.root_name}
                    </code>
                </span>
                {#if
                    (!share.readable && share.site_type === 'central') ||
                    share.forbidden
                }
                    <span class="tr-tags">
                        {#if !share.readable && share.site_type === 'central'}
                            <span class="tr-tag tr-tag--bad">
                                {t('media_shares.unreadable')}
                            </span>
                        {/if}
                        {#if share.forbidden}
                            <span class="tr-tag tr-tag--bad">
                                {t('media_shares.forbidden')}
                            </span>
                        {/if}
                    </span>
                {/if}
            {/snippet}
            {#snippet cell(share, column)}
                {#if column.key === 'site'}
                    {t(`media_shares.site.${share.site_type}`)}
                {:else if column.key === 'kind'}
                    {t(`shares.kind.${share.content_kind}`)}
                {:else}
                    <code class="tr-code">
                        {share.root_path ?? share.root_name}
                    </code>
                    {#if !share.readable && share.site_type === 'central'}
                        <span class="tr-tag tr-tag--bad">
                            {t('media_shares.unreadable')}
                        </span>
                    {/if}
                    {#if share.forbidden}
                        <span class="tr-tag tr-tag--bad">
                            {t('media_shares.forbidden')}
                        </span>
                    {/if}
                {/if}
            {/snippet}
            {#snippet actions(share)}
                <RowActions
                    name={share.name}
                    actions={[
                        {
                            key: 'rename',
                            label: t('media_shares.rename', {
                                name: share.name,
                            }),
                            icon: Pencil,
                            onclick: () => openRename(share),
                        },
                    ]}
                />
            {/snippet}
        </DataList>
    {/if}
</div>

<Dialog
    open={renaming !== null}
    title={t('media_shares.rename', { name: renaming?.name ?? '' })}
    onclose={() => (renaming = null)}
>
    <form
        id="tr-media-share-rename"
        class="flex flex-col gap-3"
        onsubmit={(e) => {
            e.preventDefault();
            rename();
        }}
    >
        <Field
            purpose="name"
            label={t('media_shares.name_label')}
            bind:value={renamed}
            error={errors.name ?? null}
            required
        />
        <Segmented
            id="tr-media-share-kind-edit"
            label={t('media_shares.content_kind')}
            options={kinds}
            bind:value={renamedKind}
        />
        <p class="tr-sub">{t('media_shares.root_fixed')}</p>
    </form>
    {#if !canOpenRules && renaming}
        <section
            class="tr-danger-zone flex flex-col flex-nowrap items-stretch gap-3"
            aria-labelledby="h-share-danger"
        >
            <h3 id="h-share-danger" class="font-bold">{t('grants.danger')}</h3>
            {#if asking}
                <div role="alert" class="flex flex-col gap-3">
                    <p>{t('media_shares.remove_confirm.body')}</p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="tr-button"
                            onclick={() => (asking = false)}
                        >
                            {t('common.cancel')}
                        </button>
                        <button
                            type="button"
                            class="tr-button tr-button--danger"
                            onclick={removeShare}
                        >
                            {t('media_shares.remove', { name: renaming.name })}
                        </button>
                    </div>
                </div>
            {:else}
                <button
                    type="button"
                    class="tr-button tr-button--danger self-start"
                    onclick={() => (asking = true)}
                >
                    {t('media_shares.remove', { name: renaming.name })}
                </button>
            {/if}
        </section>
    {/if}
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (renaming = null)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="submit"
            form="tr-media-share-rename"
            class="tr-button tr-button--primary"
        >
            {t('media_shares.save')}
        </button>
    {/snippet}
</Dialog>
