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
    import RemoveAccount from '@/components/users/RemoveAccount.svelte';
    import type { RemovalPreview } from '@/components/users/RemoveAccount.svelte';
    import SecondFactors from '@/components/users/SecondFactors.svelte';
    import type { Mfa } from '@/components/users/SecondFactors.svelte';
    import SharesSeen from '@/components/users/SharesSeen.svelte';
    import type { SharesView } from '@/components/users/SharesSeen.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { locale, t } from '@/lib/i18n';
    import { isBuiltInRole, roleName } from '@/lib/roles';
    import { identityLabel } from '@/lib/ways';

    // One account for the operator (User-Detail.dc.html, issue #284): the role, the ways to sign in, the second
    // factors, the account address, the media shares the account sees, the latest log entries and the danger zone
    // (lock, recovery invitation, removal). What a section needs the server decides: `shares` and `entries` are
    // null for who may not see them, `removal` where removing is refused, `actions` for who may not manage users. The role and the lock are here, not on the
    // list (issue #282: a list row is a link, rare and destructive actions have a place of their own).
    type Identity = {
        id: number;
        method: string;
        provider_key: string;
        name: string | null;
        provider_email: string | null;
        usable: boolean;
        /** Switched off by a recovery (ADR-0037). */
        off?: boolean;
    };
    // What the server refuses this person on this account, each action null or why not (App\Accounts\AccountActions).
    type Refusal =
        | 'self'
        | 'permissions'
        | 'last_operator'
        | 'invitations'
        | null;
    type Actions = Record<
        'role' | 'email' | 'lock' | 'remove' | 'recover' | 'reset',
        Refusal
    >;

    let {
        account,
        roles = [],
        actions,
        email,
        identities,
        usable,
        entries,
        shares,
        removal,
        mailHold = null,
        links = null,
        switchedOff = 0,
        confirm = ensureConfirmed,
        mfa,
    }: {
        account: {
            id: number;
            username: string;
            display_name: string;
            role: string | null;
            locked_at: string | null;
            self: boolean;
            password: boolean;
            password_off?: boolean;
            invited_at: string | null;
            recovered_at?: string | null;
            recovery_rejected_at?: string | null;
            recovery_reset_advised?: boolean;
        };
        roles?: string[];
        actions: Actions | null;
        email: EmailState;
        identities: Identity[];
        usable: { password: boolean; passkey: boolean };
        entries: ActivityEntry[] | null;
        shares: SharesView | null;
        removal: RemovalPreview | null;
        mailHold?: { releasable: boolean } | null;
        // How many open invitation links a lock, a recovery or another role would end (ADR-0030).
        links?: {
            lock: number;
            recovery: number;
            issued?: number;
            roles: Record<string, number>;
        } | null;
        /** Ways to sign in a recovery link switches off (ADR-0037). */
        switchedOff?: number;
        confirm?: typeof ensureConfirmed;
        mfa: Mfa;
    } = $props();

    const shown = $derived(
        account.display_name.trim() !== ''
            ? account.display_name
            : account.username,
    );
    const shared = $derived(
        page.props as {
            permissions?: string[];
            errors?: Record<string, string>;
        },
    );
    const granted = $derived(shared.permissions ?? []);
    const errors = $derived(shared.errors ?? {});
    const canManage = $derived(granted.includes('users.manage'));
    // Only what the server would do for this person is offered; where it would not, a sentence says why.
    const canRecover = $derived(actions?.recover === null);

    function why(refusal: Refusal | undefined): string | null {
        return refusal
            ? t(`users.detail.blocked.${refusal}`, { name: shown })
            : null;
    }

    /** The built-in roles and the own ones apart, so that a name alone never says which is which. */
    const roleGroups = $derived(
        [
            { label: 'roles.built_in', roles: roles.filter(isBuiltInRole) },
            {
                label: 'roles.own',
                roles: roles.filter((name) => !isBuiltInRole(name)),
            },
        ].filter((group) => group.roles.length > 0),
    );

    const role = $derived(roleName(account.role, t));
    const date = (iso: string): string =>
        new Date(iso).toLocaleDateString(locale(), { dateStyle: 'medium' });

    // The ways to sign in, each with its state. A password or a passkey is the account's own; the others are identities.
    const ways = $derived.by(() => {
        const of = (method: string) =>
            identities.filter((identity) => identity.method === method);
        const linked = (method: string, label: string) => {
            const found = of(method);

            return found.length === 0
                ? [
                      {
                          key: method,
                          name: label,
                          meta: t('users.ways.not_connected'),
                          on: false,
                          off: false,
                          switched: false,
                      },
                  ]
                : found.map((identity) => ({
                      key: `${method}-${identity.id}`,
                      name: identityLabel(identity, t),
                      meta: `${t('users.provider_email')}: ${identity.provider_email ?? t('users.none')}`,
                      on: identity.usable && !identity.off,
                      off: !identity.usable,
                      switched: identity.off === true,
                  }));
        };
        const active = mfa.passkeys.filter((key) => !key.off).length;
        const switchedPasskeys = mfa.passkeys.length > 0 && active === 0;
        const passwordOff = account.password_off === true;

        return [
            {
                key: 'passkey',
                name: t('users.ways.passkey'),
                meta:
                    mfa.passkeys.length === 0
                        ? t('users.ways.not_set_up')
                        : mfa.passkeys
                              .map((key) => {
                                  const added = key.created_at
                                      ? t('users.ways.passkey_added', {
                                            name: key.name,
                                            date: date(key.created_at),
                                        })
                                      : key.name;

                                  return key.off
                                      ? `${added} (${t('users.ways.switched_off')})`
                                      : added;
                              })
                              .join(', '),
                on: active > 0 && usable.passkey,
                off: active > 0 && !usable.passkey,
                switched: switchedPasskeys,
            },
            {
                key: 'password',
                name: t('users.ways.password'),
                meta: t(
                    account.password || passwordOff
                        ? 'users.ways.set_up'
                        : 'users.ways.not_set_up',
                ),
                on: account.password && usable.password,
                off: account.password && !usable.password,
                switched: passwordOff,
            },
            ...linked('oidc', t('users.ways.oidc')),
            ...linked('plex', t('users.ways.plex')),
            ...(of('header').length > 0
                ? linked('header', t('users.ways.header'))
                : []),
        ];
    });

    // The role chosen in the select, until it is saved.
    let chosenRole = $state<string | null>(null);
    const chosen = $derived(chosenRole ?? account.role ?? '');

    // A refusal stays on the page until the person does something else (picks another role, opens the question again);
    // the answer to the next request is shown again.
    let roleMessageSeen = $state(false);
    let lockMessageSeen = $state(false);

    async function saveRole(): Promise<void> {
        if (chosen) {
            roleMessageSeen = false;
            if (
                !(await confirm(
                    'change_role',
                    t('confirmation.action.change_role'),
                ))
            ) {
                return;
            }
            router.put(
                `/users/${account.id}/role`,
                { role: chosen },
                { preserveScroll: true, onSuccess: () => (chosenRole = null) },
            );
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
            <div class="tr-title-row">
                <h1 class="tr-page-title tr-page-title--own">{shown}</h1>
                <span class="tr-tag">{role}</span>
                <span class="tr-tag" class:tr-tag--bad={account.locked_at}>
                    {t(
                        account.locked_at
                            ? 'users.detail.locked'
                            : 'users.detail.active',
                    )}
                </span>
            </div>
            <p class="tr-lead wrap-anywhere">
                {t('users.detail.username', { name: account.username })}{#if
                    account.invited_at
                }
                    {' · '}
                    {t('users.detail.invited', {
                        date: date(account.invited_at),
                    })}
                {/if}{#if account.recovered_at}
                    {' · '}
                    {t('users.detail.recovered', {
                        date: date(account.recovered_at),
                    })}
                {/if}{#if account.recovery_rejected_at}
                    ·
                    {t('users.detail.recovery_rejected', {
                        date: date(account.recovery_rejected_at),
                    })}
                {/if}
            </p>
        </div>
        <Link href="/users" class="tr-button">{t('users.back')}</Link>
    </header>

    {#if actions}
        <section aria-labelledby="h-role" class="tr-panel">
            <h2 id="h-role" class="tr-panel-title">{t('users.detail.role')}</h2>
            <p class="tr-sub">
                {t('users.detail.role_lead')}
                {#if granted.includes('roles.manage')}
                    {t('users.detail.role_lead_see')}
                    <Link href="/roles">{t('roles.title')}</Link>.
                {/if}
                {t('users.detail.role_lead_operator')}
            </p>
            {#if errors.role && !roleMessageSeen}
                <p class="tr-error" role="alert">{errors.role}</p>
            {/if}
            {#if actions.role}
                <p class="tr-note" role="note">{why(actions.role)}</p>
            {:else}
                <div class="tr-role-cell">
                    <select
                        id="role-select"
                        class="tr-select"
                        aria-label={t('users.role_of', { name: shown })}
                        value={chosen}
                        onchange={(e) => {
                            chosenRole = e.currentTarget.value;
                            roleMessageSeen = true;
                        }}
                    >
                        {#each roleGroups as group (group.label)}
                            <optgroup label={t(group.label)}>
                                {#each group.roles as option (option)}
                                    <option value={option}>
                                        {roleName(option, t)}
                                    </option>
                                {/each}
                            </optgroup>
                        {/each}
                    </select>
                    <button
                        type="button"
                        class="tr-button"
                        disabled={chosen === (account.role ?? '')}
                        onclick={saveRole}
                    >
                        {t('users.save_role')}
                    </button>
                </div>
                {#if
                    chosen !== (account.role ?? '') &&
                    (links?.roles[chosen] ?? 0) > 0
                }
                    <p class="tr-note" role="status">
                        {t('users.links.role', {
                            count: links?.roles[chosen] ?? 0,
                        })}
                    </p>
                {/if}
            {/if}
        </section>
    {/if}

    <section aria-labelledby="h-methods" class="tr-panel">
        <h2 id="h-methods" class="tr-panel-title">
            {t('users.detail.methods')}
        </h2>
        <ul class="tr-activity" aria-labelledby="h-methods">
            {#each ways as way (way.key)}
                <li class="tr-activity-row tr-way">
                    <span class="tr-way-text">
                        <span class="tr-activity-what">{way.name}</span>
                        <span class="tr-sub">{way.meta}</span>
                    </span>
                    <span class="tr-tag" class:tr-tag--ok={way.on}>
                        {t(
                            way.switched
                                ? 'users.ways.switched_off'
                                : way.on
                                  ? 'users.ways.active'
                                  : way.off
                                    ? 'users.ways.disabled'
                                    : 'users.ways.off',
                        )}
                    </span>
                </li>
            {/each}
        </ul>
        {#if canRecover}
            <p class="tr-sub">{t('users.detail.methods_hint')}</p>
        {/if}
    </section>

    <SecondFactors
        userId={account.id}
        name={shown}
        {mfa}
        canReset={actions?.reset === null}
        blocked={why(actions?.reset)}
        openLinks={links?.recovery ?? 0}
        issuedLinks={links?.issued ?? 0}
        rejectedAt={
            account.recovery_reset_advised ? account.recovery_rejected_at : null
        }
        onreset={() =>
            router.reload({ only: ['account', 'mfa', 'entries', 'links'] })
        }
    />

    <section aria-labelledby="h-contact" class="tr-panel">
        <h2 id="h-contact" class="tr-panel-title">
            {t('users.detail.contact')}
        </h2>
        <p class="tr-sub">{t('users.detail.contact_lead')}</p>
        {#if mailHold}
            <p class="tr-note" role="note">
                {t(
                    mailHold.releasable
                        ? 'users.detail.mail_held'
                        : 'users.detail.mail_held_key_only',
                    { name: shown },
                )}
            </p>
        {/if}
        <AccountEmailForm
            {email}
            action="/users/{account.id}/email"
            release={
                actions && !actions.email
                    ? `/users/${account.id}/email/pending`
                    : null
            }
            label={t('users.detail.email_of', { name: shown })}
            submit={t('users.detail.email_save')}
            locked={actions ? why(actions.email) : t('users.detail.read_only')}
            operator
        />
    </section>

    {#if shares}
        <SharesSeen
            name={shown}
            {shares}
            canManageShares={granted.includes('shares.manage')}
        />
    {/if}

    {#if entries}
        <section aria-labelledby="h-entries" class="tr-panel">
            <div class="tr-panel-head">
                <h2 id="h-entries" class="tr-panel-title">
                    {t('users.detail.entries')}
                </h2>
                <Link
                    href="/audit?who=account:{account.id}&period=30d"
                    class="tr-button"
                >
                    {t('users.detail.entries_filter')}
                </Link>
            </div>
            {#if entries.length === 0}
                <EmptyState
                    title={t('users.detail.entries_empty')}
                    body={t('users.detail.entries_empty_body')}
                />
            {:else}
                <ActivityList {entries} label={t('users.detail.entries')} />
            {/if}
        </section>
    {/if}

    {#if canManage && !account.self}
        <section
            aria-labelledby="h-danger"
            class="tr-danger-zone flex flex-col flex-nowrap items-stretch gap-3 wrap-anywhere"
        >
            <h2 id="h-danger" class="tr-panel-title">
                {t('users.detail.danger')}
            </h2>
            <p>{t('users.detail.danger_lead', { name: shown })}</p>
            {#if errors.lock && !lockMessageSeen}
                <p class="tr-error" role="alert">{errors.lock}</p>
            {/if}
            {#if errors.remove}
                <p class="tr-error" role="alert">{errors.remove}</p>
            {/if}

            {#if actions?.lock === 'permissions'}
                <p class="tr-note" role="note">{why(actions.lock)}</p>
            {/if}

            {#if actions?.lock === null}
                <div class="tr-danger-row">
                    <div>
                        <h3 class="tr-danger-title">
                            {t(
                                account.locked_at
                                    ? 'users.unlock'
                                    : 'users.lock',
                                { name: shown },
                            )}
                        </h3>
                        <p class="tr-sub">
                            {t(
                                account.locked_at
                                    ? 'users.detail.unlock_body'
                                    : 'users.detail.lock_body',
                            )}
                        </p>
                    </div>
                    {#if account.locked_at}
                        <!-- The text is short, the name is in the accessible name: a long name must not make the button wide. -->
                        <button
                            type="button"
                            class="tr-button self-start"
                            aria-label={t('users.unlock', { name: shown })}
                            onclick={() => setLock(false)}
                        >
                            {t('users.unlock_short')}
                        </button>
                    {:else if asking}
                        <div role="alert" class="flex flex-col gap-3">
                            <p>{t('users.detail.lock_ask', { name: shown })}</p>
                            {#if (links?.lock ?? 0) > 0}
                                <p>
                                    {t('users.links.lock', {
                                        count: links?.lock ?? 0,
                                    })}
                                </p>
                            {/if}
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
                                    aria-label={t('users.lock', {
                                        name: shown,
                                    })}
                                    onclick={() => setLock(true)}
                                >
                                    {t('users.lock_short')}
                                </button>
                            </div>
                        </div>
                    {:else}
                        <button
                            type="button"
                            class="tr-button tr-button--danger self-start"
                            aria-label={t('users.lock', { name: shown })}
                            onclick={() => {
                                asking = true;
                                lockMessageSeen = true;
                            }}
                        >
                            {t('users.lock_short')}
                        </button>
                    {/if}
                </div>
            {/if}

            {#if canRecover}
                <!-- Its own explanation, checkbox and link come with it: heading above, not beside. -->
                <div class="tr-danger-row tr-danger-row--stacked">
                    <h3 class="tr-danger-title">
                        {t('users.detail.recovery_title')}
                    </h3>
                    <RecoveryInvitation
                        userId={account.id}
                        name={shown}
                        hasAddress={email.confirmed !== null}
                        openLinks={links?.recovery ?? 0}
                        issuedLinks={links?.issued ?? 0}
                        {switchedOff}
                    />
                </div>
            {:else if actions?.recover === 'invitations'}
                <div class="tr-danger-row tr-danger-row--stacked">
                    <h3 class="tr-danger-title">
                        {t('users.detail.recovery_title')}
                    </h3>
                    <p class="tr-sub">{why(actions.recover)}</p>
                </div>
            {/if}

            {#if removal}
                <div class="tr-danger-row">
                    <div>
                        <h3 class="tr-danger-title">
                            {t('users.remove.button')}
                        </h3>
                        <p class="tr-sub">
                            {t('users.remove.lead', { name: shown })}
                        </p>
                    </div>
                    <RemoveAccount
                        userId={account.id}
                        name={shown}
                        username={account.username}
                        preview={removal}
                    />
                </div>
            {/if}

            {#if actions?.remove === 'last_operator'}
                <p class="tr-note" role="note">
                    {t('users.detail.last_operator', { name: shown })}
                </p>
            {/if}
        </section>
    {/if}
</div>
