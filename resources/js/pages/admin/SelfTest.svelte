<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'selftest.title' };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import CheckState from '@/components/CheckState.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { locale, t } from '@/lib/i18n';
    import {
        checkKeys,
        countStates,
        type CheckRow,
        type CheckStatus,
    } from '@/lib/selftest';

    // The self-test (Status.dc.html): the checks of `artisan tesserarr:selftest`, as the server ran them
    // when the page was opened. Nothing here changes anything; "Check again" asks the server once more.
    let {
        status,
        checks,
        checked_at,
    }: { status: CheckStatus; checks: CheckRow[]; checked_at: string } =
        $props();

    const columns = $derived<DataColumn[]>([
        { key: 'state', header: t('selftest.col.state') },
        { key: 'found', header: t('selftest.col.found') },
    ]);

    let running = $state(false);
    const counts = $derived(countStates(checks));
    const checkedAt = $derived(
        new Intl.DateTimeFormat(locale(), {
            dateStyle: 'medium',
            timeStyle: 'medium',
        }).format(new Date(checked_at)),
    );

    function again(): void {
        if (running) {
            return;
        }
        running = true;
        router.reload({ onFinish: () => (running = false) });
    }
</script>

<AppHead title={t('selftest.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('selftest.title')}</h1>
            <p class="tr-lead">{t('selftest.lead')}</p>
        </div>
        <button
            type="button"
            class="tr-button"
            onclick={again}
            disabled={running}
            aria-busy={running}
        >
            {running ? t('selftest.running') : t('selftest.run_again')}
        </button>
    </header>

    <section
        class="tr-panel flex flex-col gap-2"
        aria-labelledby="h-selftest-result"
        role="status"
        data-status={status}
    >
        <h2 id="h-selftest-result" class="tr-panel-title">
            {t('selftest.result')}
        </h2>
        <p><CheckState state={status} /></p>
        <p>{t(`selftest.status.${status}`)}</p>
        <p class="tr-sub">
            {t('selftest.summary_counts', {
                ok: counts.ok,
                warn: counts.warn,
                fail: counts.fail,
            })}
            · {checkedAt}
        </p>
    </section>

    <section aria-labelledby="h-selftest-checks" class="flex flex-col gap-3">
        <h2 id="h-selftest-checks" class="tr-panel-title">
            {t('selftest.checks')}
        </h2>
        <DataList
            label={t('selftest.checks')}
            rows={checks}
            rowKey={(check) => check.id}
            {columns}
            titleHeader={t('selftest.col.check')}
            rowAttrs={(check) => ({
                'data-check': check.id,
                'data-state': check.status,
            })}
        >
            {#snippet title(check)}
                {t(checkKeys(check).title)}
            {/snippet}
            {#snippet cell(check, column)}
                {#if column.key === 'state'}
                    <CheckState state={check.status} />
                {:else}
                    {t(checkKeys(check).message, check.params)}
                {/if}
            {/snippet}
        </DataList>
    </section>

    <p class="tr-sub">
        {t('selftest.cli_hint')}
        <Link href="/status" class="tr-row-link">{t('selftest.back')}</Link>
    </p>
</div>
