<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { locale, t } from '@/lib/i18n';
    import type { Preset, TokenRow } from '@/lib/api-tokens';
    import { revokeToken } from '@/lib/api-tokens';
    import Pager from '@/components/ui/Pager.svelte';
    import TokenForm from './TokenForm.svelte';
    import TokenUsage from './TokenUsage.svelte';

    // The token page (Tokens.dc.html), shared by account/Tokens (the own
    // tokens) and admin/Tokens (every token, with its owner). The token
    // itself is never part of the props: right after issuing it is held
    // here, in memory, and shown once.
    let {
        scope,
        tokens,
        grantable,
        administrative,
        presets,
        can,
        base_url,
        pager,
        send = undefined,
        copy = undefined,
    }: {
        scope: 'own' | 'all';
        tokens: TokenRow[];
        grantable: string[];
        administrative: string[];
        presets: Preset[];
        can: { issue: boolean; revoke_any: boolean; view_roles: boolean };
        base_url: string;
        pager: {
            page: number;
            newer: string | null;
            older: string | null;
            shown: number;
            total: number;
        };
        send?: typeof fetch;
        copy?: (text: string) => Promise<void>;
    } = $props();

    const columns = $derived<DataColumn[]>([
        { key: 'permissions', header: t('tokens.permissions') },
        { key: 'last_used', header: t('tokens.col.last_used'), nowrap: true },
        { key: 'expires', header: t('tokens.col.expires'), nowrap: true },
    ]);

    let issued = $state<{ token: TokenRow; plainText: string } | null>(null);
    let selectedId = $state<number | null>(null);
    let confirming = $state(false);
    let revokeError = $state<string | null>(null);
    let revokeInvitations = $state(false);

    // The token shown in detail: the chosen one, else the newest.
    const selected = $derived(
        tokens.find((tk) => tk.id === selectedId) ?? tokens[0] ?? null,
    );

    const dateFormat = $derived(
        new Intl.DateTimeFormat(locale(), {
            dateStyle: 'medium',
            timeStyle: 'short',
        }),
    );

    function format(iso: string | null): string {
        return iso ? dateFormat.format(new Date(iso)) : '–';
    }

    function ownerName(token: TokenRow): string {
        if (!token.owner) {
            return '';
        }

        return token.owner.display_name.trim() !== ''
            ? token.owner.display_name
            : token.owner.username;
    }

    function permissionsOf(token: TokenRow): string {
        return token.permissions.map((p) => t(`perm.${p}`)).join(', ') || '–';
    }

    function onissued(token: TokenRow, plainText: string): void {
        issued = { token, plainText };
        selectedId = token.id;
        router.reload({ only: ['tokens', 'pager'] });
    }

    async function revoke(): Promise<void> {
        if (!selected) {
            return;
        }
        const gone = selected;
        const withInvitations =
            revokeInvitations && (gone.open_invitations ?? 0) > 0;
        revokeError = null;
        if (await revokeToken(gone, send, withInvitations)) {
            confirming = false;
            if (issued?.token.id === gone.id) {
                issued = null;
            }
            selectedId = null;
            router.reload({ only: ['tokens', 'pager'] });
        } else {
            revokeError = t('tokens.revoke_failed');
        }
    }
</script>

