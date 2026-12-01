<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page } from '@inertiajs/svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { confirmationKinds, confirmWithCode, confirmWithPasskey, confirmWithPassword, isCode } from '@/lib/confirmation';
    import type { ProofKind } from '@/lib/confirmation';
    import { currentConfirmation, settleConfirmation } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The dialog "Bestätigen" of Account.dc.html (task 11): one fresh second
     * factor for exactly one security change. "Mit Passkey bestätigen" is
     * the main way, "Code aus der Authenticator-App" the second; the password
     * only for an account without either, and only to set up its first
     * second factor. Mounted once per page; lib/confirmation.svelte.ts opens it.
     */
    const pending = $derived(currentConfirmation());
    const rpId = $derived((page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '');

    let kinds = $state<ProofKind[]>([]);
    let way = $state<ProofKind | null>(null);
    let loading = $state(false);
    let busy = $state(false);
    let error = $state('');
    let code = $state('');
    let password = $state('');
    let open = $state(false);

    $effect(() => {
        const current = pending;
        if (current === null) {
            open = false;

            return;
        }
        open = true;
        loading = true;
        error = '';
        code = '';
        password = '';
        void confirmationKinds(current.action).then((found) => {
            kinds = found;
            way = found[0] ?? null;
            loading = false;
        });
    });

    function cancel(): void {
        settleConfirmation(false);
    }

    async function withPasskey(): Promise<void> {
        if (pending === null) {
            return;
        }
        busy = true;
        error = '';
        try {
            await confirmWithPasskey(pending.action);
            settleConfirmation(true);
        } catch (problem) {
            error = explainPasskeyError(problem, rpId).message;
        } finally {
            busy = false;
        }
    }

    async function withSecret(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        if (pending === null) {
            return;
        }
        busy = true;
        error = '';
        const result = way === 'totp' ? await confirmWithCode(pending.action, code) : await confirmWithPassword(pending.action, password);
        busy = false;
        if (result.ok) {
            settleConfirmation(true);
        } else {
            error = result.message || t('confirmation.failed');
        }
    }
</script>

<Dialog bind:open title={t('confirmation.title')} onclose={cancel}>
    <div class="flex flex-col gap-4" aria-busy={loading || busy}>
        {#if pending}
            <p>{pending.label}</p>
        {/if}

        {#if loading}
            <p role="status">{t('confirmation.loading')}</p>
        {:else if kinds.length === 0}
            <p role="alert">{t('confirmation.none')}</p>
        {:else if way === 'passkey'}
            <button type="button" class="tr-button tr-button--primary tr-confirm-main" disabled={busy} onclick={withPasskey}>
                {t('confirmation.with_passkey')}
            </button>
            {#if kinds.includes('totp')}
                <button type="button" class="tr-button" onclick={() => ((way = 'totp'), (error = ''))}>
                    {t('confirmation.use_code')}
                </button>
            {/if}
            <p class="tr-sub">{t('confirmation.once')}</p>
        {:else if way === 'totp'}
            <form class="flex flex-col gap-4" onsubmit={withSecret}>
                <Field purpose="one-time-code" label={t('confirmation.code')} bind:value={code} required placeholder={t('confirmation.code_placeholder')} />
                <button type="submit" class="tr-button tr-button--primary tr-confirm-main" disabled={busy || !isCode(code)}>
                    {t('confirmation.confirm')}
                </button>
            </form>
            {#if kinds.includes('passkey')}
                <button type="button" class="tr-button" onclick={() => ((way = 'passkey'), (error = ''))}>
                    {t('confirmation.use_passkey')}
                </button>
            {/if}
            <p class="tr-sub">{t('confirmation.once')}</p>
        {:else}
            <form class="flex flex-col gap-4" onsubmit={withSecret}>
                <Field purpose="password" label={t('confirmation.password')} bind:value={password} required />
                <p class="tr-sub">{t('confirmation.password_only_first')}</p>
                <button type="submit" class="tr-button tr-button--primary tr-confirm-main" disabled={busy || password === ''}>
                    {t('confirmation.with_password')}
                </button>
            </form>
        {/if}

        {#if error}
            <p class="tr-error" role="alert">{error}</p>
        {/if}

        <button type="button" class="tr-button" onclick={cancel}>{t('confirmation.cancel')}</button>
    </div>
</Dialog>
