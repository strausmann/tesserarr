<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { isCode } from '@/lib/confirmation';
    import { copyText } from '@/lib/clipboard';
    import { t } from '@/lib/i18n';
    import { showRefusal } from '@/lib/refusals';
    import { confirmTotp, startTotp, totpSetup } from '@/lib/mfa';
    import type { TotpSetup } from '@/lib/mfa';

    /**
     * Setting up the authenticator app (task 12, Account.dc.html "Neu
     * einrichten"): a new secret, its QR code and key, then the first code of
     * the app. The secret counts only once that code is confirmed. The caller
     * asks for the fresh second factor first (ensureConfirmed('setup_totp'))
     * and opens this dialog; `replace` sets the app up anew.
     */
    let {
        open = $bindable(false),
        replace = false,
        ondone,
        copy = copyText,
    }: {
        open?: boolean;
        replace?: boolean;
        ondone: () => void;
        copy?: (text: string) => Promise<void>;
    } = $props();

    let setup = $state<TotpSetup | null>(null);
    let loading = $state(false);
    let busy = $state(false);
    let error = $state('');
    /** A refused code, said at its field; `error` is for the steps before the field is there. */
    let codeError = $state('');
    let code = $state('');
    let copied = $state(false);
    let started = $state(false);

    // The code field sits below the QR code. When the keyboard covers the page
    // (iOS: only the visual viewport shrinks, the dialog follows --vvh), the
    // field is brought back into the dialog's visible part, nearest first.
    let codeInput = $state<HTMLInputElement | null>(null);
    $effect(() => {
        const view = window.visualViewport;
        const field = codeInput;
        if (!view || !field) {
            return;
        }
        const keep = () => {
            if (document.activeElement === field) {
                field.scrollIntoView({ block: 'nearest' });
            }
        };
        view.addEventListener('resize', keep);

        return () => view.removeEventListener('resize', keep);
    });

    const qr = $derived(
        setup === null
            ? ''
            : `data:image/svg+xml;utf8,${encodeURIComponent(setup.qr)}`,
    );

    $effect(() => {
        if (open && !started) {
            started = true;
            void begin();
        }
        if (!open) {
            started = false;
            setup = null;
            code = '';
            error = '';
            codeError = '';
            copied = false;
        }
    });

    async function begin(): Promise<void> {
        loading = true;
        error = '';
        const result = await startTotp(replace);
        const made = result.ok ? await totpSetup() : null;
        loading = false;
        if (made !== null && 'throttled' in made) {
            setup = null;
            error = made.throttled;

            return;
        }
        setup = made;
        if (setup === null) {
            // A refusal of the first step (the rate limit included) says why; only a missing answer is a fault.
            error =
                !result.ok && result.message !== ''
                    ? result.message
                    : t('account.totp.setup_failed');
        }
    }

    async function copyKey(): Promise<void> {
        if (setup !== null) {
            try {
                await copy(setup.key);
                copied = true;
            } catch {
                copied = false;
            }
        }
    }

    async function submit(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        const form = event.currentTarget as HTMLFormElement;
        busy = true;
        error = '';
        codeError = '';
        const result = await confirmTotp(code);
        busy = false;
        if (result.ok) {
            open = false;
            ondone();
        } else {
            const message = result.message || t('account.totp.code_failed');
            if (result.field !== '') {
                codeError = message;
                code = '';
            } else {
                // Never judged (network, rate limit, fault of the server): the code stays, its field is not marked.
                error = message;
            }
            void showRefusal({ code: message }, form);
        }
    }
</script>

<Dialog
    bind:open
    title={t(
        replace ? 'account.totp.replace_title' : 'account.totp.setup_title',
    )}
>
    <div class="flex flex-col gap-4" aria-busy={loading || busy}>
        {#if loading}
            <p role="status">{t('account.totp.loading')}</p>
        {:else if setup}
            <ol class="tr-steps">
                <li>{t('account.totp.step_scan')}</li>
                <li>{t('account.totp.step_code')}</li>
            </ol>
            <img
                class="tr-totp-qr"
                src={qr}
                alt={t('account.totp.qr_alt')}
                width="192"
                height="192"
            />
            <div class="flex flex-col gap-1">
                <span class="tr-sub" id="totp-key-label">
                    {t('account.totp.key')}
                </span>
                <div class="tr-invite-link">
                    <code class="tr-code" aria-labelledby="totp-key-label">
                        {setup.key}
                    </code>
                    <button type="button" class="tr-button" onclick={copyKey}>
                        {copied
                            ? t('account.totp.copied')
                            : t('account.totp.copy')}
                    </button>
                </div>
            </div>
            <form
                id="totp-setup-form"
                class="flex flex-col gap-4"
                onsubmit={submit}
            >
                <Field
                    purpose="one-time-code"
                    label={t('confirmation.code')}
                    bind:value={code}
                    error={codeError || null}
                    bind:input={codeInput}
                    required
                    placeholder={t('confirmation.code_placeholder')}
                />
            </form>
            {#if replace}
                <p class="tr-sub">{t('account.totp.replace_note')}</p>
            {/if}
        {/if}
        {#if error}
            <p class="tr-error" role="alert">{error}</p>
        {/if}
    </div>
    {#snippet footer()}
        <!-- In the footer, so it stays in sight above the on-screen keyboard (keyboard.spec.ts). -->
        {#if setup}
            <button
                type="submit"
                form="totp-setup-form"
                class="tr-button tr-button--primary"
                disabled={busy || !isCode(code)}
            >
                {t('account.totp.confirm')}
            </button>
        {/if}
    {/snippet}
</Dialog>
