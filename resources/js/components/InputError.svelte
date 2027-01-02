<script lang="ts">
    let {
        message = '',
        class: className = '',
        id = undefined,
    }: {
        message?: string;
        class?: string;
        /** For the field's `aria-describedby`, next to its `aria-invalid` (lib/refusals.ts). */
        id?: string;
    } = $props();
</script>

{#if message}
    <div class={className}>
        <p {id} class="text-sm text-red-600 dark:text-red-500">{message}</p>
    </div>
{/if}
