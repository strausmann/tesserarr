<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script lang="ts" module>
    export type SwitchedOffEntry = {
        way: 'password' | 'passkey' | 'identity';
        id: number | null;
        method: string | null;
        name: string | null;
        created_at: string | null;
        last_used_at: string | null;
    };

    export type Recovery = {
        switched_off: SwitchedOffEntry[];
        /** The new way that has not yet proven the second factor. */
        waiting: { method: string; name: string | null } | null;
        app: boolean;
        /** Has the account a second factor that can answer for the waiting way? */
        factor: boolean;
        passkeys: number;
        email: string | null;
        pgp: string | null;
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import type { SecurityAction } from '@/lib/confirmation';
    import { t } from '@/lib/i18n';

    /**
     * After a recovery (ADR-0037): the ways to sign in it switched off, each to allow again or to remove, and what
     * else to look at. Always mounted, so that the outcome of an action has a place for the focus.
     */
    let { recovery = null }: { recovery?: Recovery | null } = $props();

    const locale = $derived(page.props.locale ?? 'en');
    const day = (iso: string): string =>
        new Date(iso).toLocaleDateString(locale, { dateStyle: 'medium' });
    let busy = $state(false);
    let failed = $state('');
    let heading = $state<HTMLHeadingElement>();
    let failedNote = $state<HTMLParagraphElement>();

    function way(method: string, name: string | null): string {
        if (method === 'password') {
            return t('account.recovery.password');
        }
        if (method === 'passkey') {
            return t('account.recovery.passkey', { name: name ?? '' });
        }

        return name ?? t(`identities.method.${method}`);
    }

    const label = (entry: SwitchedOffEntry): string =>
        way(entry.method ?? entry.way, entry.name);

    const address = (entry: SwitchedOffEntry): string =>
        `/account/switched-off/${entry.way}${entry.id === null ? '' : `/${entry.id}`}`;

    // Not state: a button that is disabled while the confirmation is asked cannot get the focus back.
    let asking = false;
    let pressed: HTMLElement | null = null;

    const callbacks = {
        preserveScroll: true,
        onSuccess: () => heading?.focus(),
        onError: (errors: Record<string, string>) =>
            (failed =
                errors.recovery ??
                errors.confirmation ??
                errors.login_method ??
                t('account.recovery.failed')),
        onFinish: async () => {
            busy = false;
            if (failed) {
                // The pressed button was disabled while the request ran, which took its focus.
                await tick();
                // Not from a control the person went to while the request ran.
                if (
                    !document.activeElement ||
                    document.activeElement === document.body
                ) {
                    pressed?.focus();
                }
                failedNote?.scrollIntoView?.({ block: 'nearest' });
            }
        },
    };

    /** After an action that closes what was pressed: the heading of the page. */
    const toPageHeading = {
        ...callbacks,
        onSuccess: () =>
            document.querySelector<HTMLElement>('.tr-page-title')?.focus(),
    };

    async function act(
        action: SecurityAction,
        label: string,
        send: () => void,
    ): Promise<void> {
        if (busy || asking) {
            return;
        }
        asking = true;
        failed = '';
        pressed = document.activeElement as HTMLElement | null;
        const proved = await ensureConfirmed(action, label);
        asking = false;
        if (!proved) {
            return;
        }
        busy = true;
        send();
    }

    const allow = (entry: SwitchedOffEntry) =>
        act('allow_sign_in', t('confirmation.action.allow_sign_in'), () =>
            router.post(address(entry), {}, callbacks),
        );

    const remove = (entry: SwitchedOffEntry) =>
        entry.way === 'passkey'
            ? act(
                  'remove_passkey',
                  t('confirmation.action.remove_passkey', {
                      name: entry.name ?? '',
                  }),
                  () => router.delete(`/user/passkeys/${entry.id}`, callbacks),
              )
            : act('allow_sign_in', t('confirmation.action.allow_sign_in'), () =>
                  router.delete(address(entry), callbacks),
              );

    const reject = () =>
        act('answer_recovery', t('confirmation.action.answer_recovery'), () =>
            router.post('/account/recovery/reject', {}, toPageHeading),
        );

    function reviewed(): void {
        busy = true;
        failed = '';
        router.post('/account/recovery-reviewed', {}, toPageHeading);
    }
</script>

{#if recovery}
    <section aria-labelledby="h-recovery" class="tr-panel">
        <h2
            id="h-recovery"
            bind:this={heading}
            tabindex="-1"
            class="tr-panel-title"
        >
            {t('account.recovery.title')}
        </h2>
        {#if recovery.waiting}
            <p class="tr-note" role="note">
                {t('account.recovery.waiting', {
                    way: way(recovery.waiting.method, recovery.waiting.name),
                })}
            </p>
            {#if recovery.factor}
                <p class="tr-sub" id="h-recovery-reject">
                    {t('account.recovery.reject_hint', {
                        way: way(
                            recovery.waiting.method,
                            recovery.waiting.name,
                        ),
                    })}
                </p>
                <!-- A recovery that was the holder's needs no button: a session that signed in with the new way
                     has settled it before this page is drawn (ADR-0037). -->
                <p class="tr-sub">{t('account.recovery.accept_other_way')}</p>
                <button
                    type="button"
                    class="tr-button tr-button--danger self-start"
                    disabled={busy}
                    aria-describedby="h-recovery-reject"
                    onclick={reject}
                >
                    {t('account.recovery.reject')}
                </button>
            {:else}
                <p class="tr-sub">{t('account.recovery.no_factor')}</p>
            {/if}
        {/if}
        {#if recovery.switched_off.length > 0}
            <p class="tr-sub">{t('account.recovery.lead')}</p>
            <ul class="tr-activity" aria-labelledby="h-recovery">
                {#each
                    recovery.switched_off as entry (`${entry.way}-${entry.id}`)
                }
                    <li class="tr-activity-row">
                        <span class="tr-tag">{label(entry)}</span>
                        <span class="tr-sub">
                            {#if entry.created_at}
                                {t('account.recovery.since', {
                                    date: day(entry.created_at),
                                })}
                            {/if}
                            {#if entry.last_used_at}
                                {t('account.recovery.last_used', {
                                    date: day(entry.last_used_at),
                                })}
                            {/if}
                        </span>
                        <button
                            type="button"
                            class="tr-button"
                            disabled={busy}
                            aria-label={`${t('account.recovery.allow')}: ${label(entry)}`}
                            onclick={() => allow(entry)}
                        >
                            {t('account.recovery.allow')}
                        </button>
                        <button
                            type="button"
                            class="tr-button tr-button--danger"
                            disabled={busy}
                            aria-label={`${t('account.recovery.remove')}: ${label(entry)}`}
                            onclick={() => remove(entry)}
                        >
                            {t('account.recovery.remove')}
                        </button>
                    </li>
                {/each}
            </ul>
            {#if
                recovery.switched_off.some((entry) => entry.way === 'identity')
            }
                <p class="tr-sub">{t('account.recovery.remove_hint')}</p>
            {/if}
        {/if}
        <p class="tr-sub">{t('account.recovery.check')}</p>
        <ul class="tr-activity" aria-label={t('account.recovery.check')}>
            <li class="tr-activity-row">
                <span class="tr-sub">
                    {t('account.recovery.factors', {
                        count: recovery.passkeys,
                    })}
                    {#if recovery.app}
                        {t('account.recovery.app')}
                    {/if}
                </span>
                <a href="#h-passkeys" class="tr-row-link">
                    {t('account.recovery.change_factors')}
                </a>
            </li>
            <li class="tr-activity-row">
                <span class="tr-sub tr-email-address">
                    {recovery.email
                        ? t('account.recovery.email', {
                              address: recovery.email,
                          })
                        : t('account.recovery.no_email')}
                </span>
                <a href="#h-email" class="tr-row-link">
                    {t('account.recovery.change_email')}
                </a>
            </li>
            <li class="tr-activity-row">
                <span class="tr-sub">
                    {recovery.pgp
                        ? t('account.recovery.pgp', {
                              fingerprint: recovery.pgp,
                          })
                        : t('account.recovery.no_pgp')}
                </span>
                <a href="#h-pgp" class="tr-row-link">
                    {t('account.recovery.change_pgp')}
                </a>
            </li>
        </ul>
        {#if failed}
            <p bind:this={failedNote} class="tr-field-error" role="alert">
                {failed}
            </p>
        {/if}
        {#if recovery.switched_off.length === 0 && recovery.waiting === null}
            <button
                type="button"
                class="tr-button tr-button--primary"
                disabled={busy}
                onclick={reviewed}
            >
                {t('account.recovery.reviewed')}
            </button>
        {/if}
    </section>
{/if}
