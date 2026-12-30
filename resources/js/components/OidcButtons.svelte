<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { t } from '@/lib/i18n';
    import { startOidc } from '@/lib/oidc';
    import type { OidcButton } from '@/lib/oidc';

    /**
     * One button per enabled OIDC provider (Login.dc.html, "oder über"; task
     * 13): the display name, the provider's logo when the operator uploaded
     * one (served by Tesserarr itself, /auth/oidc/logos/<sha256>),
     * otherwise a neutral shield. A click posts to the provider's start, which
     * sends the browser on to the provider (Inertia::location). With a token
     * the sign-in redeems that invitation (Invite-Phone.dc.html).
     */
    let {
        providers,
        token = null,
        error = '',
        locked = [],
        acknowledged = false,
    }: {
        providers: OidcButton[];
        token?: string | null;
        error?: string;
        /** Slugs that wait for the acknowledgement of a recovery (ADR-0029). */
        locked?: string[];
        acknowledged?: boolean;
    } = $props();

    let busy = $state<string | null>(null);
    // A logo that does not load falls back to the shield.
    let broken = $state<Record<string, true>>({});

    function start(slug: string): void {
        busy = slug;
        startOidc(router, slug, token, () => (busy = null), acknowledged);
    }
</script>

{#if providers.length > 0}
    <p class="tr-divider" aria-hidden="true">
        <span>{t('login.or_external')}</span>
    </p>
    <div class="flex flex-col gap-2">
        {#each providers as provider (provider.slug)}
            <button
                type="button"
                class="tr-button tr-oidc"
                disabled={
                    busy !== null ||
                    (!acknowledged && locked.includes(provider.slug))
                }
                aria-busy={busy === provider.slug}
                onclick={() => start(provider.slug)}
            >
                {#if provider.logo && !broken[provider.slug]}
                    <img
                        src={provider.logo}
                        alt=""
                        width="18"
                        height="18"
                        referrerpolicy="no-referrer"
                        onerror={() =>
                            (broken = { ...broken, [provider.slug]: true })
                        }
                    />
                {:else}
                    <svg
                        width="18"
                        height="18"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <path d="M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7z" />
                    </svg>
                {/if}
                <span>{t('login.with_provider', { name: provider.name })}</span>
            </button>
        {/each}
    </div>
    {#if error}
        <p class="tr-error" role="alert">{error}</p>
    {/if}
{/if}

<style>
    .tr-oidc {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        min-height: 44px;
        font-weight: 700;
        overflow-wrap: anywhere;
        text-align: center;
    }
    .tr-oidc img,
    .tr-oidc svg {
        flex: none;
        object-fit: contain;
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
