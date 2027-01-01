<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { onDestroy, tick } from 'svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { clearKeyRefusal, keyRefusal } from '@/lib/key-refusal.svelte';
    import { t } from '@/lib/i18n';

    /**
     * Unencrypted mail to the account is held back after a restore (ADR-0034).
     * The way out is a PGP key in the section below, or going on without one,
     * confirmed like removing a key. That is offered only where it lets mail out
     * (`releasable`, WithoutKeyPolicy); else only a key helps.
     * Always mounted, so that the answer to going on has a place for the focus.
     */
    let { hold }: { hold: { releasable: boolean } | null } = $props();

    let asking = $state(false);
    let busy = $state(false);
    let released = $state(false);
    let confirmButton = $state<HTMLButtonElement>();
    let releaseButton = $state<HTMLButtonElement>();
    let message = $state<HTMLParagraphElement>();
    // A release the server refused for want of a confirmation is said where it was asked for.
    let refusalNote = $state<HTMLParagraphElement>();
    onDestroy(clearKeyRefusal);

    function toKeyField(): void {
        document.getElementById('pgp-key')?.focus();
    }

    async function ask(value: boolean): Promise<void> {
        if (value) {
            clearKeyRefusal();
        }
        asking = value;
        await tick();
        (value ? confirmButton : releaseButton)?.focus();
    }

    async function release(): Promise<void> {
        clearKeyRefusal();
        if (
            !(await ensureConfirmed(
                'pgp_key',
                t('confirmation.action.pgp_hold_release'),
            ))
        ) {
            return;
        }
        busy = true;
        router.delete('/account/pgp-key/hold', {
            preserveScroll: true,
            onSuccess: async () => {
                released = true;
                await tick();
                message?.focus();
            },
            onError: (refused) => {
                keyRefusal.at = 'release';
                keyRefusal.message = refused.confirmation ?? '';
            },
            onFinish: async () => {
                busy = false;
                asking = false;
                if (keyRefusal.at === 'release') {
                    await tick();
                    releaseButton?.focus({ preventScroll: true });
                    refusalNote?.scrollIntoView?.({ block: 'nearest' });
                }
            },
        });
    }
</script>

{#if hold}
    <section aria-labelledby="h-mail-hold" class="tr-note flex flex-col gap-3">
        <h2 id="h-mail-hold" class="m-0 font-bold">
            {t('account.pgp.hold.title')}
        </h2>
        <p class="m-0">{t('account.pgp.hold.reason')}</p>
        {#if !hold.releasable}
            <p class="m-0">{t('account.pgp.hold.withheld')}</p>
        {/if}
        <div class="tr-actions">
            <button
                type="button"
                class="tr-button tr-button--primary"
                onclick={toKeyField}
            >
                {t('account.pgp.hold.store')}
            </button>
            {#if hold.releasable}
                {#if asking}
                    <button
                        type="button"
                        class="tr-button tr-button--danger"
                        disabled={busy}
                        bind:this={confirmButton}
                        onclick={release}
                    >
                        {t('account.pgp.hold.release_confirm')}
                    </button>
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => ask(false)}
                    >
                        {t('account.pgp.cancel')}
                    </button>
                {:else}
                    <button
                        type="button"
                        class="tr-button"
                        bind:this={releaseButton}
                        onclick={() => ask(true)}
                    >
                        {t('account.pgp.hold.release')}
                    </button>
                {/if}
            {/if}
        </div>
    </section>
{:else if released}
    <p class="tr-note" role="status" tabindex="-1" bind:this={message}>
        {t('account.pgp.hold.released')}
    </p>
{/if}

<!-- Outside the block above: the hold may be gone by the time the answer is here. -->
{#if keyRefusal.at === 'release' && keyRefusal.message}
    <p bind:this={refusalNote} class="tr-error" role="alert">
        {keyRefusal.message}
    </p>
{/if}
