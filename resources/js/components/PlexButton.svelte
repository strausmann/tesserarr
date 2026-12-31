<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { t } from '@/lib/i18n';
    import { startPlex } from '@/lib/plex';

    /**
     * "Mit Plex anmelden" (Login.dc.html, task 14): a click posts to the
     * start of the Plex sign-in, which sends the browser to the approval
     * page of plex.tv. With a token the sign-in redeems that invitation.
     * `divider` draws the "oder über" line when no OIDC button above
     * already has drawn it.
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

    function start(): void {
        busy = true;
        startPlex(router, token, () => (busy = false), acknowledged);
    }
</script>

{#if divider}
    <p class="tr-divider" aria-hidden="true">
        <span>{t('login.or_external')}</span>
    </p>
{/if}
<button
    type="button"
    class="tr-button tr-plex"
    disabled={busy || (locked && !acknowledged)}
    aria-busy={busy}
    onclick={start}
>
    <svg
        width="18"
        height="18"
        viewBox="0 0 24 24"
        fill="currentColor"
        aria-hidden="true"
    >
        <path d="M8 3h5l5 9-5 9H8l5-9z" />
    </svg>
    <span>{t('login.with_plex')}</span>
</button>
{#if error}
    <p class="tr-error" role="alert">{error}</p>
{/if}

<style>
    .tr-plex {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        min-height: 44px;
        font-weight: 700;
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
