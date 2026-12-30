<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'setup.title',
        description: 'setup.lead',
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import FirstFactorStep from '@/components/invitations/FirstFactorStep.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { t } from '@/lib/i18n';

    /**
     * The first run (task 11, Spec 9.1; laid out like Login.dc.html): while
     * no operator exists, the one-time setup code from the log (or from
     * `artisan tesserarr:setup-code`) and a first way to sign in make the
     * first operator. The code is redeemed like an invitation.
     */
    type Reservation = { invitation: number; until: string };
    let {
        reservation = null,
        methods = [],
    }: { reservation?: Reservation | null; methods?: string[] } = $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );

    let code = $state('');
    let busy = $state(false);

    function enter(event: SubmitEvent): void {
        event.preventDefault();
        busy = true;
        router.post(
            '/setup',
            { code: code.trim() },
            { onFinish: () => (busy = false) },
        );
    }
</script>

<AppHead title={t('setup.title')} />

<div class="flex flex-col gap-6">
    {#if reservation}
        <FirstFactorStep
            invitation={reservation.invitation}
            {methods}
            needsUsername={true}
        />
    {:else}
        <form class="flex flex-col gap-4" onsubmit={enter} novalidate>
            <Field
                purpose="api-key"
                label={t('setup.code')}
                bind:value={code}
                required
                hint={t('setup.code_hint')}
                error={errors.code ?? null}
            />
            <button
                type="submit"
                class="tr-button tr-button--primary tr-redeem-next"
                disabled={busy || code.trim() === ''}
            >
                {t('setup.continue')}
            </button>
        </form>
        <p class="tr-sub">{t('setup.where')}</p>
    {/if}
</div>
