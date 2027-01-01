<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'signin_settings.title' };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import HeaderSettings from '@/components/settings/HeaderSettings.svelte';
    import OidcProviders from '@/components/settings/OidcProviders.svelte';
    import PlexSettings from '@/components/settings/PlexSettings.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import type { OidcProviderRow } from '@/lib/oidc-providers';
    import type { HeaderSettings as HeaderState } from '@/lib/header';
    import type { PlexSettings as PlexState } from '@/lib/plex';

    type Accounts = {
        email_allowed: boolean;
        /** Why an address cannot be entered although the switch is on (or off): see AccountEmailPolicy::refusal(). */
        email_refusal:
            | 'switched_off'
            | 'reauth_required'
            | 'no_transport'
            | null;
        invitation_days: number;
    };

    /**
     * The sign-in settings (Settings-Auth.dc.html). Task 12 builds the part
     * "Zweiter Faktor": the switch "a second factor for everybody", and the
     * fixed rule for whoever holds an administrative permission (shown, not
     * switchable). Task 13 adds the OIDC providers (their own forms, saved
     * on their own), task 14 the Plex sign-in (switch and trust), task 15 the
     * header sign-in (switch and trust; the proxy settings are shown, they
     * come from the environment). P14 adds "Anmeldewege" (passkey and password
     * are shown as always on: ADR-0025 point 9, they have no switch) and "Konten
     * und Einladungen" (the switch for the address of an account; the invitation
     * period is shown, it is changed in the general settings).
     *
     * One form saves the page ("Speichern"): the second factor and the address
     * switch. The sign-in methods and the providers keep their own forms; the
     * button belongs to the first one through its `form` attribute.
     */
    let {
        mfa,
        oidc = [],
        plex = {
            enabled: false,
            mfa_trust: 'require_own',
            options: ['require_own', 'trust'],
        },
        header = {
            enabled: false,
            mfa_trust: 'require_own',
            options: ['require_own', 'trust'],
            configured: false,
            portal: '',
            subject_header: '',
            name_header: null,
            email_header: null,
            secret_header: '',
            proxies: [],
            stable: true,
        },
        accounts = {
            email_allowed: false,
            email_refusal: 'switched_off',
            invitation_days: 7,
        },
    }: {
        mfa: { everybody: boolean };
        oidc?: OidcProviderRow[];
        plex?: PlexState;
        header?: HeaderState;
        accounts?: Accounts;
    } = $props();

    // Changing the address switch needs what the mail settings need: `settings.manage` and a fresh second factor.
    const maySetEmail = $derived(
        ((page.props.permissions as string[] | undefined) ?? []).includes(
            'settings.manage',
        ),
    );

    let everybody = $state(false);
    let emailAllowed = $state(false);
    let busy = $state(false);
    // Taken over only when the stored value changes: saving anything else on this page brings the same values as new
    // props, and a switch that was changed and not yet saved stays.
    const storedEverybody = $derived(mfa.everybody);
    const storedEmailAllowed = $derived(accounts.email_allowed);
    $effect.pre(() => {
        everybody = storedEverybody;
    });
    $effect.pre(() => {
        emailAllowed = storedEmailAllowed;
    });

    const unchanged = $derived(
        everybody === mfa.everybody && emailAllowed === accounts.email_allowed,
    );
    // The switch is on but something else keeps addresses out: say it, so "on" is not read as "works".
    const blocker = $derived(
        emailAllowed && accounts.email_allowed ? accounts.email_refusal : null,
    );

    async function save(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        // Only what was changed on this page: a page left open must not turn back what someone else changed meanwhile.
        const changed: Record<string, boolean> = {};
        if (everybody !== mfa.everybody) {
            changed.mfa_everybody = everybody;
        }
        if (emailAllowed !== accounts.email_allowed) {
            changed.email_allowed = emailAllowed;
        }
        if (
            changed.email_allowed !== undefined &&
            !(await ensureConfirmed(
                'mail_settings',
                t('confirmation.action.email_allowed'),
            ))
        ) {
            return;
        }
        // Switching the second factor for everybody off needs a fresh proof too (ADR-0030).
        if (
            changed.mfa_everybody === false &&
            !(await ensureConfirmed(
                'mfa_policy',
                t('confirmation.action.mfa_policy'),
            ))
        ) {
            return;
        }
        busy = true;
        router.put('/settings/sign-in', changed, {
            preserveScroll: true,
            onFinish: () => (busy = false),
        });
    }

    // The server refuses the address switch when the proof is gone meanwhile: say it, nothing else would.
    const refused = $derived(
        (page.props.errors as Record<string, string> | undefined)
            ?.confirmation ?? null,
    );
