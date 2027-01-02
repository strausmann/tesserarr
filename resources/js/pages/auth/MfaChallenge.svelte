<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'mfa.challenge.title',
        description: 'mfa.challenge.lead',
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { isCode } from '@/lib/confirmation';
    import { focusFirstInvalid } from '@/lib/fields';
    import { t } from '@/lib/i18n';
    import { challengeWithPasskey, isRecoveryCode } from '@/lib/mfa';
    import type { MfaWay } from '@/lib/mfa';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The second factor of a sign-in (task 12, Spec 9.3). Two places use it:
     * - `sign_in`: the TOTP challenge of the password sign-in (the account
     *   is not signed in yet; Fortify's two-factor-challenge, answered by
     *   App\Http\Controllers\Auth\TwoFactorChallengeController);
     * - `session`: a signed-in account that needs a second factor and has
     *   not proved it in this session (EnsureMfaSatisfied): a passkey first,
     *   then the code of the app.
     * A recovery code stands in for the factor in both, once per code.
     */
    let {
        mode = 'sign_in',
        ways = ['totp', 'recovery'],
    }: { mode?: 'sign_in' | 'session'; ways?: MfaWay[] } = $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );
    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );
    const target = (way: 'totp' | 'recovery') =>
        mode === 'sign_in' ? '/two-factor-challenge' : `/mfa/challenge/${way}`;

    // Derived, not reset by an effect: a refused code brings the page again with new props, and the chosen way has to
    // stay, or its field and the message at it are gone. The default (the passkey first when the account has one, else
    // the app, else a code) holds until a way is chosen, and again when the chosen one is no longer offered.
    let chosen = $state<MfaWay | null>(null);
    const way = $derived<MfaWay>(
        chosen !== null && ways.includes(chosen)
            ? chosen
            : ways.includes('passkey')
              ? 'passkey'
              : ways.includes('totp')
                ? 'totp'
                : 'recovery',
    );
    let code = $state('');
    let recovery = $state('');
    let busy = $state(false);
    let problem = $state('');

    async function withPasskey(): Promise<void> {
        busy = true;
        problem = '';
        try {
            router.visit(await challengeWithPasskey());
        } catch (error) {
            problem = explainPasskeyError(error, rpId).message;
        } finally {
            busy = false;
        }
    }

    // After a refusal the focus belongs in the field that carries the message: it is read out with the field, as its
    // description. No live region beside that, or it is read twice.
    async function showRefusal(form: HTMLFormElement): Promise<void> {
        await tick();
        // Sent with Enter, the focus is in the field already: a screen reader reads the description only on arrival.
        const held = document.activeElement;
        if (held instanceof HTMLInputElement && form.contains(held)) {
            held.blur();
        }
        focusFirstInvalid(form);
    }

    function submit(event: SubmitEvent, kind: 'totp' | 'recovery'): void {
        event.preventDefault();
        const form = event.currentTarget as HTMLFormElement;
        problem = '';
        busy = true;
        const data =
            kind === 'totp'
                ? { code: code.replace(/\s+/g, '') }
                : { recovery_code: recovery.trim() };
        router.post(target(kind), data, {
            onError: () => void showRefusal(form),
            onFinish: () => {
                busy = false;
                code = '';
            },
        });
    }
</script>

<AppHead title={t('mfa.challenge.title')} />

<div class="flex flex-col gap-5" aria-busy={busy}>
    {#if way === 'passkey'}
        <button
            type="button"
            class="tr-button tr-button--primary"
            disabled={busy}
            onclick={withPasskey}
        >
            {t('mfa.challenge.with_passkey')}
        </button>
    {:else if way === 'totp'}
        <form
            class="flex flex-col gap-4"
            onsubmit={(event) => submit(event, 'totp')}
        >
            <Field
                purpose="one-time-code"
                label={t('confirmation.code')}
                bind:value={code}
                required
                placeholder={t('confirmation.code_placeholder')}
                error={errors.code}
            />
            <button
                type="submit"
                class="tr-button tr-button--primary"
                disabled={busy || !isCode(code)}
            >
                {t('mfa.challenge.continue')}
            </button>
        </form>
    {:else}
        <form
            class="flex flex-col gap-4"
            onsubmit={(event) => submit(event, 'recovery')}
        >
            <Field
                purpose="identifier"
                label={t('mfa.challenge.recovery_code')}
                bind:value={recovery}
                required
                placeholder="abcde-fghjk"
                hint={t('mfa.challenge.recovery_hint')}
                error={errors.recovery_code}
            />
            <button
                type="submit"
                class="tr-button tr-button--primary"
                disabled={busy || !isRecoveryCode(recovery)}
            >
                {t('mfa.challenge.continue')}
            </button>
        </form>
    {/if}

    {#if problem}
        <p class="tr-error" role="alert">{problem}</p>
    {/if}

    <div class="flex flex-col gap-2">
        {#if way !== 'passkey' && ways.includes('passkey')}
            <button
                type="button"
                class="tr-button"
                onclick={() => ((chosen = 'passkey'), (problem = ''))}
            >
                {t('mfa.challenge.use_passkey')}
            </button>
        {/if}
        {#if way !== 'totp' && ways.includes('totp')}
            <button
                type="button"
                class="tr-button"
                onclick={() => ((chosen = 'totp'), (problem = ''))}
            >
                {t('mfa.challenge.use_code')}
            </button>
        {/if}
        {#if way !== 'recovery' && ways.includes('recovery')}
            <button
                type="button"
                class="tr-button"
                onclick={() => ((chosen = 'recovery'), (problem = ''))}
            >
                {t('mfa.challenge.use_recovery')}
            </button>
        {/if}
        {#if mode === 'session'}
            <button
                type="button"
                class="tr-button"
                onclick={() => router.post('/logout')}
            >
                {t('mfa.sign_out')}
            </button>
        {/if}
    </div>
</div>
