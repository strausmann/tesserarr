<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { Passkeys, ServerError } from '@laravel/passkeys';
    import Field from '@/components/ui/Field.svelte';
    import { t } from '@/lib/i18n';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The first way to sign in of a redemption (task 11; Invite-Phone.dc.html,
     * steps "Wie willst du dich anmelden?" and "Benutzername wählen"): a
     * passkey (recommended, no password) or a username and password. The
     * invitation is reserved for this session; the passkey is registered
     * through /invite/{id}/passkey, the password sent to /invite/{id}/password.
     * A recovery invitation keeps the account's username.
     */
    let {
        invitation,
        methods,
        needsUsername,
    }: { invitation: number; methods: string[]; needsUsername: boolean } =
        $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );
    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );

    // svelte-ignore state_referenced_locally
    let method = $state(
        methods.includes('passkey') ? 'passkey' : (methods[0] ?? ''),
    );
    let username = $state('');
    let password = $state('');
    let confirmation = $state('');
    let busy = $state(false);
    let problem = $state('');
    // The passkey path answers in JSON, so a taken name reaches the field from here, not from the page errors.
    let usernameProblem = $state('');

    const ready = $derived(
        (!needsUsername || username.trim().length >= 3) &&
            (method === 'passkey' ||
                (password !== '' && password === confirmation)),
    );

    async function submit(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        problem = '';
        usernameProblem = '';
        if (method === 'password') {
            busy = true;
            router.post(
                `/invite/${invitation}/password`,
                {
                    ...(needsUsername ? { username: username.trim() } : {}),
                    password,
                    password_confirmation: confirmation,
                },
                { onFinish: () => (busy = false) },
            );

            return;
        }

        busy = true;
        try {
            const query = needsUsername
                ? `?username=${encodeURIComponent(username.trim())}`
                : '';
            const response = (await Passkeys.register({
                name: t('redeem.passkey_name'),
                routes: {
                    options: `/invite/${invitation}/passkey/options${query}`,
                    submit: `/invite/${invitation}/passkey`,
                },
            })) as unknown as { redirect?: string };
            router.visit(response.redirect ?? '/');
        } catch (error) {
            if (
                needsUsername &&
                error instanceof ServerError &&
                error.status === 422 &&
                error.message === t('invitations.redeem.username_taken')
            ) {
                usernameProblem = error.message;
            } else {
                problem = explainPasskeyError(error, rpId).message;
            }
            busy = false;
        }
    }
</script>

<form class="flex flex-col gap-4" onsubmit={submit} novalidate>
    <h2 id="h-way" class="tr-redeem-title">
        {t('invitations.redeem.method_title')}
    </h2>
    <p class="tr-sub">{t('invitations.redeem.method_lead')}</p>
    <div role="radiogroup" aria-labelledby="h-way" class="flex flex-col gap-2">
        {#each methods as option (option)}
            <button
                type="button"
                role="radio"
                aria-checked={method === option}
                class="tr-card-choice"
                onclick={() => (method = option)}
            >
                <span class="font-bold">{t(`redeem.method.${option}`)}</span>
                <span class="tr-sub">{t(`redeem.method.${option}_hint`)}</span>
            </button>
        {/each}
    </div>

    {#if needsUsername}
        <Field
            purpose="username"
            label={t('redeem.username')}
            bind:value={username}
            required
            hint={t('redeem.username_hint')}
            error={errors.username ?? (usernameProblem || null)}
        />
    {/if}
    {#if method === 'password'}
        <Field
            purpose="new-password"
            label={t('redeem.password')}
            bind:value={password}
            required
            error={errors.password ?? null}
        />
        <Field
            purpose="new-password"
            label={t('redeem.password_again')}
            bind:value={confirmation}
            required
        />
    {/if}

    {#if problem || errors.credential}
        <p class="tr-error" role="alert">{problem || errors.credential}</p>
    {/if}

    <button
        type="submit"
        class="tr-button tr-button--primary tr-redeem-next"
        disabled={busy || !ready}
    >
        {method === 'passkey'
            ? t('redeem.create_passkey')
            : t('redeem.create_account')}
    </button>
</form>
