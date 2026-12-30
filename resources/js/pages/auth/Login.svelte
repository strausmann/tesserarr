<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'login.title',
        description: 'login.lead',
    };
</script>

<script lang="ts">
    import { Form, page, router } from '@inertiajs/svelte';
    import { Passkeys } from '@laravel/passkeys';
    import AppHead from '@/components/AppHead.svelte';
    import OidcButtons from '@/components/OidcButtons.svelte';
    import HeaderButton from '@/components/HeaderButton.svelte';
    import PlexButton from '@/components/PlexButton.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { locale, t } from '@/lib/i18n';
    import type { OidcButton } from '@/lib/oidc';
    import { explainPasskeyError } from '@/lib/passkeys';
    import { store } from '@/routes/login';

    /**
     * The sign-in (Login.dc.html, Login-Phone.dc.html; task 11): the passkey
     * first (it needs no email and fulfils MFA on its own), then username or
     * confirmed account address and password. Only the ways the operator
     * switched on are shown. A failure never says whether a name exists.
     * On a phone the password form opens with "Mit Benutzername anmelden".
     * OIDC (task 13): one button per enabled provider, in the operator's
     * order ("oder über"); Plex (task 14) adds its own button when the
     * operator switched it on, and the header sign-in (task 15) a link to
     * its entry for an instance behind a sign-in proxy.
     */
    let {
        status = '',
        methods = { password: true, passkey: true },
        oidc = [],
        plex = false,
        header = false,
    }: {
        status?: string;
        methods?: { password: boolean; passkey: boolean };
        oidc?: OidcButton[];
        plex?: boolean;
        header?: boolean;
    } = $props();

    const oidcError = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ?? {})
            .oidc ?? '',
    );
    const plexError = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ?? {})
            .plex ?? '',
    );
    const headerError = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ?? {})
            .header ?? '',
    );

    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );

    let login = $state('');
    let password = $state('');
    let remember = $state(false);
    let passkeyBusy = $state(false);
    let passkeyProblem = $state('');
    // On a phone the form is folded until asked for (Login-Phone.dc.html).
    let showForm = $state(false);

    async function withPasskey(): Promise<void> {
        passkeyBusy = true;
        passkeyProblem = '';
        try {
            const answer = (await Passkeys.verify({
                remember: () => remember,
            })) as unknown as { redirect?: string };
            router.visit(answer.redirect ?? '/');
        } catch (error) {
            passkeyProblem = explainPasskeyError(error, rpId).message;
        } finally {
            passkeyBusy = false;
        }
    }
</script>

<AppHead title={t('login.title')} />

<nav aria-label={t('login.language')} class="tr-lang">
    <a href="?lang=de" aria-current={locale() === 'de' ? 'true' : undefined}>
        DE
    </a>
    <a href="?lang=en" aria-current={locale() === 'en' ? 'true' : undefined}>
        EN
    </a>
</nav>

{#if status}
    <p class="tr-sub" role="status">{status}</p>
{/if}

<div class="tr-login flex flex-col gap-4">
    {#if methods.passkey}
        <button
            type="button"
            class="tr-button tr-button--primary tr-login-main"
            disabled={passkeyBusy}
            onclick={withPasskey}
        >
            {t('login.passkey')}
        </button>
        {#if passkeyProblem}
            <p class="tr-error" role="alert">{passkeyProblem}</p>
        {/if}
    {/if}

    {#if methods.password}
        {#if methods.passkey}
            <p class="tr-divider" aria-hidden="true">
                <span>{t('login.or_password')}</span>
            </p>
            <button
                type="button"
                class="tr-button tr-login-reveal"
                aria-expanded={showForm}
                onclick={() => (showForm = !showForm)}
            >
                {t('login.with_username')}
            </button>
        {/if}
        <Form
            {...store.form()}
            resetOnSuccess={['password']}
            class="tr-login-form flex flex-col gap-3"
            data-open={showForm || !methods.passkey}
        >
            {#snippet children({ errors, processing })}
                <Field
                    purpose="username"
                    name="login"
                    label={t('login.name')}
                    bind:value={login}
                    required
                    error={errors.login ?? null}
                />
                <Field
                    purpose="password"
                    name="password"
                    label={t('login.password')}
                    bind:value={password}
                    required
                    error={errors.password ?? null}
                />
                <label class="tr-check">
                    <input
                        type="checkbox"
                        name="remember"
                        value="1"
                        bind:checked={remember}
                    />
                    <span>{t('login.remember')}</span>
                </label>
                <button
                    type="submit"
                    class="tr-button"
                    disabled={processing}
                    data-test="login-button"
                >
                    {t('login.submit')}
                </button>
            {/snippet}
        </Form>
    {/if}

    <OidcButtons providers={oidc} error={oidcError} />
    {#if oidcError && oidc.length === 0}
        <p class="tr-error" role="alert">{oidcError}</p>
    {/if}
    {#if plex}
        <PlexButton divider={oidc.length === 0} error={plexError} />
    {:else if plexError}
        <p class="tr-error" role="alert">{plexError}</p>
    {/if}
    {#if header}
        <HeaderButton
            divider={oidc.length === 0 && !plex}
            error={headerError}
        />
    {:else if headerError}
        <p class="tr-error" role="alert">{headerError}</p>
    {/if}

    <p class="tr-sub">{t('login.no_account')}</p>
    <a class="tr-invite-link self-start" href="/invite">
        {t('login.have_invitation')}
    </a>
</div>

<style>
    /* A class, not a style attribute: the Content Security Policy refuses inline styles (ADR-0023). */
    .tr-invite-link {
        color: var(--tr-link);
        min-height: 44px;
        display: inline-flex;
        align-items: center;
    }
    .tr-lang {
        display: flex;
        justify-content: center;
        gap: 4px;
        font-size: 13px;
    }
    .tr-lang a {
        min-width: 44px;
        min-height: 44px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border-radius: 10px;
        text-decoration: none;
        color: var(--tr-ink-2);
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }
    .tr-lang a[aria-current='true'] {
        background: var(--tr-sunken);
        color: var(--tr-ink);
        font-weight: 700;
    }
    .tr-login-main {
        min-height: 52px;
        font-size: 16px;
    }
    .tr-divider {
        display: flex;
        align-items: center;
        gap: 12px;
        color: var(--tr-ink-3);
        font-size: 13px;
        margin: 0;
    }
    .tr-divider::before,
    .tr-divider::after {
        content: '';
        flex: 1;
        height: 1px;
        background: var(--tr-line);
    }
    /* Desktop: the form is always open, the reveal button is not needed. */
    .tr-login-reveal {
        display: none;
    }
    @media (max-width: 639px) {
        .tr-login-reveal {
            display: inline-flex;
            justify-content: center;
        }
        :global(.tr-login-form[data-open='false']) {
            display: none;
        }
    }
</style>
