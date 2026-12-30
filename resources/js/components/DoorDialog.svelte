<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import Dialog from '@/components/ui/Dialog.svelte';
    import { closeDoor, door } from '@/lib/door.svelte';
    import { t } from '@/lib/i18n';
    import { reload } from '@/lib/reload';

    // "Second factor needed" on an open page (lib/door.svelte.ts). The focus starts on "Later": somebody typing
    // when the dialog opens does not leave the page with their next Enter.
</script>

<Dialog
    bind:open={() => door.next !== null, closeDoor}
    title={t('mfa.door.title')}
    initialFocus="[data-door-later]"
>
    <p>{t('mfa.door.lead')}</p>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            data-door-later
            onclick={closeDoor}
        >
            {t('mfa.door.later')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--primary"
            onclick={reload}
        >
            {t('mfa.door.continue')}
        </button>
    {/snippet}
</Dialog>
