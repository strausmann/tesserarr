<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { Passkeys } from '@laravel/passkeys';
    import { tick } from 'svelte';
    import TotpSetup from '@/components/account/TotpSetup.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { locale, t } from '@/lib/i18n';
    import { removeTotp } from '@/lib/mfa';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The security section of "My account" (Account.dc.html; K21). Task 11
     * brings the passkeys in: the list, "Passkey hinzufügen", and per passkey
     * a dialog to rename or remove it. Each of these changes asks for a fresh
     * second factor first (the dialog "Bestätigen"). Task 12 adds the
     * authenticator app (set up, set up anew, remove) and the recovery codes
     * (how many are left, a new set shown once), and says whether the account
     * needs a second factor; 16 adds the sign-in methods.
     */
    type Passkey = {
        id: number;
        name: string;
        created_at: string | null;
        last_used_at: string | null;
        /** Switched off as a way to sign in (ADR-0037); it still counts as a second factor. */
        off?: boolean;
    };
    type Security = {
        passkeys: number;
        two_factor: boolean;
        passkey_list?: Passkey[];
        two_factor_at?: string | null;
        recovery?: { remaining: number; exists: boolean; total: number };
        mfa?: { required: boolean; everybody: boolean };
    };
    let { security }: { security: Security } = $props();

    const recovery = $derived(
        security.recovery ?? { remaining: 0, exists: false, total: 10 },
    );
    const hasFactor = $derived(
        security.two_factor || (security.passkey_list ?? []).length > 0,
    );
    const mfaNote = $derived.by(() => {
        const mfa = security.mfa;
        if (!mfa?.required) {
            return '';
        }
        const by =
            security.two_factor && (security.passkey_list ?? []).length > 0
                ? 'both'
                : security.two_factor
                  ? 'totp'
                  : (security.passkey_list ?? []).length > 0
                    ? 'passkey'
                    : 'none';

        return `${t(mfa.everybody ? 'account.mfa.everybody' : 'account.mfa.administrative')} ${t(`account.mfa.by_${by}`)}`;
    });

    let totpOpen = $state(false);
    let totpReplace = $state(false);
    let totpProblem = $state('');
    let codesProblem = $state('');

    async function setUpTotp(replace: boolean): Promise<void> {
        totpProblem = '';
        if (
            !(await ensureConfirmed(
                'setup_totp',
                t(
                    replace
                        ? 'confirmation.action.replace_totp'
                        : 'confirmation.action.setup_totp',
                ),
            ))
        ) {
            return;
        }
        totpReplace = replace;
        totpOpen = true;
    }

    function totpDone(): void {
        // The first factor comes with recovery codes, shown once on their page.
        router.visit('/account/recovery-codes');
    }

    async function dropTotp(): Promise<void> {
        totpProblem = '';
        if (
            !(await ensureConfirmed(
                'remove_totp',
                t('confirmation.action.remove_totp'),
            ))
        ) {
            return;
        }
        const result = await removeTotp();
        if (result.ok) {
            router.reload({ only: ['security', 'ways'] });
        } else {
            totpProblem = result.message || t('account.totp.remove_failed');
        }
    }

    async function newCodes(): Promise<void> {
        codesProblem = '';
        if (
            !(await ensureConfirmed(
                'regenerate_recovery_codes',
                t('confirmation.action.regenerate_recovery_codes'),
            ))
        ) {
            return;
        }
        router.post(
            '/account/recovery-codes',
            {},
            {
                onError: (errors) =>
                    (codesProblem =
                        errors.recovery_codes ?? errors.confirmation ?? ''),
            },
        );
    }

    const list = $derived(security.passkey_list ?? []);
    const rpId = $derived(
        (page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '',
    );

    let problem = $state('');
    let busy = $state(false);
    let problemNote = $state<HTMLParagraphElement>();
    let editing = $state<Passkey | null>(null);
    let editOpen = $state(false);
    let nameProblem = $state('');
    let removeProblem = $state('');
    let nameNote = $state<HTMLParagraphElement>();
    let removeNote = $state<HTMLParagraphElement>();
    // A dialog on a short screen scrolls inside: the refusal is brought into its visible part.
    $effect(() => {
        if (nameProblem) {
            nameNote?.scrollIntoView?.({ block: 'nearest' });
        }
    });
    $effect(() => {
        if (removeProblem) {
            removeNote?.scrollIntoView?.({ block: 'nearest' });
        }
    });
    let newName = $state('');

    const when = (iso: string | null) =>
        iso === null
            ? ''
            : new Date(iso).toLocaleDateString(locale(), {
                  dateStyle: 'medium',
              });

    async function add(): Promise<void> {
        problem = '';
        if (
            !(await ensureConfirmed(
                'add_passkey',
                t('confirmation.action.add_passkey'),
            ))
        ) {
            return;
        }
        const hadFactor = hasFactor;
        busy = true;
        try {
            await Passkeys.register({ name: t('redeem.passkey_name') });
            // The first second factor comes with recovery codes, shown once on their page (Codex review).
            if (hadFactor) {
                router.reload({ only: ['security', 'ways'] });
            } else {
                router.visit('/account/recovery-codes');
            }
        } catch (error) {
            problem = explainPasskeyError(error, rpId).message;
            await tick();
            // The button may stand at the lower edge of the screen, or above an on-screen keyboard.
            problemNote?.scrollIntoView?.({ block: 'nearest' });
        } finally {
            busy = false;
        }
    }

    function edit(passkey: Passkey): void {
        editing = passkey;
        newName = passkey.name;
        nameProblem = '';
        removeProblem = '';
        editOpen = true;
    }

    async function rename(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        // Whatever is begun here takes both earlier refusals away.
        nameProblem = '';
        removeProblem = '';
        const target = editing;
        if (
            target === null ||
            !(await ensureConfirmed(
                'rename_passkey',
                t('confirmation.action.rename_passkey', { name: target.name }),
            ))
        ) {
            return;
        }
        router.patch(
            `/user/passkeys/${target.id}`,
            { name: newName.trim() },
            {
                preserveScroll: true,
                onSuccess: () => (editOpen = false),
                onError: (refused) =>
                    (nameProblem = refused.name ?? refused.confirmation ?? ''),
            },
        );
    }

    async function remove(): Promise<void> {
        nameProblem = '';
        removeProblem = '';
        const target = editing;
        if (
            target === null ||
            !(await ensureConfirmed(
                'remove_passkey',
                t('confirmation.action.remove_passkey', { name: target.name }),
            ))
        ) {
            return;
        }
        router.delete(`/user/passkeys/${target.id}`, {
            preserveScroll: true,
            onSuccess: () => (editOpen = false),
            // Said at the button that asked, in the dialog: the page behind it cannot be reached while it is open.
            onError: (refused) =>
                (removeProblem =
                    refused.login_method ?? refused.confirmation ?? ''),
        });
    }
</script>

{#if mfaNote}
    <p class="tr-sub" data-testid="mfa-note">{mfaNote}</p>
{/if}

<section aria-labelledby="h-passkeys" class="tr-panel">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="h-passkeys" class="tr-panel-title">
            {t('account.passkeys.title')}
        </h2>
        <button type="button" class="tr-button" disabled={busy} onclick={add}>
            {t('account.passkeys.add')}
        </button>
    </div>
    <!-- At the button that asked, not under a list that can be longer than the screen. -->
    {#if problem}
        <p bind:this={problemNote} class="tr-error" role="alert">{problem}</p>
    {/if}
    {#if list.length === 0}
        <p class="tr-sub">{t('account.passkeys.empty')}</p>
    {:else}
        <ul class="flex flex-col gap-2">
            {#each list as passkey (passkey.id)}
                <li>
                    <button
                        type="button"
                        class="tr-card-choice w-full"
                        aria-haspopup="dialog"
                        aria-label={t('account.passkeys.edit', {
                            name: passkey.name,
                        })}
                        onclick={() => edit(passkey)}
                    >
                        <span class="font-bold">{passkey.name}</span>
                        {#if passkey.off}
                            <span class="tr-tag">
                                {t('account.passkeys.off')}
                            </span>
                        {/if}
                        <span class="tr-sub">
                            {t('account.passkeys.added', {
                                date: when(passkey.created_at),
                            })}{#if passkey.last_used_at}
                                {' · '}
                                {t('account.passkeys.used', {
                                    date: when(passkey.last_used_at),
                                })}
                            {/if}
                        </span>
                    </button>
                </li>
            {/each}
        </ul>
    {/if}
</section>

<section aria-labelledby="h-totp" class="tr-panel">
    <h2 id="h-totp" class="tr-panel-title">{t('account.totp.title')}</h2>
    {#if security.two_factor}
        <p>
            {t('account.totp.since', {
                date: when(security.two_factor_at ?? null),
            })}
        </p>
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                class="tr-button"
                aria-haspopup="dialog"
                onclick={() => setUpTotp(true)}
            >
                {t('account.totp.replace')}
            </button>
            <button
                type="button"
                class="tr-button tr-button--danger"
                onclick={dropTotp}
            >
                {t('account.totp.remove')}
            </button>
        </div>
    {:else}
        <p class="tr-sub">{t('account.totp.none')}</p>
        <button
            type="button"
            class="tr-button self-start"
            aria-haspopup="dialog"
            onclick={() => setUpTotp(false)}
        >
            {t('account.totp.setup')}
        </button>
    {/if}
    {#if totpProblem}
        <p class="tr-error" role="alert">{totpProblem}</p>
    {/if}
</section>

<section aria-labelledby="h-codes" class="tr-panel">
    <h2 id="h-codes" class="tr-panel-title">{t('account.codes.title')}</h2>
    {#if recovery.exists}
        <p>
            {t('account.codes.left', {
                left: recovery.remaining,
                total: recovery.total,
            })}
        </p>
    {:else}
        <p>{t('account.codes.none')}</p>
    {/if}
    <p class="tr-sub">
        {t(hasFactor ? 'account.codes.hint' : 'account.codes.need_factor')}
    </p>
    <button
        type="button"
        class="tr-button self-start"
        disabled={!hasFactor}
        onclick={newCodes}
    >
        {t('account.codes.new')}
    </button>
    {#if codesProblem}
        <p class="tr-error" role="alert">{codesProblem}</p>
    {/if}
</section>

<section aria-labelledby="h-security" class="tr-panel">
    <h2 id="h-security" class="tr-panel-title">
        {t('account.password.title')}
    </h2>
    <Link href="/settings/security" class="tr-button self-start">
        {t('account.password.manage')}
    </Link>
</section>

<TotpSetup bind:open={totpOpen} replace={totpReplace} ondone={totpDone} />

<Dialog bind:open={editOpen} title={editing?.name ?? ''}>
    <form class="flex flex-col gap-4" onsubmit={rename}>
        <Field
            purpose="name"
            label={t('account.passkeys.name')}
            bind:value={newName}
            required
            hint={t('account.passkeys.name_hint')}
        />
        <button
            type="submit"
            class="tr-button tr-button--primary"
            disabled={newName.trim() === ''}
        >
            {t('account.passkeys.save_name')}
        </button>
        {#if nameProblem}
            <p bind:this={nameNote} class="tr-error" role="alert">
                {nameProblem}
            </p>
        {/if}
    </form>
    <section aria-labelledby="h-passkey-danger" class="flex flex-col gap-2">
        <h3 id="h-passkey-danger" class="font-bold">
            {t('account.passkeys.danger')}
        </h3>
        <p class="tr-sub">{t('account.passkeys.danger_text')}</p>
        <button
            type="button"
            class="tr-button tr-button--danger self-start"
            onclick={remove}
        >
            {t('account.passkeys.remove')}
        </button>
        {#if removeProblem}
            <p bind:this={removeNote} class="tr-error" role="alert">
                {removeProblem}
            </p>
        {/if}
    </section>
</Dialog>
