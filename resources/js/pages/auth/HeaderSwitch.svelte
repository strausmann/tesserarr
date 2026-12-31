<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'header.switch.title',
        description: 'header.switch.description',
    };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { t } from '@/lib/i18n';

    // The portal in front names another account than the one signed in here.
    // Changing takes this button: a link or a page elsewhere can open the
    // entry, but not press it (HeaderLoginController).
    let {
        current,
        portal = null,
    }: { current: string; portal?: string | null } = $props();

    let sending = $state(false);

    function change(): void {
        sending = true;
        router.post(
            '/auth/header/switch',
            {},
            { onFinish: () => (sending = false) },
        );
    }
</script>

<AppHead title={t('header.switch.title')} />

<div class="flex flex-col gap-4">
    <p>{t('header.switch.current', { name: current })}</p>
    {#if portal}
        <p>{t('header.switch.portal', { name: portal })}</p>
    {/if}
    <button
        type="button"
        class="tr-button tr-button--primary"
        disabled={sending}
        onclick={change}
    >
        {t('header.switch.confirm')}
    </button>
    <Link href="/" class="tr-button">{t('header.switch.stay')}</Link>
</div>