</script>

<AppHead title={t('signin_settings.title')} />

<div class="tr-page tr-settings">
    <form id="signin-general" onsubmit={save}></form>

    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('signin_settings.title')}</h1>
            <p class="tr-lead">{t('signin_settings.lead')}</p>
        </div>
    </header>

    <section aria-labelledby="h-mfa" class="tr-panel">
        <h2 id="h-mfa" class="tr-panel-title">{t('signin_settings.mfa')}</h2>
        <label class="tr-check">
            <input
                type="checkbox"
                bind:checked={everybody}
                aria-describedby="mfa-everybody-desc"
            />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.everybody')}</span>
                <span class="tr-sub" id="mfa-everybody-desc">
                    {t('signin_settings.everybody_desc')}
                </span>
            </span>
        </label>
        <label class="tr-check">
            <input
                type="checkbox"
                checked
                disabled
                aria-describedby="mfa-operators-desc"
            />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.operators')}</span>
                <span class="tr-sub" id="mfa-operators-desc">
                    {t('signin_settings.operators_desc')}
                </span>
            </span>
        </label>
    </section>

    <section aria-labelledby="h-methods" class="tr-panel">
        <h2 id="h-methods" class="tr-panel-title">
            {t('signin_settings.methods')}
        </h2>
        <p class="tr-sub">{t('signin_settings.methods_lead')}</p>
        <label class="tr-check">
            <input
                type="checkbox"
                checked
                disabled
                aria-describedby="method-passkey-desc"
            />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.passkey')}</span>
                <span class="tr-sub" id="method-passkey-desc">
                    {t('signin_settings.always_on')}
                </span>
            </span>
        </label>
        <label class="tr-check">
            <input
                type="checkbox"
                checked
                disabled
                aria-describedby="method-password-desc"
            />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.password')}</span>
                <span class="tr-sub" id="method-password-desc">
                    {t('signin_settings.always_on')}
                </span>
            </span>
        </label>
    </section>

    <PlexSettings {plex} />
    <HeaderSettings {header} />
    <OidcProviders providers={oidc} />

    <section aria-labelledby="h-accounts" class="tr-panel">
        <h2 id="h-accounts" class="tr-panel-title">
            {t('signin_settings.accounts')}
        </h2>
        <label class="tr-check">
            <input
                type="checkbox"
                role="switch"
                class="tr-switch"
                form="signin-general"
                bind:checked={emailAllowed}
                disabled={!maySetEmail}
                aria-describedby="email-allowed-desc{maySetEmail
                    ? ''
                    : ' email-allowed-right'}"
            />
            <span class="flex flex-col">
                <span class="font-bold">
                    {t('signin_settings.email_allowed')}
                </span>
                <span class="tr-sub" id="email-allowed-desc">
                    {t('signin_settings.email_allowed_desc')}
                </span>
            </span>
        </label>
        {#if !maySetEmail}
            <p class="tr-sub" id="email-allowed-right">
                {t('signin_settings.email_needs_right')}
            </p>
        {/if}
        {#if blocker}
            <p class="tr-sub" role="status">
                {t(`signin_settings.email_blocker.${blocker}`)}
            </p>
        {/if}
        <p class="tr-sub">
            {t('signin_settings.invitation_days', {
                count: accounts.invitation_days,
            })}
        </p>
    </section>

    {#if refused}
        <p class="tr-error" role="alert">{refused}</p>
    {/if}

    <div class="flex flex-wrap items-center gap-3">
        <button
            type="submit"
            form="signin-general"
            class="tr-button tr-button--primary"
            disabled={busy || unchanged}
        >
            {t('signin_settings.save')}
        </button>
        <span class="tr-sub">{t('signin_settings.logged')}</span>
    </div>
</div>
