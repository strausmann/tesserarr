<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import { oneChange, refuseLocked } from '@/lib/one-change.svelte';
    import { plexNeedsProof } from '@/lib/plex';
    import type { PlexSettings } from '@/lib/plex';

    /**
     * The Plex part of the sign-in settings (Settings-Auth.dc.html, task 14):
     * the switch and how far the second factor of the Plex sign-in counts.
     * Plex sends no `amr`, so only "ask for the own factor" and "trust" are
     * offered. Switching Plex on and any change of the trust ask for a fresh
     * second factor first (ConfirmDialog); switching it off does not.
     */
    let { plex }: { plex: PlexSettings } = $props();

    let enabled = $state(false);
    let trust = $state('require_own');
    // Locked while a change is on its way, as the providers are (lib/one-change).
    const changes = oneChange('plex');
    const busy = $derived(changes.busy);
    const errors = $derived(
        (page.props as { errors?: { plex?: Record<string, string> } }).errors
            ?.plex ?? {},
    );
    // Taken over only when the stored value changes: another form of this page brings the same values as new props,
    // and a choice that was not yet saved stays.
    const storedEnabled = $derived(plex.enabled);
    const storedTrust = $derived(plex.mfa_trust);
    $effect.pre(() => {
        enabled = storedEnabled;
    });
    $effect.pre(() => {
        trust = storedTrust;
    });

    // Locked like this with `aria-disabled` too: a `disabled` button would drop the focus after a cancel or a save.
    const unchanged = $derived(
        enabled === plex.enabled && trust === plex.mfa_trust,
    );

    function save(event: SubmitEvent): void {
        event.preventDefault();
        if (busy || unchanged) {
            return;
        }
        const next = { enabled, mfa_trust: trust };
        void changes.commit({
            name: t('plex.title'),
            proof: async () =>
                !plexNeedsProof(plex, next) ||
                ensureConfirmed(
                    'plex_sign_in',
                    t('confirmation.action.plex_sign_in'),
                ),
            // The refusal stands next to the switch.
            shows: () => true,
            send: (options) =>
                router.put('/settings/sign-in/plex', next, options),
            // Also after a cancel, a refusal (ADR-0025) or without an answer: what is stored shows.
            settled: showStored,
        });
    }

    function showStored(): void {
        enabled = plex.enabled;
        trust = plex.mfa_trust;
    }
</script>

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<form
    class="tr-panel flex flex-col gap-4"
    aria-labelledby="h-plex"
    onsubmit={save}
    aria-busy={busy}
    onclickcapture={refuseLocked}
>
    <div>
        <h2 id="h-plex" class="tr-panel-title">{t('plex.title')}</h2>
        <p class="tr-sub">{t('plex.lead')}</p>
        <p
            class="tr-sub tr-waiting-note"
            role="status"
            data-sending={changes.sending}
        >
            {changes.sending ? t('oidc.saving') : ''}
        </p>
    </div>
    <label class="tr-check">
        <input
            type="checkbox"
            role="switch"
            class="tr-switch"
            bind:checked={enabled}
            aria-disabled={busy}
            aria-describedby="plex-enabled-desc{(errors.enabled ??
            errors.confirmation)
                ? ' plex-enabled-error'
                : ''}"
        />
        <span class="flex flex-col">
            <span class="font-bold">{t('plex.enabled')}</span>
            <span class="tr-sub" id="plex-enabled-desc">
                {t('plex.enabled_desc')}
            </span>
        </span>
    </label>
    {#if errors.enabled ?? errors.confirmation}
        <p id="plex-enabled-error" class="tr-field-error" role="alert">
            {errors.enabled ?? errors.confirmation}
        </p>
    {/if}
    <fieldset class="flex flex-col gap-2">
        <legend class="font-bold">{t('plex.trust')}</legend>
        {#each plex.options as option (option)}
            <label class="tr-choice-option">
                <input
                    type="radio"
                    name="plex-trust"
                    value={option}
                    bind:group={trust}
                    aria-disabled={busy}
                />
                <span class="flex flex-col">
                    <span>{t('plex.trust.' + option)}</span>
                    <span class="tr-sub">
                        {t('plex.trust.' + option + '_desc')}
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
            {t('plex.save')}
        </button>
    </div>
</form>
