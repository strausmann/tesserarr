<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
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
    let busy = $state(false);
    const errors = $derived(
        (page.props as { errors?: { plex?: Record<string, string> } }).errors
            ?.plex ?? {},
    );
    $effect.pre(() => {
        enabled = plex.enabled;
        trust = plex.mfa_trust;
    });

    async function save(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        const next = { enabled, mfa_trust: trust };
        if (
            plexNeedsProof(plex, next) &&
            !(await ensureConfirmed(
                'plex_sign_in',
                t('confirmation.action.plex_sign_in'),
            ))
        ) {
            showStored();

            return;
        }
        busy = true;
        router.put('/settings/sign-in/plex', next, {
            errorBag: 'plex',
            preserveScroll: true,
            // Also after a refusal (ADR-0025) or without an answer: the controls show what is stored.
            onFinish: () => {
                busy = false;
                showStored();
            },
        });
    }

    function showStored(): void {
        enabled = plex.enabled;
        trust = plex.mfa_trust;
    }
</script>

<form
    class="tr-panel flex flex-col gap-4"
    aria-labelledby="h-plex"
    onsubmit={save}
>
    <div>
        <h2 id="h-plex" class="tr-panel-title">{t('plex.title')}</h2>
        <p class="tr-sub">{t('plex.lead')}</p>
    </div>
    <label class="tr-check">
        <input
            type="checkbox"
            role="switch"
            class="tr-switch"
            bind:checked={enabled}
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
            disabled={
                busy || (enabled === plex.enabled && trust === plex.mfa_trust)
            }
        >
            {t('plex.save')}
        </button>
    </div>
</form>
