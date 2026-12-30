<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { HEADER_ENTER_URL, handOverInvitation } from '@/lib/header';
    import { t } from '@/lib/i18n';

    /**
     * "Mit deiner Portal-Anmeldung weiter" (Login.dc.html, task 15): the
     * proxy in front of the instance has signed the person in already; this
     * goes to the entry, where the server reads who the proxy says they
     * are. With a token (the redeem page) the invitation is handed over
     * first, in the body of a POST. `divider` draws the "oder über" line
     * when no button above already has drawn it.
     */
    let {
        token = null,
        error = '',
        divider = false,
        locked = false,
        acknowledged = false,
    }: {
        token?: string | null;
        error?: string;
        divider?: boolean;
        locked?: boolean;
        acknowledged?: boolean;
    } = $props();

    let busy = $state(false);

    function handOver(): void {
        busy = true;
        handOverInvitation(
            router,
            token ?? '',
            () => (busy = false),
            acknowledged,
        );
    }
</script>

{#if divider}
    <p class="tr-divider" aria-hidden="true">
        <span>{t('login.or_external')}</span>
    </p>
{/if}
{#if token}
    <button
        type="button"
        class="tr-button tr-header"
        disabled={busy || (locked && !acknowledged)}
        aria-busy={busy}
        onclick={handOver}
    >
        <span>{t('login.with_header')}</span>
    </button>
{:else}
    <a class="tr-button tr-header" href={HEADER_ENTER_URL}>
        <span>{t('login.with_header')}</span>
    </a>
{/if}
{#if error}
    <p class="tr-error" role="alert">{error}</p>
{/if}

<style>
    .tr-header {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        min-height: 44px;
        font-weight: 700;
        text-decoration: none;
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
</style>
