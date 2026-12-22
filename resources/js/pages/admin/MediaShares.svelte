<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'media_shares.title' };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { t } from '@/lib/i18n';

    // The media shares (Shares.dc.html, "Medienfreigaben"): a name and the
    // root folder on this server. A new share is made on its own page (/media-shares/new, task 22b). The rules on a share (task 20) and the
    // folder browser (task 21) come with their tasks. A satellite share has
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

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ?? {}) as Record<string, string>,
    );

    let renaming = $state<Share | null>(null);
    let renamed = $state('');
    let renamedKind = $state<string>('other');

    function openRename(share: Share): void {
        renamed = share.name;
        renamedKind = share.content_kind;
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

    let removing = $state<Share | null>(null);

    function remove(): void {
        if (removing) {
            router.delete(`/media-shares/${removing.id}`, {
                preserveScroll: true,
                onFinish: () => (removing = null),
            });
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
        <Link class="tr-button tr-button--primary" href="/media-shares/new">{t('media_shares.create')}</Link>
    </header>

    {#if errors.share}
        <p class="tr-sub" role="alert">{errors.share}</p>
    {/if}

    {#if shares.length === 0}
        <EmptyState title={t('media_shares.empty.title')} body={t('media_shares.empty.body')} />
    {:else}
        <div class="tr-table-wrap">
            <table class="tr-table" aria-label={t('media_shares.list')}>
                <thead>
                    <tr>
                        <th scope="col">{t('media_shares.col.name')}</th>
                        <th scope="col">{t('media_shares.col.site')}</th>
                        <th scope="col">{t('media_shares.col.kind')}</th>
                        <th scope="col">{t('media_shares.col.root')}</th>
                        <th scope="col">{t('media_shares.col.actions')}</th>
                    </tr>
                </thead>
                <tbody>
                    {#each shares as share (share.id)}
                        <tr>
                            <th scope="row" class="font-bold">{share.name}</th>
                            <td>{t(`media_shares.site.${share.site_type}`)}</td>
                            <td>{t(`shares.kind.${share.content_kind}`)}</td>
                            <td>
                                <code class="tr-code">{share.root_path ?? share.root_name}</code>
                                {#if !share.readable && share.site_type === 'central'}
                                    <span class="tr-tag tr-tag--bad">{t('media_shares.unreadable')}</span>
                                {/if}
                                {#if share.forbidden}
                                    <span class="tr-tag tr-tag--bad">{t('media_shares.forbidden')}</span>
                                {/if}
                            </td>
                            <td>
                                <div class="tr-actions">
                                    <Link class="tr-button" href={`/media-shares/${share.id}/grants`} aria-label={t('media_shares.rules', { name: share.name })}>
                                        {t('media_shares.rules_short')}
                                    </Link>
                                    <button
                                        type="button"
                                        class="tr-button"
                                        aria-label={t('media_shares.rename', { name: share.name })}
                                        onclick={() => openRename(share)}
                                    >
                                        {t('media_shares.rename_short')}
                                    </button>
                                    <button
                                        type="button"
                                        class="tr-button tr-button--danger"
                                        aria-label={t('media_shares.remove', { name: share.name })}
                                        onclick={() => (removing = share)}
                                    >
                                        {t('media_shares.remove_short')}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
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
        <Field purpose="name" label={t('media_shares.name_label')} bind:value={renamed} error={errors.name ?? null} required />
        <Segmented id="tr-media-share-kind-edit" label={t('media_shares.content_kind')} options={kinds} bind:value={renamedKind} />
        <p class="tr-sub">{t('media_shares.root_fixed')}</p>
    </form>
    {#snippet footer()}
        <button type="button" class="tr-button" onclick={() => (renaming = null)}>{t('common.cancel')}</button>
        <button type="submit" form="tr-media-share-rename" class="tr-button tr-button--primary">
            {t('media_shares.save')}
        </button>
    {/snippet}
</Dialog>

<Dialog
    open={removing !== null}
    title={t('media_shares.remove_confirm.title', { name: removing?.name ?? '' })}
    onclose={() => (removing = null)}
>
    <p>{t('media_shares.remove_confirm.body')}</p>
    {#snippet footer()}
        <button type="button" class="tr-button" onclick={() => (removing = null)}>{t('common.cancel')}</button>
        <button type="button" class="tr-button tr-button--danger" onclick={remove}>
            {t('media_shares.remove', { name: removing?.name ?? '' })}
        </button>
    {/snippet}
</Dialog>
