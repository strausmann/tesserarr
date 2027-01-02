<script lang="ts">
    import { Form } from '@inertiajs/svelte';
    import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
    import AppHead from '@/components/AppHead.svelte';
    import Heading from '@/components/Heading.svelte';
    import InputError from '@/components/InputError.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import { Button } from '@/components/ui/button';
    import { Label } from '@/components/ui/label';
    import { confirmBeforeSubmit } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';

    // Changing the password needs a fresh second factor (task 11): the first
    // click asks for it, then the form is sent.
    const confirmPassword = confirmBeforeSubmit('change_password', () =>
        t('confirmation.action.change_password'),
    );

    // Without a password yet (an account made with a passkey) the form sets the first one (task review M4).
    let {
        passwordRules,
        hasPassword = true,
    }: { passwordRules: string; hasPassword?: boolean } = $props();
</script>

<AppHead title={t('preferences.security_title')} />

<h1 class="sr-only">{t('preferences.security_title')}</h1>

<div class="space-y-6">
    <Heading
        variant="small"
        title={t('preferences.password_title')}
        description={t('preferences.password_description')}
    />

    <Form
        {...SecurityController.update.form()}
        class="space-y-6"
        options={{ preserveScroll: true }}
        resetOnSuccess
        resetOnError={['password', 'password_confirmation', 'current_password']}
    >
        {#snippet children({ errors, processing })}
            {#if hasPassword}
                <div class="grid gap-2">
                    <Label for="current_password">
                        {t('preferences.current_password')}
                    </Label>
                    <PasswordInput
                        id="current_password"
                        name="current_password"
                        class="mt-1 block w-full"
                        autocomplete="current-password"
                        placeholder={t('preferences.current_password')}
                        aria-invalid={
                            errors.current_password ? 'true' : undefined
                        }
                        aria-describedby={
                            errors.current_password
                                ? 'current-password-error'
                                : undefined
                        }
                    />
                    <InputError
                        id="current-password-error"
                        message={errors.current_password}
                    />
                </div>
            {/if}

            <div class="grid gap-2">
                <Label for="password">{t('preferences.new_password')}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    placeholder={t('preferences.new_password')}
                    passwordrules={passwordRules}
                    aria-invalid={errors.password ? 'true' : undefined}
                    aria-describedby={
                        errors.password ? 'password-error' : undefined
                    }
                />
                <InputError id="password-error" message={errors.password} />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">
                    {t('preferences.confirm_password')}
                </Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    placeholder={t('preferences.confirm_password')}
                    passwordrules={passwordRules}
                    aria-invalid={
                        errors.password_confirmation ? 'true' : undefined
                    }
                    aria-describedby={
                        errors.password_confirmation
                            ? 'password-confirmation-error'
                            : undefined
                    }
                />
                <InputError
                    id="password-confirmation-error"
                    message={errors.password_confirmation}
                />
            </div>

            <div class="flex items-center gap-4">
                <Button
                    type="submit"
                    disabled={processing}
                    data-test="update-password-button"
                    onclick={confirmPassword}
                >
                    {t('common.save')}
                </Button>
            </div>
        {/snippet}
    </Form>
</div>

<!-- Passkeys, the authenticator app and the recovery codes are managed on "My account" (tasks 11 and 12, Account.dc.html). -->
