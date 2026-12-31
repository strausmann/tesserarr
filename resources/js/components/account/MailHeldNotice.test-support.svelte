<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import MailHeldNotice from './MailHeldNotice.svelte';

    // The page as the server changes it: the hold leaves the props while the notice stays mounted.
    let hold = $state<{ releasable: boolean } | null>({ releasable: true });
</script>

<button type="button" onclick={() => (hold = null)}>drop-hold</button>
<MailHeldNotice {hold} />
