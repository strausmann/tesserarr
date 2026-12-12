<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'signin_settings.title' };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import ConfirmDialog from '@/components/account/ConfirmDialog.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import HeaderSettings from '@/components/settings/HeaderSettings.svelte';
    import OidcProviders from '@/components/settings/OidcProviders.svelte';
    import PlexSettings from '@/components/settings/PlexSettings.svelte';
    import { t } from '@/lib/i18n';
    import type { OidcProviderRow } from '@/lib/oidc-providers';
    import type { HeaderSettings as HeaderState } from '@/lib/header';
    import type { PlexSettings as PlexState } from '@/lib/plex';

    /**
     * The sign-in settings (Settings-Auth.dc.html). Task 12 builds the part
     * "Zweiter Faktor": the switch "a second factor for everybody", and the
     * fixed rule for whoever holds an administrative permission (shown, not
     * switchable). Task 13 adds the OIDC providers (their own forms, saved
     * on their own), task 14 the Plex sign-in (switch and trust), task 15 the
     * header sign-in (switch and trust; the proxy settings are shown, they
     * come from the environment); "Konten und Einladungen" comes with task 16.
     */
    let {
        mfa,
        oidc = [],
        plex = { enabled: false, mfa_trust: 'require_own', options: ['require_own', 'trust'] },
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
    }: { mfa: { everybody: boolean }; oidc?: OidcProviderRow[]; plex?: PlexState; header?: HeaderState } = $props();

    let everybody = $state(false);
    let busy = $state(false);
    $effect.pre(() => {
        everybody = mfa.everybody;
    });

    function save(event: SubmitEvent): void {
        event.preventDefault();
        busy = true;
        router.put('/settings/sign-in', { mfa_everybody: everybody }, { preserveScroll: true, onFinish: () => (busy = false) });
    }
</script>

<AppHead title={t('signin_settings.title')} />

<div class="tr-page tr-settings">
<form class="flex flex-col gap-4" onsubmit={save}>
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('signin_settings.title')}</h1>
            <p class="tr-lead">{t('signin_settings.lead')}</p>
        </div>
    </header>

    <section aria-labelledby="h-mfa" class="tr-panel">
        <h2 id="h-mfa" class="tr-panel-title">{t('signin_settings.mfa')}</h2>
        <label class="tr-choice">
            <input type="checkbox" bind:checked={everybody} aria-describedby="mfa-everybody-desc" />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.everybody')}</span>
                <span class="tr-sub" id="mfa-everybody-desc">{t('signin_settings.everybody_desc')}</span>
            </span>
        </label>
        <label class="tr-choice">
            <input type="checkbox" checked disabled aria-describedby="mfa-operators-desc" />
            <span class="flex flex-col">
                <span class="font-bold">{t('signin_settings.operators')}</span>
                <span class="tr-sub" id="mfa-operators-desc">{t('signin_settings.operators_desc')}</span>
            </span>
        </label>
    </section>

    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="tr-button tr-button--primary" disabled={busy || everybody === mfa.everybody}>{t('signin_settings.save')}</button>
        <span class="tr-sub">{t('signin_settings.logged')}</span>
    </div>
</form>

<OidcProviders providers={oidc} />
<PlexSettings {plex} />
<HeaderSettings {header} />
<ConfirmDialog />
</div>
