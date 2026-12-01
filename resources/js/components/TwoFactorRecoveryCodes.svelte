<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import Eye from '@lucide/svelte/icons/eye';
    import EyeOff from '@lucide/svelte/icons/eye-off';
    import LockKeyhole from '@lucide/svelte/icons/lock-keyhole';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import { tick } from 'svelte';
    import AlertError from '@/components/AlertError.svelte';
    import { Button } from '@/components/ui/button';
    import {
        Card,
        CardContent,
        CardDescription,
        CardHeader,
        CardTitle,
    } from '@/components/ui/card';
    import { twoFactorAuthState } from '@/lib/twoFactorAuth.svelte';
    import { regenerateRecoveryCodes } from '@/routes/two-factor';

    const twoFactorAuth = twoFactorAuthState();
    let isRecoveryCodesVisible = $state(false);
    let recoveryCodeSectionRef = $state<HTMLDivElement | undefined>();

    // Task 11: codes are shown only as new ones, after a fresh second factor
    // (regenerate_recovery_codes); task 12 replaces these codes with its own.
    async function showNewCodes(): Promise<void> {
        if (!(await ensureConfirmed('regenerate_recovery_codes', t('confirmation.action.regenerate_recovery_codes')))) {
            return;
        }
        router.post(regenerateRecoveryCodes.url(), {}, {
            preserveScroll: true,
            onSuccess: async () => {
                await twoFactorAuth.fetchRecoveryCodes();
                isRecoveryCodesVisible = true;
            },
        });
    }

    async function toggleRecoveryCodesVisibility() {
        if (!isRecoveryCodesVisible && !twoFactorAuth.state.recoveryCodesList.length) {
            await showNewCodes();

            return;
        }

        isRecoveryCodesVisible = !isRecoveryCodesVisible;

        if (isRecoveryCodesVisible) {
            await tick();
            recoveryCodeSectionRef?.scrollIntoView({ behavior: 'smooth' });
        }
    }

</script>

<Card class="w-full">
    <CardHeader>
        <CardTitle class="flex gap-3">
            <LockKeyhole class="size-4" />2FA recovery codes
        </CardTitle>
        <CardDescription>
            Recovery codes let you regain access if you lose your 2FA device.
            Store them in a secure password manager.
        </CardDescription>
    </CardHeader>
    <CardContent>
        <div
            class="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between"
        >
            <Button onclick={toggleRecoveryCodesVisibility} class="w-fit">
                {#if isRecoveryCodesVisible}
                    <EyeOff class="size-4" />
                {:else}
                    <Eye class="size-4" />
                {/if}
                {isRecoveryCodesVisible ? 'Hide' : 'View'} recovery codes
            </Button>

            {#if isRecoveryCodesVisible && twoFactorAuth.state.recoveryCodesList.length}
                <Button variant="secondary" type="button" onclick={showNewCodes}>
                    <RefreshCw class="size-4" /> Regenerate codes
                </Button>
            {/if}
        </div>
        <div
            class="relative overflow-hidden transition-all duration-300 {isRecoveryCodesVisible
                ? 'h-auto opacity-100'
                : 'h-0 opacity-0'}"
        >
            {#if twoFactorAuth.state.errors.length}
                <div class="mt-6">
                    <AlertError errors={twoFactorAuth.state.errors} />
                </div>
            {:else}
                <div class="mt-3 space-y-3">
                    <div
                        bind:this={recoveryCodeSectionRef}
                        class="grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm"
                    >
                        {#if !twoFactorAuth.state.recoveryCodesList.length}
                            <div class="space-y-2">
                                {#each { length: 8 } as _, n (n)}
                                    <div
                                        class="h-4 animate-pulse rounded bg-muted-foreground/20"
                                    ></div>
                                {/each}
                            </div>
                        {:else}
                            {#each twoFactorAuth.state.recoveryCodesList as code, index (index)}
                                <div>{code}</div>
                            {/each}
                        {/if}
                    </div>
                    <p class="text-xs text-muted-foreground select-none">
                        Each recovery code can be used once to access your
                        account and will be removed after use. If you need more,
                        click <span class="font-bold">Regenerate codes</span> above.
                    </p>
                </div>
            {/if}
        </div>
    </CardContent>
</Card>
