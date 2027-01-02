<script lang="ts">
    import { Form, page } from '@inertiajs/svelte';
    import { untrack } from 'svelte';
    import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
    import AppHead from '@/components/AppHead.svelte';
    import Heading from '@/components/Heading.svelte';
    import InputError from '@/components/InputError.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { Label } from '@/components/ui/label';
    import { t } from '@/lib/i18n';

    const user = $derived(page.props.auth.user);

    // What is in the fields is the person's until it is saved: a refusal or a
    // failed request brings the account again from the server, and that must
    // not put the old values back over what was typed.
    let username = $state(untrack(() => user.username));
    let displayName = $state(untrack(() => user.display_name ?? ''));

    /** Saved: the fields show what the server made of the input. */
    function saved(): void {
        username = user.username;
        displayName = user.display_name ?? '';
    }
</script>

<AppHead title={t('preferences.profile_title')} />

<h1 class="sr-only">{t('preferences.profile_title')}</h1>

<div class="flex flex-col space-y-6">
    <Heading
        variant="small"
        title={t('preferences.profile')}
        description={t('profile.description')}
    />

    <Form
        {...ProfileController.update.form()}
        class="space-y-6"
        options={{ preserveScroll: true }}
        onSuccess={saved}
    >
        {#snippet children({ errors, processing })}
            <div class="grid gap-2">
                <Label for="username">{t('profile.username')}</Label>
                <Input
                    id="username"
                    name="username"
                    class="mt-1 block w-full"
                    bind:value={username}
                    required
                    autocomplete="username"
                    autocapitalize="none"
                    spellcheck={false}
                    aria-invalid={errors.username ? 'true' : undefined}
                    aria-describedby={
                        errors.username ? 'username-error' : undefined
                    }
                />
                <p class="text-sm text-ink-2">{t('profile.username.hint')}</p>
                <InputError
                    id="username-error"
                    class="mt-2"
                    message={errors.username}
                />
            </div>

            <div class="grid gap-2">
                <Label for="display_name">{t('profile.display_name')}</Label>
                <Input
                    id="display_name"
                    name="display_name"
                    class="mt-1 block w-full"
                    bind:value={displayName}
                    autocomplete="name"
                    aria-invalid={errors.display_name ? 'true' : undefined}
                    aria-describedby={
                        errors.display_name ? 'display-name-error' : undefined
                    }
                />
                <InputError
                    id="display-name-error"
                    class="mt-2"
                    message={errors.display_name}
                />
            </div>

            <div class="flex items-center gap-4">
                <Button
                    type="submit"
                    disabled={processing}
                    data-test="update-profile-button"
                >
                    {t('common.save')}
                </Button>
            </div>
        {/snippet}
    </Form>
</div>
