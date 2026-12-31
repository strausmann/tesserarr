<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'users.title' };
</script>

<script lang="ts">
    import { Link, page } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import Invitations from '@/components/invitations/Invitations.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Pager from '@/components/ui/Pager.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import type { InvitationRow } from '@/lib/invitations';
    import { t } from '@/lib/i18n';
    import { roleName } from '@/lib/roles';
    import { identityLabel } from '@/lib/ways';

    // The accounts (Users.dc.html): who is who, with which role, how they sign in, and whether the account is locked
    // — and nothing more (issue #282). A row is a link to the page of the account: the role, the lock, the addresses
    // and the second factors are there, where they have room and a question before they act. Below the list, the open
    // invitations (task 10). The list shows 25 accounts to a page.
    type Identity = {
        method: string;
        provider_key: string;
        name: string | null;
        /** Switched off by a recovery (ADR-0037). */
        off?: boolean;
    };
    type Account = {
        id: number;
        username: string;
        display_name: string;
        locked_at: string | null;
        role: string | null;
        identities: Identity[];
        self: boolean;
    };
    type PagerState = {
        page: number;
        newer: string | null;
        older: string | null;
        shown: number;
        total: number;
    };

    let {
        users,
        pager,
        invitations = [],
        invitation_days = 7,
    }: {
        users: Account[];
        pager: PagerState;
        invitations?: InvitationRow[];
        invitation_days?: number;
    } = $props();
    let openInvitations = $state<InvitationRow[]>([]);
    $effect.pre(() => {
        openInvitations = invitations;
    });

    const shared = $derived(page.props as { permissions?: string[] });
    const canInvite = $derived(
        (shared.permissions ?? []).includes('invitations.create'),
    );
    const canRevokeInvitations = $derived(
        (shared.permissions ?? []).includes('invitations.revoke'),
    );

    const columns = $derived<DataColumn[]>([
        { key: 'role', header: t('users.col.role') },
        { key: 'sign_in', header: t('users.col.sign_in') },
    ]);

    function shownName(account: Account): string {
        return account.display_name.trim() !== ''
            ? account.display_name
            : account.username;
    }

    // The name of each way an account signs in; "local only" for one without any entry.
    function signIn(account: Account): string {
        return account.identities.length === 0
            ? t('users.local_only')
            : account.identities.map(wayName).join(', ');
    }

    /** The name of a way, saying so where a recovery switched it off. */
    function wayName(identity: Identity): string {
        const name = identityLabel(identity, t);

        return identity.off
            ? `${name} (${t('users.ways.switched_off')})`
            : name;
    }
</script>

<AppHead title={t('users.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('users.title')}</h1>
            <p class="tr-lead">{t('users.lead')}</p>
        </div>
    </header>

    <section aria-labelledby="h-users" class="flex flex-col gap-3">
        <h2 id="h-users" class="tr-panel-title">{t('users.all')}</h2>

        {#if users.length === 0}
            <EmptyState
                title={t('users.empty.title')}
                body={t('users.empty.body')}
            />
        {:else}
            <DataList
                label={t('users.all')}
                rows={users}
                rowKey={(account) => account.id}
                {columns}
                titleHeader={t('users.col.user')}
                open={{
                    href: (account) => `/users/${account.id}`,
                    label: (account) =>
                        t('row.open', { name: shownName(account) }),
                }}
            >
                {#snippet title(account)}
                    <Link
                        href="/users/{account.id}"
                        class="tr-row-link font-bold"
                    >
                        {shownName(account)}
                    </Link>
                    <span class="tr-sub">
                        {account.username}{#if account.self}
                            {' · '}{t('users.you')}
                        {/if}
                    </span>
                    {#if account.locked_at}
                        <span class="tr-tag tr-tag--bad">
                            {t('users.locked')}
                        </span>
                    {/if}
                {/snippet}
                <!-- A phone: the name, "username · sign-in" under it, the role and the lock as tags; no labels to read. -->
                {#snippet summary(account)}
                    <Link
                        href="/users/{account.id}"
                        class="tr-row-link font-bold"
                    >
                        {shownName(account)}
                    </Link>
                    <span class="tr-sub tr-card-meta">
                        {account.username}{#if account.self}
                            {' · '}{t('users.you')}
                        {/if}{' · '}<span class="sr-only">
                            {t('users.col.sign_in')}:
                        </span>{signIn(account)}
                    </span>
                    <span class="tr-tags">
                        <span class="tr-tag">
                            <span class="sr-only">
                                {t('users.col.role')}:
                            </span>{roleName(account.role, t)}
                        </span>
                        {#if account.locked_at}
                            <span class="tr-tag tr-tag--bad">
                                {t('users.locked')}
                            </span>
                        {/if}
                    </span>
                {/snippet}
                {#snippet cell(account, column)}
                    {#if column.key === 'role'}
                        <span class="tr-tag">{roleName(account.role, t)}</span>
                    {:else if account.identities.length === 0}
                        <span class="tr-sub">{t('users.local_only')}</span>
                    {:else}
                        <ul class="flex flex-wrap gap-1">
                            {#each
                                account.identities as identity (identity.method +
                                identity.provider_key)
                            }
                                <li>
                                    <span class="tr-tag">
                                        {wayName(identity)}
                                    </span>
                                </li>
                            {/each}
                        </ul>
                    {/if}
                {/snippet}
            </DataList>
            <Pager
                label={t('users.pages')}
                count={t('users.count', {
                    shown: pager.shown,
                    total: pager.total,
                })}
                newer={pager.newer}
                older={pager.older}
                newerLabel={t('pager.previous')}
                olderLabel={t('pager.next')}
                home="/users"
            />
        {/if}
    </section>

    {#if canInvite || canRevokeInvitations}
        <Invitations
            bind:invitations={openInvitations}
            canCreate={canInvite}
            canRevoke={canRevokeInvitations}
            defaultDays={invitation_days}
        />
    {/if}
</div>
