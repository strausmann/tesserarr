<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { useSearch, type SearchSource } from '@/lib/search-bar.svelte';

    // A page that reports its search to the top bar, as Catalog.svelte and Status.svelte do (tests of the frame).
    let { source }: { source: SearchSource } = $props();

    // svelte-ignore state_referenced_locally
    useSearch(() => source);
</script>

<div id="search-page"></div>
