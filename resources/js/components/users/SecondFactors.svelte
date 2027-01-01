<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Dialog from '@/components/ui/Dialog.svelte';
    import { mailNotice } from '@/lib/invitations';
    import type { MailDelivery } from '@/lib/invitations';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { copyText } from '@/lib/clipboard';
    import { locale, t } from '@/lib/i18n';
    import { resetFactor } from '@/lib/mfa';
    import type { ResetFactor } from '@/lib/mfa';

    /**
     * "Zweiter Faktor (MFA)" of the user detail (User-Detail.dc.html; task
     * 12, Spec 9.3): what the account has, whether it needs one, how many
     * recovery codes are left (never a code). The last resort for a lost
     * device: remove a factor together with a recovery invitation, never
     * one without the other; the link is shown once.
     */
    export type Mfa = {
        required: boolean;
        everybody: boolean;
        totp_at: string | null;
        passkeys: {
            id: number;
            name: string;
            created_at: string | null;
            /** Switched off as a way to sign in (ADR-0037); it still counts as a second factor. */
            off?: boolean;
        }[];
        recovery: { remaining: number; exists: boolean; total: number };
        /** A recovery waits for the second factor (ADR-0037). */
        waiting?: boolean;
    };

    let {
        userId,
        name,
        mfa,
        canReset,
        blocked = null,
        openLinks = 0,
        issuedLinks = 0,
        rejectedAt = null,
        confirm = ensureConfirmed,
        copy = copyText,
        onreset,
    }: {
        userId: number;
        name: string;
        mfa: Mfa;
        canReset: boolean;
        /** Why the factor cannot be removed, where it cannot. */
        blocked?: string | null;
        /** Open recovery links of the account: the new one ends them (ADR-0030). */
        openLinks?: number;
        /** Open links the account issued itself: they end when the recovery link is used. */
        issuedLinks?: number;
        /** When "that was not me" last threw a recovery away (ADR-0037). */
        rejectedAt?: string | null;
        confirm?: typeof ensureConfirmed;
        copy?: (text: string) => Promise<void>;
        onreset?: () => void;
    } = $props();

    const when = (iso: string | null) =>
        iso === null
            ? ''
            : new Date(iso).toLocaleDateString(locale(), {
                  dateStyle: 'medium',
              });
    const by = $derived(
        mfa.totp_at !== null && mfa.passkeys.length > 0
            ? 'both'
            : mfa.totp_at !== null
              ? 'totp'
              : mfa.passkeys.length > 0
                ? 'passkey'
                : 'none',
    );
    const hasFactor = $derived(by !== 'none');

    let askOpen = $state(false);
    // Where the focus goes after the link dialog; with the last factor gone, so is the button.
    let resetButton = $state<HTMLButtonElement | null>(null);
    let heading = $state<HTMLHeadingElement | null>(null);
    let choice = $state('');
    let send = $state(false);
    let busy = $state(false);
    let error = $state('');
    let url = $state<string | null>(null);
    let mail = $state<MailDelivery>('none');
    let copied = $state(false);

    function ask(): void {
        choice =
            mfa.totp_at !== null
                ? 'totp'
                : mfa.passkeys.length > 0
                  ? `passkey:${mfa.passkeys[0].id}`
                  : '';
        error = '';
        send = false;
        askOpen = true;
    }

    function what(value: string): ResetFactor {
        if (value === 'totp' || value === 'all') {
            return { factor: value };
        }

        return {
            factor: 'passkey',
            passkey: Number(value.slice('passkey:'.length)),
        };
    }

    async function reset(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        // The question steps aside for the confirmation and comes back when that is cancelled.
        askOpen = false;
        if (
            !(await confirm(
                'reset_factors',
                t('confirmation.action.reset_factors'),
            ))
        ) {
            askOpen = true;

            return;
        }
        busy = true;
        error = '';
        const result = await resetFactor(userId, what(choice), send);
        busy = false;
        if (result.ok) {
            askOpen = false;
            url = result.url;
            mail = result.mail as MailDelivery;
            copied = false;
            onreset?.();
        } else {
            askOpen = true;
            error =
                result.reason === 'throttled'
                    ? (result.message ?? '')
                    : t(`users.mfa.reset_error.${result.reason}`);
        }
    }

    async function copyLink(): Promise<void> {
        if (url !== null) {
            try {
                await copy(url);
                copied = true;
            } catch {
                copied = false;
            }
        }
    }
</script>

