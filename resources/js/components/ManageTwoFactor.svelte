<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import { onDestroy } from 'svelte';
    import Heading from '@/components/Heading.svelte';
    import TwoFactorRecoveryCodes from '@/components/TwoFactorRecoveryCodes.svelte';
    import TwoFactorSetupModal from '@/components/TwoFactorSetupModal.svelte';
    import { Button } from '@/components/ui/button';
    import { twoFactorAuthState } from '@/lib/twoFactorAuth.svelte';
    import { disable, enable } from '@/routes/two-factor';

    export type Props = {
        canManageTwoFactor?: boolean;
        requiresConfirmation?: boolean;
        twoFactorEnabled?: boolean;
    };

    let {
        canManageTwoFactor = false,
        requiresConfirmation = false,
        twoFactorEnabled = false,
    }: Props = $props();

    const twoFactorAuth = twoFactorAuthState();
    let showSetupModal = $state(false);

    onDestroy(() => twoFactorAuth.clearTwoFactorAuthData());

    // Setting up and removing TOTP need a fresh second factor (task 11).
    let processing = $state(false);
    async function start(): Promise<void> {
        if (!(await ensureConfirmed('setup_totp', t('confirmation.action.setup_totp')))) {
            return;
        }
        processing = true;
        router.post(enable.url(), {}, { preserveScroll: true, onSuccess: () => (showSetupModal = true), onFinish: () => (processing = false) });
    }
    async function stop(): Promise<void> {
        if (!(await ensureConfirmed('remove_totp', t('confirmation.action.remove_totp')))) {
            return;
        }
        processing = true;
        router.delete(disable.url(), { preserveScroll: true, onFinish: () => (processing = false) });
    }
</script>

{#if canManageTwoFactor}
    <div class="space-y-6">
        <Heading
            variant="small"
            title="Two-factor authentication"
            description="Manage your two-factor authentication settings"
        />

        {#if !twoFactorEnabled}
            <div class="flex flex-col items-start justify-start space-y-4">
                <p class="text-muted-foreground text-sm">
                    When you enable two-factor authentication, you will be
                    prompted for a secure pin during login. This pin can be
                    retrieved from a TOTP-supported application on your phone.
                </p>

                <div>
                    {#if twoFactorAuth.hasSetupData()}
                        <Button onclick={() => (showSetupModal = true)}>
                            <ShieldCheck class="size-4" />Continue setup
                        </Button>
                    {:else}
                        <Button type="button" disabled={processing} onclick={start}>
                            Enable 2FA
                        </Button>
                    {/if}
                </div>
            </div>
        {:else}
            <div class="flex flex-col items-start justify-start space-y-4">
                <p class="text-muted-foreground text-sm">
                    You will be prompted for a secure, random pin during login,
                    which you can retrieve from the TOTP-supported application
                    on your phone.
                </p>

                <div class="relative inline">
                    <Button variant="destructive" type="button" disabled={processing} onclick={stop}>
                        Disable 2FA
                    </Button>
                </div>

                <TwoFactorRecoveryCodes />
            </div>
        {/if}

        <TwoFactorSetupModal
            bind:isOpen={showSetupModal}
            {requiresConfirmation}
            {twoFactorEnabled}
        />
    </div>
{/if}
