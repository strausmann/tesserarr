<script lang="ts">
    import type { Snippet } from 'svelte';

    let {
        title = '',
        children,
    }: {
        title?: string;
        children?: Snippet;
    } = $props();

    const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
    // The soft hyphens of a long title are for the layout; the tab, the history and a bookmark go without.
    const fullTitle = $derived(
        title ? `${title.replaceAll('\u00ad', '')} - ${appName}` : appName,
    );
</script>

<svelte:head>
    <title>{fullTitle}</title>
    {@render children?.()}
</svelte:head>
