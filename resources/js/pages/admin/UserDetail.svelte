<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'users.title' };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import AccountEmailForm from '@/components/account/AccountEmailForm.svelte';
    import type { EmailState } from '@/components/account/AccountEmailForm.svelte';
    import ActivityList from '@/components/account/ActivityList.svelte';
    import type { ActivityEntry } from '@/components/account/ActivityList.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import EmptyState from '@/components/EmptyState.svelte';
    import RecoveryInvitation from '@/components/invitations/RecoveryInvitation.svelte';
    import SecondFactors from '@/components/users/SecondFactors.svelte';
    import type { Mfa } from '@/components/users/SecondFactors.svelte';
    import { t } from '@/lib/i18n';
    import { identityLabel } from '@/lib/ways';

    // One account for the operator (User-Detail.dc.html). Task 8a builds the
    // contact section (the account address, confirmed by its owner through a
    // link), the sign-in methods with the provider addresses and the latest
    // log entries; task 10 the recovery invitation; task 12 the second
    // factors and their reset. Grants (21a) join with their task. The role
    // and the lock are here, not on the list (issue #282: a list row is a
    // link, rare and destructive actions have a place of their own): the role
    // with its save button, the lock in the danger zone with its question.
    type Identity = { id: number; method: string; provider_key: string; name: string | null; provider_email: string | null };

    let {
        account,
        roles = [],
        email,
        identities,
        entries,
        mfa,
    }: {
        account: {
            id: number;
            username: string;
            display_name: string;
            role: string | null;
            locked_at: string | null;
            self: boolean;
        };
        roles?: string[];
        email: EmailState;
        identities: Identity[];
        entries: ActivityEntry[];
        mfa: Mfa;
    } = $props();

    const shown = $derived(account.display_name.trim() !== '' ? account.display_name : account.username);
    const shared = $derived(page.props as { permissions?: string[]; errors?: Record<string, string> });
    const granted = $derived(shared.permissions ?? []);
    const errors = $derived(shared.errors ?? {});
    const canManage = $derived(granted.includes('users.manage'));
    // A recovery invitation also needs invitations.create; the server checks the rest.
    const canRecover = $derived(canManage && granted.includes('invitations.create') && !account.self);

    function roleLabel(name: string | null): string {
        return name === 'operator' || name === 'user' ? t(`roles.name.${name}`) : (name ?? t('users.no_role'));
    }

    const role = $derived(roleLabel(account.role));

    // The role chosen in the select, until it is saved.
    let chosenRole = $state<string | null>(null);
    const chosen = $derived(chosenRole ?? account.role ?? '');

    // A refusal stays on the page until the person does something else (picks another role, opens the question again);
    // the answer to the next request is shown again.
    let roleMessageSeen = $state(false);
    let lockMessageSeen = $state(false);

    function saveRole(): void {
        if (chosen) {
            roleMessageSeen = false;
            router.put(`/users/${account.id}/role`, { role: chosen }, { preserveScroll: true, onSuccess: () => (chosenRole = null) });
        }
    }

    // The lock asks first: it signs the account out. The server refuses the last operator, the own account and an
    // account with more permissions than the actor.
    let asking = $state(false);

    function setLock(locked: boolean): void {
        const url = `/users/${account.id}/lock`;
        lockMessageSeen = false;
        const done = { preserveScroll: true, onFinish: () => (asking = false) };
        if (locked) {
            router.post(url, {}, done);
        } else {
            router.delete(url, done);
        }
    }
</script>

