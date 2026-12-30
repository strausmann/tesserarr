<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    /** What the removal takes with it (App\Accounts\AccountRemoval::preview). */
    export type RemovalPreview = {
        invitations: number;
        grants: number;
        passkeys: number;
        api_accesses: number;
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';

    /**
     * Removing an account (issue #284, ADR-0025): the button of the danger
     * zone and its question, which says what goes, what stays and how many
     * open invitations of the account are revoked. The removal then asks for
     * a fresh second factor.
     */
    let {
        userId,
        name,
        username,
        preview,
        confirm = ensureConfirmed,
    }: {
        userId: number;
        name: string;
        username: string;
        preview: RemovalPreview;
        confirm?: typeof ensureConfirmed;
    } = $props();

    let asking = $state(false);
    let sending = $state(false);

    async function remove(): Promise<void> {
        asking = false;
        if (
            !(await confirm(
                'remove_account',
                t('confirmation.action.remove_account'),
            ))
        ) {
            return;
        }
        sending = true;
        router.delete(`/users/${userId}`, {
            preserveScroll: true,
            onFinish: () => (sending = false),
        });
    }
</script>

<button
    type="button"
    class="tr-button tr-button--danger self-start"
    aria-haspopup="dialog"
    disabled={sending}
    onclick={() => (asking = true)}
>
    {t('users.remove.button')}
</button>

<Dialog
    open={asking}
    title={t('users.remove.title', { name })}
    onclose={() => (asking = false)}
>
    <p>{t('users.remove.gone', { name })}</p>
    <ul class="list-disc pl-5">
        <li>{t('users.remove.invitations', { count: preview.invitations })}</li>
        <li>{t('users.remove.grants', { count: preview.grants })}</li>
        <li>{t('users.remove.passkeys', { count: preview.passkeys })}</li>
        <li>{t('users.remove.accesses', { count: preview.api_accesses })}</li>
    </ul>
    <p>{t('users.remove.stays', { name: username })}</p>
    <p><strong>{t('users.remove.final')}</strong></p>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (asking = false)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={remove}
        >
            {t('users.remove.confirm')}
        </button>
    {/snippet}
</Dialog>
