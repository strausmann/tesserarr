<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';

    /**
     * Mail to the account is held back after a restore (ADR-0034). The way out
     * is a PGP key in the section below, or going on without one, which lets
     * mail go out unencrypted and is confirmed like removing a key. Where the
     * instance mails no account without a key (`withheld`), only a key helps.
     */
    let { withheld }: { withheld: boolean } = $props();

    let asking = $state(false);
    let busy = $state(false);

    function toKeyField(): void {
        document.getElementById('pgp-key')?.focus();
    }

    async function release(): Promise<void> {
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
            onFinish: () => {
                busy = false;
                asking = false;
            },
        });
    }
</script>

<section aria-labelledby="h-mail-hold" class="tr-note flex flex-col gap-3">
    <h2 id="h-mail-hold" class="m-0 font-bold">
        {t('account.pgp.hold.title')}
    </h2>
    <p class="m-0">{t('account.pgp.hold.reason')}</p>
    {#if withheld}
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
        {#if !withheld}
            {#if asking}
                <button
                    type="button"
                    class="tr-button tr-button--danger"
                    disabled={busy}
                    onclick={release}
                >
                    {t('account.pgp.hold.release_confirm')}
                </button>
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => (asking = false)}
                >
                    {t('account.pgp.cancel')}
                </button>
            {:else}
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => (asking = true)}
                >
                    {t('account.pgp.hold.release')}
                </button>
            {/if}
        {/if}
    </div>
</section>
