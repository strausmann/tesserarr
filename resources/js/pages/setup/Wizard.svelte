<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'setup.wizard_title' };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import PlexProposals from '@/components/media-shares/PlexProposals.svelte';
    import StepConnection from '@/components/setup/StepConnection.svelte';
    import { t } from '@/lib/i18n';
    import {
        applicable,
        canSkip,
        neighbours,
        percent,
        positionOf,
        shapeOfState,
        stepHref,
        withReturn,
        type Progress,
        type StepName,
        type StepRow,
    } from '@/lib/setup';

    /**
     * The guided setup (Setup.dc.html, Setup-Phone.dc.html, task 22a): the
     * steps of the first run one at a time, full screen. The step list is at
     * the left on a desktop and "Step 3 of 7" with a bar on a phone. Each
     * step opens the page that does it (with the way back to this wizard) or,
     * for a connection, embeds its test; "Skip" is only for an optional step,
     * "Continue later" leaves at any time. The server reads every state again
     * on each visit and resumes at the first open step; nothing is ticked here.
     */
    let {
        steps,
        plex_connections: plexConnections = [],
        current,
        progress,
        complete,
        dismissed,
    }: {
        steps: StepRow[];
        plex_connections?: { id: number; slug: string; name: string }[];
        current: StepName | null;
        progress: Progress;
        complete: boolean;
        dismissed: boolean;
    } = $props();

    const row = $derived(steps.find((s) => s.step === current) ?? null);
    const position = $derived(positionOf(steps, current));
    const around = $derived(neighbours(steps, current));
    const list = $derived(applicable(steps));
    const hasConnection = $derived(row?.connection != null);
    // What the person should do now: the step itself while it is open, the way on once it is not.
    const stepIsNext = $derived(row?.state === 'open' && row.allowed);
    const label = (state: StepRow['state']) => t(`setup.state.${state}`);

    let leaving = $state(false);

    function go(step: StepName | null): void {
        if (step === null || leaving) {
            return;
        }
        leaving = true;
        router.get(
            '/first-run',
            { step },
            { preserveScroll: false, onFinish: () => (leaving = false) },
        );
    }

    function skip(): void {
        if (row === null || leaving) {
            return;
        }
        leaving = true;
        router.post(
            `/first-run/steps/${row.step}/skip`,
            {},
            { onFinish: () => (leaving = false) },
        );
    }

    // A connection was tested: the checklist is read again, the page stays on this step.
    function tested(): void {
        router.reload({ only: ['steps', 'progress', 'complete'] });
    }

    function showCard(): void {
        router.delete('/first-run/card', { preserveScroll: true });
    }
</script>