<section aria-labelledby="h-mfa" class="tr-panel">
    <h2 bind:this={heading} id="h-mfa" class="tr-panel-title" tabindex="-1">
        {t('users.mfa.title')}
    </h2>
    <dl class="tr-email-state">
        <div>
            <dt class="tr-sub">{t('users.mfa.by')}</dt>
            <dd>{t(`users.mfa.by_${by}`)}</dd>
        </div>
        <div>
            <dt class="tr-sub">{t('users.mfa.required')}</dt>
            <dd>
                {t(
                    mfa.required
                        ? mfa.everybody
                            ? 'users.mfa.required_everybody'
                            : 'users.mfa.required_role'
                        : 'users.mfa.not_required',
                )}
            </dd>
        </div>
        <div>
            <dt class="tr-sub">{t('account.totp.title')}</dt>
            <dd>
                {mfa.totp_at !== null
                    ? t('account.totp.since', { date: when(mfa.totp_at) })
                    : t('users.mfa.not_set_up')}
            </dd>
        </div>
        <div>
            <dt class="tr-sub">{t('account.passkeys.title')}</dt>
            <dd class="tr-break">
                {mfa.passkeys.length > 0
                    ? mfa.passkeys.map((p) => p.name).join(', ')
                    : t('users.mfa.not_set_up')}
            </dd>
        </div>
        <div>
            <dt class="tr-sub">{t('account.codes.title')}</dt>
            <dd>
                {mfa.recovery.exists
                    ? t('users.mfa.codes_left', {
                          left: mfa.recovery.remaining,
                          total: mfa.recovery.total,
                      })
                    : t('users.mfa.no_codes')}
            </dd>
        </div>
    </dl>
    {#if rejectedAt && hasFactor}
        <p class="tr-note" role="note">
            {t('users.mfa.recovery_rejected', { date: when(rejectedAt) })}
        </p>
    {/if}
    {#if canReset && hasFactor}
        <p class="tr-sub">{t('users.mfa.reset_lead', { name })}</p>
        <button
            bind:this={resetButton}
            type="button"
            class="tr-button tr-button--danger self-start"
            aria-haspopup="dialog"
            onclick={ask}
        >
            {t('users.mfa.reset')}
        </button>
    {:else if blocked && hasFactor}
        <p class="tr-note" role="note">{blocked}</p>
    {/if}
</section>

<Dialog bind:open={askOpen} title={t('users.mfa.reset_title', { name })}>
    <form class="flex flex-col gap-4" onsubmit={reset}>
        <fieldset class="flex flex-col gap-2">
            <legend class="tr-field-label">{t('users.mfa.which')}</legend>
            {#if mfa.totp_at !== null}
                <label class="tr-check">
                    <input type="radio" bind:group={choice} value="totp" />
                    <span>{t('account.totp.title')}</span>
                </label>
            {/if}
            {#each mfa.passkeys as passkey (passkey.id)}
                <label class="tr-check">
                    <input
                        type="radio"
                        bind:group={choice}
                        value={`passkey:${passkey.id}`}
                    />
                    <span class="tr-break">
                        {t('users.mfa.passkey', { name: passkey.name })}
                    </span>
                </label>
            {/each}
            <label class="tr-check">
                <input type="radio" bind:group={choice} value="all" />
                <span>{t('users.mfa.all')}</span>
            </label>
        </fieldset>
        <p class="tr-sub">{t('users.mfa.reset_effect', { name })}</p>
        {#if mfa.waiting}
            <p class="tr-note" role="note">{t('users.mfa.waiting')}</p>
        {/if}
        {#if openLinks > 0}
            <p class="tr-note" role="note">
                {t('users.links.recovery', { count: openLinks })}
            </p>
        {/if}
        {#if issuedLinks > 0}
            <p class="tr-note" role="note">
                {t('users.links.issued', { count: issuedLinks })}
            </p>
        {/if}
        <label class="tr-check">
            <input type="checkbox" bind:checked={send} />
            <span>{t('invitations.recovery.send')}</span>
        </label>
        {#if error}
            <p class="tr-error" role="alert">{error}</p>
        {/if}
        <button
            type="submit"
            class="tr-button tr-button--danger"
            disabled={busy || choice === ''}
        >
            {t('users.mfa.reset_confirm')}
        </button>
        <button
            type="button"
            class="tr-button"
            onclick={() => (askOpen = false)}
        >
            {t('confirmation.cancel')}
        </button>
    </form>
</Dialog>

<Dialog
    open={url !== null}
    title={t('invitations.recovery.title', { name })}
    variant="drawer"
    returnFocus={resetButton ?? heading}
    onclose={() => (url = null)}
>
    {#if url}
        <div class="tr-invite-link">
            <code class="tr-code" aria-label={t('invitations.link')}>
                {url}
            </code>
            <button type="button" class="tr-button" onclick={copyLink}>
                {copied ? t('invitations.copied') : t('invitations.copy')}
            </button>
        </div>
        <p role="status">{t('invitations.recovery.once')}</p>
        {#if mailNotice(mail)}
            <p
                class={
                    mail === 'encrypted' || mail === 'plain'
                        ? 'tr-sub'
                        : 'tr-field-error'
                }
                role="status"
            >
                {t(mailNotice(mail) ?? '')}
            </p>
        {/if}
    {/if}
    {#snippet footer()}
        <button
            type="button"
            class="tr-button tr-button--primary"
            onclick={() => (url = null)}
        >
            {t('invitations.done.close')}
        </button>
    {/snippet}
</Dialog>
