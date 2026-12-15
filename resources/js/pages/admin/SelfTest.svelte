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
    import { locale, t } from '@/lib/i18n';
    import { checkKeys, countStates, type CheckRow, type CheckStatus } from '@/lib/selftest';

    // The self-test (Status.dc.html): the checks of `artisan tesserarr:selftest`, as the server ran them
    // when the page was opened. Nothing here changes anything; "Check again" asks the server once more.
    let { status, checks, checked_at }: { status: CheckStatus; checks: CheckRow[]; checked_at: string } = $props();

    let running = $state(false);
    const counts = $derived(countStates(checks));
    const checkedAt = $derived(new Intl.DateTimeFormat(locale(), { dateStyle: 'medium', timeStyle: 'medium' }).format(new Date(checked_at)));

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
        <button type="button" class="tr-button" onclick={again} disabled={running} aria-busy={running}>
            {running ? t('selftest.running') : t('selftest.run_again')}
        </button>
    </header>

    <section class="tr-panel flex flex-col gap-2" aria-labelledby="h-selftest-result" role="status" data-status={status}>
        <h2 id="h-selftest-result" class="tr-panel-title">{t('selftest.result')}</h2>
        <p><CheckState state={status} /></p>
        <p>{t(`selftest.status.${status}`)}</p>
        <p class="tr-sub">
            {t('selftest.summary_counts', { ok: counts.ok, warn: counts.warn, fail: counts.fail })}
            · {checkedAt}
        </p>
    </section>

    <section aria-labelledby="h-selftest-checks" class="flex flex-col gap-3">
        <h2 id="h-selftest-checks" class="tr-panel-title">{t('selftest.checks')}</h2>
        <div class="tr-table-wrap">
            <table class="tr-table" aria-label={t('selftest.checks')}>
                <thead>
                    <tr>
                        <th scope="col">{t('selftest.col.check')}</th>
                        <th scope="col">{t('selftest.col.state')}</th>
                        <th scope="col">{t('selftest.col.found')}</th>
                    </tr>
                </thead>
                <tbody>
                    {#each checks as check (check.id)}
                        {@const keys = checkKeys(check)}
                        <tr data-check={check.id} data-state={check.status}>
                            <th scope="row">{t(keys.title)}</th>
                            <td><CheckState state={check.status} /></td>
                            <td>{t(keys.message, check.params)}</td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
    </section>

    <p class="tr-sub">
        {t('selftest.cli_hint')}
        <Link href="/status" class="tr-row-link">{t('selftest.back')}</Link>
    </p>
</div>
