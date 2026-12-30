<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import { t } from '@/lib/i18n';
    import { percent, type CardData } from '@/lib/setup';

    /**
     * The card "Einrichtung" at the top of the operator's start page
     * (Dashboard.dc.html): how far the first run is, what comes next, and the
     * way on. The server shows it only to accounts that may change the
     * settings and only while a required step is open (DashboardController).
     * "Hide" keeps it away; the wizard stays at Settings.
     */
    let { card }: { card: CardData } = $props();

    let hiding = $state(false);

    function hide(): void {
        if (hiding) {
            return;
        }
        hiding = true;
        router.put(
            '/first-run/card',
            {},
            { preserveScroll: true, onFinish: () => (hiding = false) },
        );
    }
</script>

<section class="tr-panel tr-panel--accent" aria-labelledby="h-setup">
    <div class="tr-panel-head">
        <h2 id="h-setup" class="tr-panel-title">{t('setup.card.title')}</h2>
        <button
            type="button"
            class="tr-link-button"
            onclick={hide}
            disabled={hiding}
        >
            {t('setup.card.dismiss')}
        </button>
    </div>

    <div class="flex flex-col gap-2">
        <p class="tr-setup-count">
            {t('setup.card.progress', { done: card.done, total: card.total })}
        </p>
        <div
            class="tr-progress"
            role="progressbar"
            aria-label={t('setup.card.title')}
            aria-valuemin={0}
            aria-valuemax={card.total}
            aria-valuenow={card.done}
            aria-valuetext={t('setup.card.progress', {
                done: card.done,
                total: card.total,
            })}
        >
            <span class="tr-progress-bar" style:width="{percent(card)}%"></span>
        </div>
        {#if card.next}
            <p class="tr-sub">
                {t('setup.card.next', {
                    step: t(`setup.step.${card.next}.title`),
                })}
            </p>
        {/if}
    </div>

    <div class="tr-actions">
        <Link href={card.href} class="tr-button tr-button--primary">
            {t('setup.card.continue')}
        </Link>
    </div>
</section>