<AppHead title={t(scope === 'all' ? 'nav.tokens' : 'nav.my_tokens')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">
                {t(scope === 'all' ? 'tokens.title' : 'tokens.title_own')}
            </h1>
            <p class="tr-lead">{t('tokens.lead')}</p>
        </div>
    </header>

    {#if can.issue}
        <div class="tr-token-grid">
            <TokenForm
                {grantable}
                {administrative}
                {presets}
                canViewRoles={can.view_roles}
                {onissued}
                {send}
            />
            <TokenUsage {issued} baseUrl={base_url} {format} {copy} />
        </div>
    {/if}

    <section aria-labelledby="h-token-list" class="flex flex-col gap-3">
        <h2 id="h-token-list" class="tr-panel-title">{t('tokens.existing')}</h2>

        {#if tokens.length === 0}
            <EmptyState
                title={t('tokens.empty.title')}
                body={t('tokens.empty.body')}
            />
        {:else}
            <DataList
                label={t('tokens.existing')}
                rows={tokens}
                rowKey={(token) => token.id}
                {columns}
                titleHeader={t(
                    scope === 'all'
                        ? 'tokens.col.name_owner'
                        : 'tokens.col.name',
                )}
                open={{
                    href: () => '#token-detail',
                    label: (token) => t('row.open', { name: token.name }),
                    onclick: (token) => (selectedId = token.id),
                }}
                current={(token) => selected?.id === token.id}
                detailOf={(token) => selected?.id === token.id}
            >
                <!-- The detail opens right under its token, so a long list does not hide it behind the last row. -->
                {#snippet detail(token)}
                    <section
                        id="token-detail"
                        class="tr-panel"
                        aria-labelledby="h-token-detail"
                    >
                        <div>
                            <h2 id="h-token-detail" class="tr-panel-title">
                                {t('tokens.detail', { name: token.name })}
                            </h2>
                            <p class="tr-sub">{t('tokens.detail_note')}</p>
                        </div>
                        <dl class="tr-token-facts">
                            {#if token.owner}
                                <dt>{t('tokens.owner')}</dt>
                                <dd>{ownerName(token)}</dd>
                            {/if}
                            <dt>{t('tokens.permissions')}</dt>
                            <dd>{permissionsOf(token)}</dd>
                            <dt>{t('tokens.col.last_used')}</dt>
                            <dd>
                                {token.last_used_at
                                    ? format(token.last_used_at)
                                    : t('tokens.never_used')}
                            </dd>
                            <dt>{t('tokens.col.expires')}</dt>
                            <dd>
                                {token.expires_at
                                    ? format(token.expires_at)
                                    : t('tokens.never')}
                            </dd>
                        </dl>

                        {#if token.mine || can.revoke_any}
                            <section
                                class="tr-danger-zone"
                                aria-labelledby="h-token-danger"
                            >
                                <div>
                                    <h3
                                        id="h-token-danger"
                                        class="tr-panel-title"
                                    >
                                        {t('tokens.danger')}
                                    </h3>
                                    <p class="text-ink-2">
                                        {t('tokens.danger_text')}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    class="tr-button tr-button--danger"
                                    onclick={() => {
                                        revokeInvitations = false;
                                        confirming = true;
                                    }}
                                >
                                    {t('tokens.revoke')}
                                </button>
                            </section>
                        {/if}
                    </section>
                {/snippet}
                {#snippet title(token)}
                    <a
                        href="#token-detail"
                        class="tr-row-link font-bold"
                        onclick={() => (selectedId = token.id)}
                    >
                        {token.name}
                    </a>
                    {#if scope === 'all'}
                        <span class="tr-sub">
                            {ownerName(token)}{#if token.mine}
                                {' · '}{t('users.you')}
                            {/if}
                        </span>
                    {/if}
                {/snippet}
                <!-- A phone: the name, the owner, and when it was used last and until when it holds. -->
                {#snippet summary(token)}
                    {@render title(token)}
                    <span class="tr-sub tr-card-meta">
                        {t('tokens.col.last_used')}:
                        {token.last_used_at
                            ? format(token.last_used_at)
                            : t('tokens.never_used')}{' · '}{t(
                            'tokens.col.expires',
                        )}:
                        {token.expires_at
                            ? format(token.expires_at)
                            : t('tokens.never')}
                    </span>
                {/snippet}
                {#snippet cell(token, column)}
                    {#if column.key === 'permissions'}
                        {permissionsOf(token)}
                    {:else if column.key === 'last_used'}
                        {token.last_used_at
                            ? format(token.last_used_at)
                            : t('tokens.never_used')}
                    {:else}
                        {token.expires_at
                            ? format(token.expires_at)
                            : t('tokens.never')}
                    {/if}
                {/snippet}
            </DataList>
            {#if pager.newer || pager.older}
                <Pager
                    label={t('tokens.pages')}
                    count={t('tokens.count', {
                        shown: pager.shown,
                        total: pager.total,
                    })}
                    newer={pager.newer}
                    older={pager.older}
                    newerLabel={t('pager.previous')}
                    olderLabel={t('pager.next')}
                    home="/tokens"
                />
            {/if}
        {/if}
    </section>

    {#if selected}
        <Dialog
            bind:open={confirming}
            title={t('tokens.revoke_title', { name: selected.name })}
        >
            <p>{t('tokens.revoke_confirm')}</p>
            {#if (selected.open_invitations ?? 0) > 0}
                <label class="tr-check">
                    <input type="checkbox" bind:checked={revokeInvitations} />
                    <span>
                        {t('tokens.revoke_invitations', {
                            count: selected.open_invitations ?? 0,
                        })}
                    </span>
                </label>
            {/if}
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
                    {t('tokens.revoke_now')}
                </button>
            {/snippet}
        </Dialog>
    {/if}
</div>
