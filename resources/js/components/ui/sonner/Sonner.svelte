<script lang="ts">
    import { t } from '@/lib/i18n';
    import { themeState } from '@/lib/theme.svelte';
    import { Toaster as SonnerPrimitive, type ToasterProps } from 'svelte-sonner';

    let { ...restProps }: ToasterProps = $props();

    const { appearance } = themeState();
</script>

<SonnerPrimitive
    theme={appearance.value}
    class="toaster group"
    position="bottom-right"
    containerAriaLabel={t('toast.region')}
    closeButtonAriaLabel={t('toast.close')}
    style="--normal-bg: var(--popover); --normal-text: var(--popover-foreground); --normal-border: var(--border);"
    {...restProps}
/>