{#snippet mark(state: StepRow['state'])}
    <span class="tr-state tr-state--{shapeOfState(state)}">
        <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true">
            {#if state === 'done'}
                <circle cx="6" cy="6" r="5" fill="currentColor" />
            {:else if state === 'skipped'}
                <path d="M6 1 L11 11 L1 11 Z" fill="currentColor" />
            {:else}
                <circle
                    cx="6"
                    cy="6"
                    r="4.5"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.5"
                />
            {/if}
        </svg>
        <span>{label(state)}</span>
    </span>
{/snippet}

<AppHead title={t('setup.wizard_title')} />

<div class="tr-wizard">
    <header class="tr-wizard-bar">
        <div class="min-w-0">
            <h1 class="tr-wizard-title">{t('setup.wizard_title')}</h1>
            <p class="tr-sub">
                {t('setup.card.progress', {
                    done: progress.done,
                    total: progress.total,
                })}
            </p>
        </div>
        <Link href="/dashboard" class="tr-button">{t('setup.close')}</Link>
    </header>

    <div class="tr-wizard-body">
        <nav class="tr-wizard-list" aria-label={t('setup.list')}>
            <ol>
                {#each list as s (s.step)}
                    <li>
                        <Link
                            href={stepHref(s.step)}
                            class="tr-wizard-step"
                            aria-current={
                                s.step === current ? 'step' : undefined
                            }
                        >
                            <span class="tr-wizard-step-title">
                                {t(`setup.step.${s.step}.title`)}
                            </span>
                            {@render mark(s.state)}
                        </Link>
                    </li>
                {/each}
            </ol>
        </nav>

        <div class="tr-wizard-main">
            <div class="tr-wizard-phone">
                {#if position}
                    <p class="tr-wizard-phone-count" aria-live="polite">
                        {t('setup.step_of', {
                            n: position.index,
                            total: position.total,
                        })}
                    </p>
                {/if}
                <div class="tr-progress" aria-hidden="true">
                    <span
                        class="tr-progress-bar"
                        style:width="{percent(progress)}%"
                    ></span>
                </div>
            </div>

            {#key current}
                {#if row}
                    <section
                        class="tr-panel tr-wizard-panel"
                        aria-labelledby="h-setup-step"
                    >
                        <div class="tr-panel-head">
                            <h2 id="h-setup-step" class="tr-panel-title">
                                {t(`setup.step.${row.step}.title`)}
                            </h2>
                            <span class="tr-tag">
                                {row.required
                                    ? t('setup.required')
                                    : t('setup.optional')}
                            </span>
                        </div>
                        <p class="tr-lead">
                            {t(`setup.step.${row.step}.lead`)}
                        </p>
                        {@render mark(row.state)}

                        {#if !row.allowed}
                            <p class="tr-note" role="note">
                                {t('setup.needs')}
                            </p>
                        {:else}
                            {#if row.connection}
                                <!-- Keyed by the connection: a result shown for one is never shown beside another. -->
                                {#key row.connection.slug}
                                    <StepConnection
                                        connection={row.connection}
                                        primary={stepIsNext}
                                        onTested={tested}
                                    />
                                {/key}
                            {/if}
                            {#if
                                row.step === 'media_share' &&
                                plexConnections.length > 0
                            }
                                <!-- The proposals of the Plex servers that answer, here in the step; the page is evaluated again after the import. -->
                                <PlexProposals
                                    connections={plexConnections}
                                    embedded
                                    oncreated={() =>
                                        router.reload({
                                            only: [
                                                'steps',
                                                'progress',
                                                'complete',
                                            ],
                                        })
                                    }
                                />
                            {/if}
                            <div class="tr-actions">
                                <Link
                                    href={withReturn(row.href)}
                                    class="tr-button {stepIsNext &&
                                    !hasConnection
                                        ? 'tr-button--primary'
                                        : ''}"
                                >
                                    {row.connection
                                        ? t('setup.connection.edit')
                                        : t(`setup.step.${row.step}.action`)}
                                </Link>
                            </div>
                        {/if}
                    </section>
                {:else}
                    <section
                        class="tr-panel tr-wizard-panel"
                        aria-labelledby="h-setup-done"
                    >
                        <h2 id="h-setup-done" class="tr-panel-title">
                            {complete
                                ? t('setup.complete.title')
                                : t('setup.nothing.title')}
                        </h2>
                        <p class="tr-lead">
                            {complete
                                ? t('setup.complete.body')
                                : t('setup.nothing.body')}
                        </p>
                    </section>
                {/if}
            {/key}

            {#if dismissed}
                <p class="tr-sub">
                    {t('setup.dismissed_note')}
                    <button
                        type="button"
                        class="tr-link-button"
                        onclick={showCard}
                    >
                        {t('setup.show_card')}
                    </button>
                </p>
            {/if}
        </div>
    </div>

    <footer class="tr-savebar tr-wizard-foot">
        <button
            type="button"
            class="tr-button"
            onclick={() => go(around.previous)}
            disabled={around.previous === null || leaving}
        >
            {t('setup.back')}
        </button>
        <Link href="/dashboard" class="tr-button tr-wizard-later">
            {t('setup.later')}
        </Link>
        {#if row && canSkip(row)}
            <button
                type="button"
                class="tr-button"
                onclick={skip}
                disabled={leaving}
            >
                {t('setup.skip')}
            </button>
        {/if}
        {#if around.next !== null}
            <button
                type="button"
                class="tr-button {stepIsNext ? '' : 'tr-button--primary'}"
                onclick={() => go(around.next)}
                disabled={leaving}
            >
                {t('setup.next')}
            </button>
        {:else}
            <Link
                href="/dashboard"
                class="tr-button {stepIsNext ? '' : 'tr-button--primary'}"
            >
                {t('setup.finish')}
            </Link>
        {/if}
    </footer>
</div>
