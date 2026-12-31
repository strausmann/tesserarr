<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'account.codes.title' };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import { onMount } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { copyText } from '@/lib/clipboard';
    import { t } from '@/lib/i18n';
    import { codesAsText, freshRecoveryCodes } from '@/lib/mfa';

    /**
     * The own recovery codes (task 12, Account.dc.html "Wiederherstellungscodes",
     * Spec 9.3): a new set is shown once, right after it was made; any later
     * visit shows only how many are left. Each code stands in for the second
     * factor once.
     *
     * The codes are fetched once into this component's own state, never
     * passed as page props: Inertia keeps page props in the browser history
     * and would show them again on Back (review round 1, I2).
     */
    let {
        waiting = false,
        remaining = 0,
        total = 10,
        copy = copyText,
        fetchCodes = () => freshRecoveryCodes(),
    }: {
        waiting?: boolean;
        remaining?: number;
        total?: number;
        copy?: (text: string) => Promise<void>;
        fetchCodes?: () => Promise<string[] | null | 'failed'>;
    } = $props();

    let codes = $state<string[] | null>(null);
    let loading = $state(false);
    // The server made the new set already, so earlier codes are void whatever happens to this fetch.
    let failed = $state(false);
    // A retry found nothing: the answer that was lost took the codes with it.
    let lost = $state(false);

    async function load(): Promise<void> {
        loading = true;
        const fresh = await fetchCodes();
        loading = false;
        if (fresh === 'failed') {
            failed = true;

            return;
        }
        lost = failed && fresh === null;
        failed = false;
        codes = fresh;
    }

    onMount(() => {
        if (waiting) {
            void load();
        }
    });

    let copied = $state(false);
    const text = $derived(
        codesAsText(codes ?? [], t('account.codes.file_heading')),
    );
    const download = $derived(
        `data:text/plain;charset=utf-8,${encodeURIComponent(text)}`,
    );

    async function copyAll(): Promise<void> {
        try {
            await copy(text);
            copied = true;
        } catch {
            copied = false;
        }
    }
</script>

<AppHead title={t('account.codes.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <h1 class="tr-page-title">{t('account.codes.title')}</h1>
    </header>

    <section aria-labelledby="h-codes-list" class="tr-panel">
        {#if loading}
            <h2 id="h-codes-list" class="tr-panel-title">
                {t('account.codes.new_title')}
            </h2>
            <p role="status">{t('account.codes.loading')}</p>
        {:else if codes && codes.length > 0}
            <h2 id="h-codes-list" class="tr-panel-title">
                {t('account.codes.new_title')}
            </h2>
            <p role="status">{t('account.codes.once')}</p>
            <ul class="tr-codes" aria-labelledby="h-codes-list">
                {#each codes as code (code)}
                    <li><code class="tr-code">{code}</code></li>
                {/each}
            </ul>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="tr-button" onclick={copyAll}>
                    {copied
                        ? t('account.codes.copied')
                        : t('account.codes.copy')}
                </button>
                <a
                    class="tr-button"
                    href={download}
                    download="tesserarr-recovery-codes.txt"
                >
                    {t('account.codes.download')}
                </a>
            </div>
            <p class="tr-sub">{t('account.codes.keep')}</p>
        {:else if failed}
            <h2 id="h-codes-list" class="tr-panel-title">
                {t('account.codes.new_title')}
            </h2>
            <p class="tr-error" role="alert">
                {t('account.codes.load_failed')}
            </p>
            <button type="button" class="tr-button self-start" onclick={load}>
                {t('account.codes.retry')}
            </button>
        {:else}
            <h2 id="h-codes-list" class="tr-panel-title">
                {t('account.codes.state_title')}
            </h2>
            <p>{t('account.codes.left', { left: remaining, total })}</p>
            {#if lost}
                <p class="tr-error" role="alert">{t('account.codes.lost')}</p>
            {:else}
                <p class="tr-sub">{t('account.codes.shown_once')}</p>
            {/if}
        {/if}
        <Link href="/account" class="tr-button tr-button--primary self-start">
            {t('account.codes.done')}
        </Link>
    </section>
</div>
