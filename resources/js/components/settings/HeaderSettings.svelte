<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { headerNeedsProof } from '@/lib/header';
    import type { HeaderSettings } from '@/lib/header';
    import { t } from '@/lib/i18n';
    import { oneChange, refuseLocked } from '@/lib/one-change.svelte';

    /**
     * The header part of the sign-in settings (Settings-Auth.dc.html, task
     * 15): the switch and how far the second factor of the sign-in behind a
     * proxy counts. A header says nothing about a second factor, so only
     * "ask for the own factor" and "trust" are offered (trust never covers an
     * account with administrative rights). The portal, the header names, the
     * proxy addresses and the secret come from the environment of the
     * container: they are shown, never edited, and the secret only as "set".
     * Switching on and any change of the trust ask for a fresh second factor
     * first (ConfirmDialog); switching off does not.
     */
    let { header }: { header: HeaderSettings } = $props();

    let enabled = $state(false);
    let trust = $state('require_own');
    // Locked while a change is on its way, as the providers are (lib/one-change).
    const changes = oneChange('header');
    const busy = $derived(changes.busy);
    const errors = $derived(
        (page.props as { errors?: { header?: Record<string, string> } }).errors
            ?.header ?? {},
    );
    // Taken over only when the stored value changes: another form of this page brings the same values as new props,
    // and a choice that was not yet saved stays.
    const storedEnabled = $derived(header.enabled);
    const storedTrust = $derived(header.mfa_trust);
    $effect.pre(() => {
        enabled = storedEnabled;
    });
    $effect.pre(() => {
        trust = storedTrust;
    });

    // Locked like this with `aria-disabled` too: a `disabled` button would drop the focus after a cancel or a save.
    const unchanged = $derived(
        enabled === header.enabled && trust === header.mfa_trust,
    );

    function save(event: SubmitEvent): void {
        event.preventDefault();
        if (busy || unchanged) {
            return;
        }
        const next = { enabled, mfa_trust: trust };
        void changes.commit({
            name: t('header.title'),
            proof: async () =>
                !headerNeedsProof(header, next) ||
                ensureConfirmed(
                    'header_sign_in',
                    t('confirmation.action.header_sign_in'),
                ),
            // The refusal stands next to the switch.
            shows: () => true,
            send: (options) =>
                router.put('/settings/sign-in/header', next, options),
            // Also after a cancel, a refusal (ADR-0025) or without an answer: what is stored shows.
            settled: showStored,
        });
    }

    function showStored(): void {
        enabled = header.enabled;
        trust = header.mfa_trust;
    }
</script>

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<form
    class="tr-panel flex flex-col gap-4"
    aria-labelledby="h-header"
    onsubmit={save}
    aria-busy={busy}
    onclickcapture={refuseLocked}
>
    <div>
        <h2 id="h-header" class="tr-panel-title">{t('header.title')}</h2>
        <p class="tr-sub">{t('header.lead')}</p>
        <p
            class="tr-sub tr-waiting-note"
            role="status"
            data-sending={changes.sending}
        >
            {changes.sending ? t('oidc.saving') : ''}
        </p>
    </div>
    <dl class="tr-facts" aria-label={t('header.title')}>
        <dt>{t('header.config.portal')}</dt>
        <dd data-test="header-portal">{header.portal}</dd>
        <dt>{t('header.config.subject')}</dt>
        <dd><code>{header.subject_header}</code></dd>
        <dt>{t('header.config.name')}</dt>
        <dd>
            {#if header.name_header}
                <code>{header.name_header}</code>
            {:else}
                {t('header.config.none')}
            {/if}
        </dd>
        <dt>{t('header.config.email')}</dt>
        <dd>
            {#if header.email_header}
                <code>{header.email_header}</code>
            {:else}
                {t('header.config.none')}
            {/if}
        </dd>
        <dt>{t('header.config.secret_header')}</dt>
        <dd><code>{header.secret_header}</code></dd>
        <dt>{t('header.config.proxies')}</dt>
        <dd>
            {#if header.proxies.length > 0}
                <code>{header.proxies.join(', ')}</code>
            {:else}
                {t('header.config.none')}
            {/if}
        </dd>
        <dt>{t('header.config.secret')}</dt>
        <dd data-test="header-secret">
            {t(
                header.configured
                    ? 'header.config.secret_set'
                    : 'header.config.secret_missing',
            )}
        </dd>
    </dl>
    <p class="tr-sub">{t('header.config.environment')}</p>
    {#if !header.stable}
        <p class="tr-note" role="note" data-test="header-unstable">
            {t('header.unstable')}
        </p>
    {/if}
    <label class="tr-check">
        <input
            type="checkbox"
            role="switch"
            class="tr-switch"
            bind:checked={enabled}
            aria-disabled={busy}
            disabled={!header.configured && !header.enabled}
            aria-describedby="header-enabled-desc{(errors.enabled ??
            errors.confirmation)
                ? ' header-enabled-error'
                : ''}"
        />
        <span class="flex flex-col">
            <span class="font-bold">{t('header.enabled')}</span>
            <span class="tr-sub" id="header-enabled-desc">
                {t('header.enabled_desc')}
            </span>
        </span>
    </label>
    {#if errors.enabled ?? errors.confirmation}
        <p id="header-enabled-error" class="tr-field-error" role="alert">
            {errors.enabled ?? errors.confirmation}
        </p>
    {/if}
    <fieldset class="flex flex-col gap-2">
        <legend class="font-bold">{t('header.trust')}</legend>
        {#each header.options as option (option)}
            <label class="tr-choice-option">
                <input
                    type="radio"
                    name="header-trust"
                    value={option}
                    bind:group={trust}
                    aria-disabled={busy}
                />
                <span class="flex flex-col">
                    <span>{t('header.trust.' + option)}</span>
                    <span class="tr-sub">
                        {t('header.trust.' + option + '_desc')}
                    </span>
                </span>
            </label>
        {/each}
    </fieldset>
    <div>
        <button
            type="submit"
            class="tr-button tr-button--primary"
            aria-disabled={busy || unchanged}
        >
            {t('header.save')}
        </button>
    </div>
</form>
