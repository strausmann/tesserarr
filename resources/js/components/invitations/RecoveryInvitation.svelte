<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Dialog from '@/components/ui/Dialog.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { copyText } from '@/lib/clipboard';
    import { t } from '@/lib/i18n';
    import {
        issueInvitation,
        issueRequest,
        mailNotice,
    } from '@/lib/invitations';
    import type { MailDelivery } from '@/lib/invitations';

    /**
     * The last resort of Spec 9.3 on the user detail: a recovery invitation
     * binds a new sign-in method to this account, which keeps its role,
     * shares and history. Its link is shown once and lasts one day: it opens
     * an existing account (InvitationService::RECOVERY_DEFAULT_HOURS).
     * The link can also be mailed where the account has a confirmed address (`hasAddress`).
     */
    let {
        userId,
        name,
        hasAddress = false,
        openLinks = 0,
        issuedLinks = 0,
        switchedOff = 0,
        confirm = ensureConfirmed,
        copy = copyText,
    }: {
        userId: number;
        name: string;
        hasAddress?: boolean;
        /** Open recovery links of the account: a new one ends them (ADR-0030). */
        openLinks?: number;
        /** Open links the account issued itself: they end when the recovery link is used. */
        issuedLinks?: number;
        /** Ways to sign in the link switches off (ADR-0037). */
        switchedOff?: number;
        confirm?: typeof ensureConfirmed;
        copy?: (text: string) => Promise<void>;
    } = $props();

    let url = $state<string | null>(null);
    // Disabled while the link is made, so the dialog cannot find it by itself.
    let issueButton = $state<HTMLButtonElement | null>(null);
    let error = $state('');
    let sending = $state(false);
    let copied = $state(false);
    // Also send the link to the account's confirmed address (task 10a).
    let send = $state(false);
    let mail = $state<MailDelivery>('none');

    async function issue(): Promise<void> {
        if (
            !(await confirm(
                'recovery_link',
                t('confirmation.action.recovery_link'),
            ))
        ) {
            return;
        }
        sending = true;
        error = '';
        const result = await issueInvitation(
            issueRequest('1', '', userId, { send }),
        );
        sending = false;
        if (result.ok) {
            url = result.url;
            mail = result.mail;
            copied = false;
        } else if (
            result.reason !== 'throttled' &&
            result.reason !== 'refused'
        ) {
            error = t(
                `invitations.error.${result.reason === 'validation' ? 'failed' : result.reason}`,
            );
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

<div class="flex flex-col gap-2">
    <p class="tr-sub">{t('invitations.recovery.lead')}</p>
    <p class="tr-sub">{t('invitations.recovery.lost_factor')}</p>
    {#if openLinks > 0}
        <p class="tr-note" role="note">
            {t('users.links.recovery', { count: openLinks })}
        </p>
    {/if}
    {#if switchedOff > 0}
        <p class="tr-note" role="note">
            {t('invitations.recovery.switched_off', { count: switchedOff })}
        </p>
    {/if}
    {#if issuedLinks > 0}
        <p class="tr-note" role="note">
            {t('users.links.issued', { count: issuedLinks })}
        </p>
    {/if}
    {#if error}
        <p class="tr-error" role="alert">{error}</p>
    {/if}
    {#if hasAddress}
        <label class="tr-check">
            <input type="checkbox" bind:checked={send} />
            <span>{t('invitations.recovery.send')}</span>
        </label>
    {/if}
    <button
        bind:this={issueButton}
        type="button"
        class="tr-button self-start"
        aria-haspopup="dialog"
        disabled={sending}
        onclick={issue}
    >
        {t('invitations.recovery.issue')}
    </button>
</div>

<Dialog
    open={url !== null}
    title={t('invitations.recovery.title', { name })}
    variant="drawer"
    returnFocus={issueButton}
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
        {#if switchedOff > 0}
            <p class="tr-sub">
                {t('invitations.recovery.switched_off', { count: switchedOff })}
            </p>
        {/if}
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
