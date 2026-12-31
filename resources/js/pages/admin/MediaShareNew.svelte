<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'media_shares.new.title' };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { untrack } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import PlexProposals from '@/components/media-shares/PlexProposals.svelte';
    import Field from '@/components/ui/Field.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import { t } from '@/lib/i18n';
    import {
        readViewport,
        scrollToReveal,
        subscribeViewport,
    } from '@/lib/viewport';

    /**
     * A new media share (MediaShare-FromPlex.dc.html, task 22b): take over the folders Plex already knows, or make one
     * by hand. "From Plex" is the first choice when a Plex connection exists. `return` is the way back of the guided
     * setup (a relative path the server checked); the manual form leaves through the redirect the server sends,
     * the import through the path the server answers with.
     */
    let {
        connections,
        return: returnTo = null,
        roots_limited: rootsLimited = false,
        shares = [],
    }: {
        connections: { id: number; slug: string; name: string }[];
        return?: string | null;
        roots_limited?: boolean;
        shares?: { name: string; root_path: string }[];
    } = $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );

    // The first choice is made once, when the page opens: "From Plex" when a Plex connection exists.
    let tab = $state<'plex' | 'hand'>(
        untrack(() => (connections.length > 0 ? 'plex' : 'hand')),
    );
    let name = $state('');
    let root = $state('');
    let kind = $state<string>('other');
    let busy = $state(false);

    const kinds = $derived(
        (['movies', 'series', 'music', 'other'] as const).map((value) => ({
            value,
            label: t(`shares.kind.${value}`),
        })),
    );
    // A folder in or above another share is allowed; the form says so while the path is typed, as the import does
    // for its rows. By the text only: the server says it again after creating, by the real folder.
    const overlapping = $derived.by(() => {
        const typed = root
            .trim()
            .replace(/\/{2,}/g, '/')
            .replace(/(.)\/$/, '$1');
        const within = (inner: string, outer: string) =>
            inner !== outer &&
            inner.startsWith(outer === '/' ? '/' : `${outer}/`);

        return typed.startsWith('/')
            ? shares.find(
                  (share) =>
                      within(typed, share.root_path) ||
                      within(share.root_path, typed),
              )
            : undefined;
    });
    const tabs = $derived([
        { value: 'plex', label: t('media_shares.new.from_plex') },
        { value: 'hand', label: t('media_shares.new.by_hand') },
    ]);

    // With the keyboard open the focused field may lie below the visible area (iOS only shrinks the visual viewport,
    // and the page is as short as before): the page scrolls it above the pinned button bar. The page leaves the
    // room for that scroll itself (.tr-plexhand).
    let formEl = $state<HTMLFormElement | null>(null);
    function revealFocused(): void {
        const field = document.activeElement;
        if (
            formEl === null ||
            !(field instanceof HTMLElement) ||
            !formEl.contains(field)
        ) {
            return;
        }
        const bar = formEl.querySelector<HTMLElement>('.tr-actions');
        const by = scrollToReveal(
            field.getBoundingClientRect(),
            readViewport(),
            bar?.offsetHeight ?? 0,
        );
        if (by !== 0) {
            window.scrollBy({ top: by });
        }
    }
    $effect(() => {
        if (tab !== 'hand') {
            return;
        }
        document.addEventListener('focusin', revealFocused);
        const stop = subscribeViewport(revealFocused);

        return () => {
            document.removeEventListener('focusin', revealFocused);
            stop();
        };
    });

    function create(): void {
        busy = true;
        router.post(
            '/media-shares',
            {
                name,
                site_type: 'central',
                root_path: root,
                content_kind: kind,
                ...(returnTo ? { return: returnTo } : {}),
            },
            { preserveScroll: true, onFinish: () => (busy = false) },
        );
    }
</script>

<AppHead title={t('media_shares.new.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <Link class="tr-back" href={returnTo ?? '/media-shares'}>
                {returnTo
                    ? t('media_shares.new.back_setup')
                    : t('media_shares.new.back')}
            </Link>
            <h1 class="tr-page-title">{t('media_shares.new.title')}</h1>
            <p class="tr-lead">{t('media_shares.new.lead')}</p>
        </div>
    </header>

    <Segmented
        id="tr-media-share-source"
        label={t('media_shares.new.source')}
        options={tabs}
        bind:value={tab as string}
    />

    {#if tab === 'plex'}
        {#if connections.length === 0}
            <div class="tr-empty">
                <p class="tr-empty-title">
                    {t('media_shares.new.no_plex.title')}
                </p>
                <p class="tr-empty-body">
                    {t('media_shares.new.no_plex.body')}
                </p>
                <div class="tr-empty-action">
                    <Link class="tr-button" href="/connections">
                        {t('media_shares.new.no_plex.action')}
                    </Link>
                </div>
            </div>
        {:else}
            {#if rootsLimited}
                <p class="tr-sub">{t('media_shares.new.roots_limited')}</p>
            {/if}
            <PlexProposals
                {connections}
                {returnTo}
                onmanual={() => (tab = 'hand')}
            />
        {/if}
    {:else}
        <form
            bind:this={formEl}
            id="tr-media-share-create"
            class="tr-panel tr-plexhand"
            onsubmit={(event) => {
                event.preventDefault();
                create();
            }}
        >
            <h2 class="tr-panel-title">
                {t('media_shares.new.by_hand_title')}
            </h2>
            <Field
                purpose="name"
                label={t('media_shares.name_label')}
                bind:value={name}
                error={errors.name ?? null}
                required
            />
            <!-- The note belongs to the field: empty, it takes no gap of its own. -->
            <div>
                <Field
                    purpose="identifier"
                    label={t('media_shares.root_label')}
                    bind:value={root}
                    hint={t('media_shares.root_hint')}
                    placeholder="/srv/media/series"
                    error={errors.root_path ?? errors.site_type ?? null}
                    required
                />
                <p
                    class="tr-sub"
                    class:mt-2={overlapping !== undefined}
                    role="status"
                >
                    {overlapping
                        ? t('media_shares.plex.hint.overlaps_share', {
                              name: overlapping.name,
                          })
                        : ''}
                </p>
            </div>
            <Segmented
                id="tr-media-share-kind"
                label={t('media_shares.content_kind')}
                options={kinds}
                bind:value={kind}
            />
            <div class="tr-actions">
                <button
                    type="submit"
                    class="tr-button tr-button--primary"
                    disabled={busy}
                >
                    {t('media_shares.create')}
                </button>
            </div>
        </form>
    {/if}
</div>
