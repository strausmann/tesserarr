<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import type { Snippet } from 'svelte';
    import ConfirmDialog from '@/components/account/ConfirmDialog.svelte';
    import DoorDialog from '@/components/DoorDialog.svelte';
    import Refusals from '@/components/Refusals.svelte';
    import { Toaster } from '@/components/ui/sonner';

    /**
     * A page that fills the screen and leaves the app frame out (the setup
     * wizard, Setup.dc.html): no sidebar, no top bar; the page brings its own
     * way out. It keeps what every page needs: the one confirmation dialog and
     * the toasts.
     */
    let { children }: { title?: string; children?: Snippet } = $props();
</script>

<main id="main" class="tr-focus" tabindex="-1">
    {@render children?.()}
</main>
<ConfirmDialog />
<DoorDialog />
<Toaster />
<Refusals />
