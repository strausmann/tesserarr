<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'users.title' };
</script>

<script lang="ts">
    import Lock from '@lucide/svelte/icons/lock';
    import LockOpen from '@lucide/svelte/icons/lock-open';
    import { Link, page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import Invitations from '@/components/invitations/Invitations.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import RowActions from '@/components/ui/RowActions.svelte';
    import type { DataColumn, RowAction } from '@/lib/data-list';
    import type { InvitationRow } from '@/lib/invitations';
    import { t } from '@/lib/i18n';

    // The accounts (Users.dc.html): who has which role, how they sign in,
    // the contact address of the account and the addresses the sign-in
    // providers reported, each labelled as what it is, and the open
    // invitations (task 10), the second factors of each account (task 12).
    type Identity = {
        method: string;
        provider_key: string;
        provider_email: string | null;
    };
    type Account = {
        id: number;
        username: string;
        display_name: string;
        contact_email: string | null;
        locked_at: string | null;
        role: string | null;
        identities: Identity[];
        self: boolean;
        mfa?: 'passkey' | 'totp' | 'both' | null;
    };

    let {
        users,
        roles,
        invitations = [],
        invitation_days = 7,
    }: { users: Account[]; roles: string[]; invitations?: InvitationRow[]; invitation_days?: number } = $props();
    let openInvitations = $state<InvitationRow[]>([]);
    $effect.pre(() => {
        openInvitations = invitations;
    });

    const shared = $derived(
        page.props as { permissions?: string[]; errors?: Record<string, string> },
    );
    const canManage = $derived((shared.permissions ?? []).includes('users.manage'));
    const errors = $derived(shared.errors ?? {});
    const canInvite = $derived((shared.permissions ?? []).includes('invitations.create'));
    const canRevokeInvitations = $derived((shared.permissions ?? []).includes('invitations.revoke'));

    // The role chosen in each row's select, until it is saved.
    let chosen = $state<Record<number, string>>({});

    const columns = $derived<DataColumn[]>([
        { key: 'role', header: t('users.col.role') },
        { key: 'sign_in', header: t('users.col.sign_in') },
        { key: 'contact', header: t('users.contact_email') },
    ]);

    function shownName(account: Account): string {
        return account.display_name.trim() !== '' ? account.display_name : account.username;
    }

    function roleLabel(role: string | null): string {
        if (role === 'operator' || role === 'user') {
            return t(`roles.name.${role}`);
        }

        return role ?? t('users.no_role');
    }

    function saveRole(account: Account): void {
        const role = chosen[account.id] ?? account.role;
        if (role) {
            router.put(`/users/${account.id}/role`, { role }, { preserveScroll: true });
        }
    }

    function setLock(account: Account, locked: boolean): void {
        const url = `/users/${account.id}/lock`;
        if (locked) {
            router.post(url, {}, { preserveScroll: true });
        } else {
            router.delete(url, { preserveScroll: true });
        }
    }

    // Locking has no other place yet: it moves into the danger zone of the account page with issue #284, and leaves
    // the row then.
    function actionsOf(account: Account): RowAction[] {
        if (!canManage || account.self) {
            return [];
        }

        return account.locked_at
            ? [{ key: 'unlock', label: t('users.unlock', { name: shownName(account) }), icon: LockOpen, onclick: () => setLock(account, false) }]
            : [{ key: 'lock', label: t('users.lock', { name: shownName(account) }), icon: Lock, danger: true, onclick: () => setLock(account, true) }];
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

        {#if errors.role || errors.lock}
            <p class="tr-error" role="alert">{errors.role ?? errors.lock}</p>
        {/if}

        {#if users.length === 0}
            <EmptyState title={t('users.empty.title')} body={t('users.empty.body')} />
        {:else}
            <DataList
                label={t('users.all')}
                rows={users}
                rowKey={(account) => account.id}
                {columns}
                titleHeader={t('users.col.user')}
                actionsHeader={t('users.col.actions')}
                open={{ href: (account) => `/users/${account.id}`, label: (account) => t('row.open', { name: shownName(account) }) }}
            >
                {#snippet title(account)}
                    <Link href="/users/{account.id}" class="tr-row-link font-bold">{shownName(account)}</Link>
                    <span class="tr-sub">
                        {account.username}{#if account.self}{' · '}{t('users.you')}{/if}
                    </span>
                    {#if account.locked_at}
                        <span class="tr-tag tr-tag--bad">{t('users.locked')}</span>
                    {/if}
                {/snippet}
                {#snippet cell(account, column)}
                    {#if column.key === 'role'}
                        {#if canManage}
                            <div class="tr-role-cell">
                                <label class="sr-only" for="role-{account.id}">
                                    {t('users.role_of', { name: shownName(account) })}
                                </label>
                                <select
                                    id="role-{account.id}"
                                    class="tr-select"
                                    value={chosen[account.id] ?? account.role ?? ''}
                                    onchange={(e) => (chosen[account.id] = e.currentTarget.value)}
                                >
                                    {#each roles as role (role)}
                                        <option value={role}>{roleLabel(role)}</option>
                                    {/each}
                                </select>
                                <button type="button" class="tr-button" onclick={() => saveRole(account)}>
                                    {t('users.save_role')}
                                </button>
                            </div>
                        {:else}
                            {roleLabel(account.role)}
                        {/if}
                    {:else if column.key === 'sign_in'}
                        {#if account.identities.length === 0}
                            <span class="tr-sub">{t('users.local_only')}</span>
                        {:else}
                            <ul class="flex flex-col gap-1">
                                {#each account.identities as identity (identity.method + identity.provider_key)}
                                    <li>
                                        <span class="tr-tag">{identity.method} · {identity.provider_key}</span>
                                        <span class="tr-sub">
                                            {t('users.provider_email')}:
                                            {identity.provider_email ?? t('users.none')}
                                        </span>
                                    </li>
                                {/each}
                            </ul>
                        {/if}
                        <span class="tr-sub">{t('users.mfa.row', { by: t(`users.mfa.by_${account.mfa ?? 'none'}`) })}</span>
                    {:else}
                        {account.contact_email ?? t('users.none')}
                    {/if}
                {/snippet}
                {#snippet actions(account)}
                    {@const items = actionsOf(account)}
                    {#if items.length > 0}
                        <RowActions actions={items} name={shownName(account)} />
                    {/if}
                {/snippet}
            </DataList>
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