<AppHead title={shown} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title tr-page-title--own">{shown}</h1>
            <p class="tr-lead">
                {account.username} · {role}{#if account.locked_at}
                    · <span class="tr-tag tr-tag--bad">{t('users.locked')}</span>{/if}
            </p>
        </div>
        <Link href="/users" class="tr-button">{t('users.back')}</Link>
    </header>

    {#if canManage && roles.length > 0}
        <section aria-labelledby="h-role" class="tr-panel">
            <h2 id="h-role" class="tr-panel-title">{t('users.detail.role')}</h2>
            <p class="tr-sub">{t('users.detail.role_lead')}</p>
            {#if errors.role && !roleMessageSeen}
                <p class="tr-error" role="alert">{errors.role}</p>
            {/if}
            <div class="tr-role-cell">
                <select id="role-select" class="tr-select" aria-label={t('users.role_of', { name: shown })} value={chosen} onchange={(e) => { chosenRole = e.currentTarget.value; roleMessageSeen = true; }}>
                    {#each roles as option (option)}
                        <option value={option}>{roleLabel(option)}</option>
                    {/each}
                </select>
                <button type="button" class="tr-button" disabled={chosen === (account.role ?? '')} onclick={saveRole}>
                    {t('users.save_role')}
                </button>
            </div>
        </section>
    {/if}

    <div class="tr-settings-grid tr-settings-grid--two">
        <section aria-labelledby="h-contact" class="tr-panel">
            <h2 id="h-contact" class="tr-panel-title">{t('users.detail.contact')}</h2>
            <p class="tr-sub">{t('users.detail.contact_lead')}</p>
            <AccountEmailForm
                {email}
                action="/users/{account.id}/email"
                release={canManage ? `/users/${account.id}/email/pending` : null}
                label={t('users.detail.email_of', { name: shown })}
                submit={t('users.detail.email_save')}
                locked={canManage ? null : t('users.detail.read_only')}
            />
        </section>

        <section aria-labelledby="h-methods" class="tr-panel">
            <h2 id="h-methods" class="tr-panel-title">{t('users.detail.methods')}</h2>
            {#if identities.length === 0}
                <p class="tr-sub">{t('users.local_only')}</p>
            {:else}
                <ul class="tr-activity" aria-labelledby="h-methods">
                    {#each identities as identity (identity.id)}
                        <li class="tr-activity-row">
                            <span class="tr-tag">{identityLabel(identity, t)}</span>
                            <span class="tr-sub">
                                {t('users.provider_email')}:
                                <span class="tr-email-address">{identity.provider_email ?? t('users.none')}</span>
                            </span>
                        </li>
                    {/each}
                </ul>
            {/if}
            {#if canRecover}
                <RecoveryInvitation userId={account.id} name={shown} />
            {/if}
        </section>
    </div>

    <SecondFactors userId={account.id} name={shown} {mfa} canReset={canRecover} onreset={() => router.reload({ only: ['mfa', 'entries'] })} />

    <section aria-labelledby="h-entries" class="tr-panel">
        <h2 id="h-entries" class="tr-panel-title">{t('users.detail.entries')}</h2>
        {#if entries.length === 0}
            <EmptyState title={t('users.detail.entries_empty')} body={t('users.detail.entries_empty_body')} />
        {:else}
            <ActivityList {entries} label={t('users.detail.entries')} />
        {/if}
    </section>

    {#if canManage && !account.self}
        <section aria-labelledby="h-danger" class="tr-danger-zone flex flex-col flex-nowrap items-stretch gap-3">
            <h2 id="h-danger" class="tr-panel-title">{t('users.detail.danger')}</h2>
            <p>{account.locked_at ? t('users.detail.unlock_body') : t('users.detail.lock_body')}</p>
            {#if errors.lock && !lockMessageSeen}
                <p class="tr-error" role="alert">{errors.lock}</p>
            {/if}
            {#if account.locked_at}
                <!-- The text is short, the name is in the accessible name: a long name must not make the button wide. -->
                <button type="button" class="tr-button self-start" aria-label={t('users.unlock', { name: shown })} onclick={() => setLock(false)}>
                    {t('users.unlock_short')}
                </button>
            {:else if asking}
                <div role="alert" class="flex flex-col gap-3">
                    <p>{t('users.detail.lock_ask', { name: shown })}</p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="tr-button" onclick={() => (asking = false)}>{t('common.cancel')}</button>
                        <button type="button" class="tr-button tr-button--danger" aria-label={t('users.lock', { name: shown })} onclick={() => setLock(true)}>
                            {t('users.lock_short')}
                        </button>
                    </div>
                </div>
            {:else}
                <button type="button" class="tr-button tr-button--danger self-start" aria-label={t('users.lock', { name: shown })} onclick={() => { asking = true; lockMessageSeen = true; }}>
                    {t('users.lock_short')}
                </button>
            {/if}
        </section>
    {/if}
</div>
