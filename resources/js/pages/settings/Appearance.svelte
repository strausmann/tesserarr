<script lang="ts">
    import AppearanceTabs from '@/components/AppearanceTabs.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import Heading from '@/components/Heading.svelte';
    import LanguageChoice from '@/components/LanguageChoice.svelte';
    import { t } from '@/lib/i18n';
</script>

<AppHead title={t('preferences.appearance_title')} />

<h1 class="sr-only">{t('preferences.appearance_title')}</h1>

<div class="space-y-6">
    <Heading
        variant="small"
        title={t('preferences.appearance_title')}
        description={t('preferences.appearance_description')}
    />
    <AppearanceTabs />
    <LanguageChoice />
</div>
