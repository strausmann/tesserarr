<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page } from '@inertiajs/svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import {
        confirmWithCode,
        confirmWithPasskey,
        confirmWithPassword,
        confirmWithUpstream,
        isCode,
    } from '@/lib/confirmation';
    import type {
        ConfirmResult,
        ProofKind,
        SecurityAction,
    } from '@/lib/confirmation';
    import {
        currentConfirmation,
        settleConfirmation,
    } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import { showRefusal } from '@/lib/refusals';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The dialog "Bestätigen" of Account.dc.html (task 11): one fresh second
     * factor for exactly one security change. "Mit Passkey bestätigen" is
     * the main way, "Code aus der Authenticator-App" the second; the password
     * only for an account without either, and only to set up its first
     * second factor; for such an account without a password, the fresh OIDC
     * sign-in of this session, once (task 13). Mounted once per page;
     * lib/confirmation.svelte.ts opens it.
     */
    const pending = $derived(currentConfirmation());
    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );

    let kinds = $state<ProofKind[]>([]);
    let way = $state<ProofKind | null>(null);
    let loading = $state(false);
    let busy = $state(false);
    let error = $state('');
    let refusedField = $state(false);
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
        error = '';
        code = '';
        password = '';
        kinds = current.kinds;
        way = current.kinds[0] ?? null;
        loading = false;
        busy = false;
    });

    function cancel(): void {
        settleConfirmation(false);
    }

    async function withPasskey(): Promise<void> {
        await send(async (action) => {
            try {
                await confirmWithPasskey(action);
            } catch (problem) {
                return {
                    ok: false,
                    field: '',
                    message: explainPasskeyError(problem, rpId).message,
                };
            }

            return { ok: true };
        });
    }

    async function withUpstream(): Promise<void> {
        await send(confirmWithUpstream);
    }

    const typed = $derived(way !== 'passkey' && way !== 'upstream_bootstrap');

    async function withSecret(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        const form = event.currentTarget as HTMLFormElement;
        await send(
            (action) =>
                way === 'totp'
                    ? confirmWithCode(action, code)
                    : confirmWithPassword(action, password),
            form,
        );
    }

    /**
     * Sends one proof; a request that gets no answer (offline, a restart) leaves the dialog usable and says so.
     * "Cancel" does not stop a request on its way: its answer counts only for the confirmation it was sent for, never
     * for one opened after it.
     */
    async function send(
        request: (action: SecurityAction) => Promise<ConfirmResult>,
        form: HTMLFormElement | null = null,
    ): Promise<void> {
        const asked = pending;
        if (asked === null) {
            return;
        }
        busy = true;
        error = '';
        refusedField = false;
        let result: ConfirmResult;
        try {
            result = await request(asked.action);
        } catch {
            result = { ok: false, field: '', message: '' };
        }
        if (currentConfirmation() !== asked) {
            return;
        }
        busy = false;
        if (result.ok) {
            settleConfirmation(true);
        } else {
            error = result.message || t('confirmation.failed');
            refusedField = result.field !== '';
            // A refused code or password is said at its field, which gets the focus; anything else, a line of its own
            // (lib/refusals.ts). Called before that line is drawn: what stands already counts as read out, and the
            // shared place would say it a second time.
            if (form) {
                void showRefusal({ code: error }, form);
            }
        }
    }
</script>

<Dialog bind:open title={t('confirmation.title')} onclose={cancel}>
    <div
        class="flex flex-col gap-4"
        aria-busy={loading || busy}
        data-confirming
    >
        {#if pending}
            <p>{pending.label}</p>
        {/if}

        {#if loading}
            <p role="status">{t('confirmation.loading')}</p>
        {:else if kinds.length === 0}
            <p role="alert">{t('confirmation.none')}</p>
        {:else if way === 'passkey'}
            <button
                type="button"
                class="tr-button tr-button--primary tr-confirm-main"
                disabled={busy}
                onclick={withPasskey}
            >
                {t('confirmation.with_passkey')}
            </button>
            {#if kinds.includes('totp')}
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => ((way = 'totp'), (error = ''))}
                >
                    {t('confirmation.use_code')}
                </button>
            {/if}
            <p class="tr-sub">{t('confirmation.once')}</p>
        {:else if way === 'totp'}
            <form class="flex flex-col gap-4" onsubmit={withSecret}>
                <Field
                    purpose="one-time-code"
                    label={t('confirmation.code')}
                    bind:value={code}
                    error={refusedField ? error || null : null}
                    required
                    placeholder={t('confirmation.code_placeholder')}
                />
                <button
                    type="submit"
                    class="tr-button tr-button--primary tr-confirm-main"
                    disabled={busy || !isCode(code)}
                >
                    {t('confirmation.confirm')}
                </button>
            </form>
            {#if kinds.includes('passkey')}
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => ((way = 'passkey'), (error = ''))}
                >
                    {t('confirmation.use_passkey')}
                </button>
            {/if}
            <p class="tr-sub">{t('confirmation.once')}</p>
        {:else if way === 'upstream_bootstrap'}
            <p class="tr-sub">{t('confirmation.upstream_only_first')}</p>
            <button
                type="button"
                class="tr-button tr-button--primary tr-confirm-main"
                disabled={busy}
                onclick={withUpstream}
            >
                {t('confirmation.with_upstream')}
            </button>
        {:else}
            <form class="flex flex-col gap-4" onsubmit={withSecret}>
                <Field
                    purpose="password"
                    label={t('confirmation.password')}
                    bind:value={password}
                    error={refusedField ? error || null : null}
                    required
                />
                <p class="tr-sub">
                    {pending?.action === 'allow_sign_in'
                        ? t('confirmation.password_allow')
                        : t('confirmation.password_only_first')}
                </p>
                <button
                    type="submit"
                    class="tr-button tr-button--primary tr-confirm-main"
                    disabled={busy || password === ''}
                >
                    {t('confirmation.with_password')}
                </button>
            </form>
        {/if}

        {#if error && !(typed && refusedField)}
            <p class="tr-error" role="alert">{error}</p>
        {/if}

        <button type="button" class="tr-button" onclick={cancel}>
            {t('confirmation.cancel')}
        </button>
    </div>
</Dialog>
