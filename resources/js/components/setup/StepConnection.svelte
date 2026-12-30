<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import {
        errorKey,
        testConnection,
        type ConnectionRow,
        type TestAnswer,
    } from '@/lib/connections';
    import { t } from '@/lib/i18n';
    import { withReturn } from '@/lib/setup';

    /**
     * The connection of a Plex or Syncthing step, with its test (the
     * "Verbindungstest" of Connection-Edit.dc.html): the state it was last
     * found in, a button that tests what is stored, and the answer. The test is
     * the one of the connection page (/api/v1/app/connections/{slug}/test, which
     * asks `connections.manage` itself); nothing is set up here. When the test
     * is over, `onTested` lets the wizard read the checklist again.
     */
    let {
        connection,
        primary = false,
        onTested,
    }: {
        connection: ConnectionRow;
        /** Whether the test is what the person should do next. */
        primary?: boolean;
        onTested: () => void;
    } = $props();

    let testing = $state(false);
    let failed = $state(false);
    let answer = $state<TestAnswer | null>(null);

    // The last test of the page, or what was found before the page opened.
    const shown = $derived(answer ?? connection);

    async function test(): Promise<void> {
        if (testing) {
            return;
        }
        testing = true;
        failed = false;
        const result = await testConnection(connection.slug);
        testing = false;
        if (result === 'throttled') {
            return;
        }
        if (result === null) {
            failed = true;

            return;
        }
        answer = result;
        onTested();
    }
</script>

<section
    class="tr-wizard-test"
    aria-labelledby="h-setup-test-{connection.slug}"
>
    <h3 id="h-setup-test-{connection.slug}" class="tr-wizard-subtitle">
        {t('connections.test_title')}
    </h3>
    <p class="tr-break"><strong>{connection.name}</strong></p>

    <div role="status" class="flex flex-col gap-1.5">
        {#if testing}
            <span class="tr-sub">{t('connections.testing')}</span>
        {:else if failed}
            <span class="tr-error">{t('connections.error.unreachable')}</span>
        {:else}
            <ConnectionState state={shown.state} />
            {#if shown.state === 'ok'}
                <span class="tr-sub">
                    {t('connections.version', {
                        version: shown.version ?? '–',
                    })}{shown.latency_ms !== null
                        ? ` · ${shown.latency_ms} ms`
                        : ''}
                </span>
            {:else if shown.state !== 'unchecked'}
                <span class="tr-error">{t(errorKey(shown))}</span>
            {/if}
        {/if}
    </div>

    <div class="tr-actions">
        <button
            type="button"
            class="tr-button {primary ? 'tr-button--primary' : ''}"
            onclick={test}
            disabled={testing}
        >
            {testing ? t('connections.testing') : t('connections.test')}
        </button>
        <Link
            href={withReturn(`/admin/connections/${connection.slug}`)}
            class="tr-button"
        >
            {t('setup.connection.open')}
        </Link>
    </div>
</section>
