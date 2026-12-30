<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'mfa.enroll.title',
        description: 'mfa.enroll.lead',
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { Passkeys } from '@laravel/passkeys';
    import ConfirmDialog from '@/components/account/ConfirmDialog.svelte';
    import TotpSetup from '@/components/account/TotpSetup.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The door for an account that needs a second factor and has none yet
     * (task 12, EnsureMfaSatisfied): a passkey (also a way to sign in) or
     * the authenticator app. The password confirms setting up this first
     * factor (and nothing else); an account without a password confirms it
     * with a fresh OIDC sign-in of this session, once (task 13). A portal
     * sign-in behind a proxy cannot confirm it (task 15): the page says to ask
     * for a recovery invitation and redeem it with a passkey. Once it is
     * set up, the session has it, and the new recovery codes are shown once.
     */
    let {
        reason = 'administrative',
        has_password: hasPassword = true,
        can_confirm: canConfirm = true,
        signed_in_via: signedInVia = null,
    }: {
        reason?: 'administrative' | 'everybody';
        has_password?: boolean;
        can_confirm?: boolean;
        signed_in_via?: string | null;
    } = $props();

    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );

    let busy = $state(false);
    let problem = $state('');
    let totpOpen = $state(false);

    const done = () => router.visit('/account/recovery-codes');

    async function passkey(): Promise<void> {
        problem = '';
        if (
            !(await ensureConfirmed(
                'add_passkey',
                t('confirmation.action.add_passkey'),
            ))
        ) {
            return;
        }
        busy = true;
        try {
            await Passkeys.register({ name: t('redeem.passkey_name') });
            done();
        } catch (error) {
            problem = explainPasskeyError(error, rpId).message;
        } finally {
            busy = false;
        }
    }

    async function app(): Promise<void> {
        problem = '';
        if (
            await ensureConfirmed(
                'setup_totp',
                t('confirmation.action.setup_totp'),
            )
        ) {
            totpOpen = true;
        }
    }
</script>

<AppHead title={t('mfa.enroll.title')} />

<div class="flex flex-col gap-5" aria-busy={busy}>
    <p>
        {t(
            reason === 'everybody'
                ? 'mfa.enroll.everybody'
                : 'mfa.enroll.administrative',
        )}
    </p>
    {#if !canConfirm}
        <p class="tr-error" role="alert">
            {t(
                hasPassword
                    ? 'confirmation.none'
                    : signedInVia === 'header'
                      ? 'mfa.enroll.no_bootstrap_header'
                      : 'mfa.enroll.no_password',
            )}
        </p>
    {:else if !hasPassword}
        <p class="tr-sub">{t('mfa.enroll.upstream')}</p>
    {/if}
    <section aria-labelledby="h-enroll-passkey" class="flex flex-col gap-2">
        <h2 id="h-enroll-passkey" class="font-bold">
            {t('account.passkeys.title')}
        </h2>
        <p class="tr-sub">{t('mfa.enroll.passkey_text')}</p>
        <button
            type="button"
            class="tr-button tr-button--primary"
            disabled={busy || !canConfirm}
            onclick={passkey}
        >
            {t('account.passkeys.add')}
        </button>
    </section>
    <section aria-labelledby="h-enroll-totp" class="flex flex-col gap-2">
        <h2 id="h-enroll-totp" class="font-bold">{t('account.totp.title')}</h2>
        <p class="tr-sub">{t('mfa.enroll.totp_text')}</p>
        <button
            type="button"
            class="tr-button"
            aria-haspopup="dialog"
            disabled={busy || !canConfirm}
            onclick={app}
        >
            {t('account.totp.setup')}
        </button>
    </section>
    {#if problem}
        <p class="tr-error" role="alert">{problem}</p>
    {/if}
    <button
        type="button"
        class="tr-button"
        onclick={() => router.post('/logout')}
    >
        {t('mfa.sign_out')}
    </button>
</div>

<TotpSetup bind:open={totpOpen} ondone={done} />
<ConfirmDialog />
