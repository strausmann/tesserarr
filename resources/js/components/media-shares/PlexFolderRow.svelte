<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Field from '@/components/ui/Field.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import { t } from '@/lib/i18n';
    import {
        locked,
        STATE_TONE,
        type Kind,
        type RowModel,
    } from '@/lib/plex-shares';

    /**
     * One folder of a Plex library (MediaShare-FromPlex.dc.html): the box to tick it, the path in Plex, the path in
     * Tesserarr (the one field the person edits), the state the server worked out, and, once the row is ticked, the
     * name and the kind of the share. The row decides nothing: it shows `state` and `nameState` as the server said
     * them, and tells its parent what was typed.
     */
    let {
        row = $bindable(),
        onedit,
        onrename,
        ontoggle,
        onaccept,
    }: {
        row: RowModel;
        onedit: (row: RowModel) => void;
        onrename: (row: RowModel) => void;
        ontoggle: (row: RowModel) => void;
        onaccept: (row: RowModel) => void;
    } = $props();

    const tone = $derived(STATE_TONE[row.state]);
    const wrong = $derived(
        row.state === 'unreadable' ||
            row.state === 'forbidden_root' ||
            row.state === 'outside_allowed_roots' ||
            row.state === 'invalid',
    );
    const kinds = $derived(
        (['movies', 'series', 'music', 'other'] as const).map((kind) => ({
            value: kind,
            label: t(`shares.kind.${kind}`),
        })),
    );
    const hint = $derived(
        row.state === 'readable' || row.checking
            ? ''
            : t(`media_shares.plex.hint.${row.state}`, {
                  name: row.existing ?? '',
              }),
    );
    const nameError = $derived(
        row.nameState === 'ok'
            ? null
            : t(`media_shares.plex.name.${row.nameState}`),
    );
    const id = $derived(`tr-plex-${row.id.replace(/[^a-z0-9]+/gi, '-')}`);
    // Only a row nobody worked on yet is switched off: one that was ticked or typed into can still be corrected or
    // taken out, or it would block the others for good.
    const off = $derived(locked(row.state) && !row.selected && !row.touched);
</script>

<div
    class="tr-plexrow"
    class:tr-plexrow--on={row.selected}
    class:tr-plexrow--off={off}
    data-state={row.state}
>
    <label class="tr-check tr-plexrow-box">
        <input
            type="checkbox"
            checked={row.selected}
            disabled={off}
            aria-label={t('media_shares.plex.take', { path: row.plexPath })}
            onchange={() => ontoggle(row)}
        />
    </label>
    <div class="tr-plexrow-body">
        <div class="tr-plexrow-paths">
            <div class="tr-plexrow-from">
                <span class="tr-sub">{t('media_shares.plex.path_plex')}</span>
                <span class="tr-code tr-plexrow-code">{row.plexPath}</span>
            </div>
            <span class="tr-plexrow-arrow" aria-hidden="true">→</span>
            <Field
                purpose="identifier"
                label={t('media_shares.plex.path_here')}
                bind:value={row.local}
                placeholder="/srv/…"
                disabled={off}
                error={wrong && !row.checking ? hint : null}
                oninput={() => onedit(row)}
            />
            <span
                class="tr-state tr-state--{tone}"
                data-tag={row.state}
                aria-live="polite"
            >
                <svg
                    width="12"
                    height="12"
                    viewBox="0 0 12 12"
                    aria-hidden="true"
                >
                    {#if row.checking}
                        <circle
                            cx="6"
                            cy="6"
                            r="4"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                        />
                    {:else if tone === 'ok'}
                        <circle cx="6" cy="6" r="5" fill="currentColor" />
                    {:else if tone === 'warn'}
                        <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
                    {:else if tone === 'bad'}
                        <rect
                            x="1"
                            y="1"
                            width="10"
                            height="10"
                            rx="1"
                            fill="currentColor"
                        />
                    {:else}
                        <path
                            d="M2 6 H10"
                            stroke="currentColor"
                            stroke-width="2"
                        />
                    {/if}
                </svg>
                <span>
                    {row.checking
                        ? t('media_shares.plex.checking')
                        : t(`media_shares.plex.state.${row.state}`)}
                </span>
            </span>
        </div>
        {#if hint && !wrong}
            <span class="tr-field-hint" data-hint={row.state}>{hint}</span>
        {/if}
        {#if row.pair && !off}
            <label class="tr-check tr-plexrow-derive">
                <input
                    type="checkbox"
                    bind:checked={row.pairAccepted}
                    onchange={() => onaccept(row)}
                />
                <span>
                    {t('media_shares.plex.derive')}
                    <span class="tr-code">{row.pair.from}</span> →
                    <span class="tr-code">{row.pair.to}</span>
                </span>
            </label>
        {/if}
        {#if row.selected}
            <div class="tr-plexrow-create">
                <Field
                    purpose="name"
                    label={t('media_shares.name_label')}
                    bind:value={row.name}
                    error={nameError}
                    oninput={() => onrename(row)}
                />
                <Segmented
                    id="{id}-kind"
                    label={t('media_shares.content_kind')}
                    options={kinds}
                    bind:value={
                        () => row.kind, (value) => (row.kind = value as Kind)
                    }
                />
            </div>
        {/if}
    </div>
</div>
