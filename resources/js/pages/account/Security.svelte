<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { Passkeys } from '@laravel/passkeys';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { locale, t } from '@/lib/i18n';
    import { explainPasskeyError } from '@/lib/passkeys';

    /**
     * The security section of "My account" (Account.dc.html; K21). Task 11
     * brings the passkeys in: the list, "Passkey hinzufügen", and per passkey
     * a dialog to rename or remove it. Each of these changes asks for a fresh
     * second factor first (the dialog "Bestätigen"). The authenticator app and
     * the recovery codes stay on the security page until task 12 moves them
     * in; 16 adds the sign-in methods.
     */
    type Passkey = { id: number; name: string; created_at: string | null; last_used_at: string | null };
    let {
        security,
    }: { security: { passkeys: number; two_factor: boolean; passkey_list?: Passkey[] } } = $props();

    const list = $derived(security.passkey_list ?? []);
    const rpId = $derived((page.props as { passkeys?: { rp_id?: string } }).passkeys?.rp_id ?? '');

    let problem = $state('');
    let busy = $state(false);
    let editing = $state<Passkey | null>(null);
    let editOpen = $state(false);
    let newName = $state('');

    const when = (iso: string | null) => (iso === null ? '' : new Date(iso).toLocaleDateString(locale(), { dateStyle: 'medium' }));

    async function add(): Promise<void> {
        problem = '';
        if (!(await ensureConfirmed('add_passkey', t('confirmation.action.add_passkey')))) {
            return;
        }
        busy = true;
        try {
            await Passkeys.register({ name: t('redeem.passkey_name') });
            router.reload({ only: ['security'] });
        } catch (error) {
            problem = explainPasskeyError(error, rpId).message;
        } finally {
            busy = false;
        }
    }

    function edit(passkey: Passkey): void {
        editing = passkey;
        newName = passkey.name;
        editOpen = true;
    }

    async function rename(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        const target = editing;
        if (target === null || !(await ensureConfirmed('rename_passkey', t('confirmation.action.rename_passkey', { name: target.name })))) {
            return;
        }
        router.patch(`/user/passkeys/${target.id}`, { name: newName.trim() }, { preserveScroll: true, onSuccess: () => (editOpen = false) });
    }

    async function remove(): Promise<void> {
        const target = editing;
        if (target === null || !(await ensureConfirmed('remove_passkey', t('confirmation.action.remove_passkey', { name: target.name })))) {
            return;
        }
        router.delete(`/user/passkeys/${target.id}`, { preserveScroll: true, onSuccess: () => (editOpen = false) });
    }
</script>

<section aria-labelledby="h-passkeys" class="tr-panel">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="h-passkeys" class="tr-panel-title">{t('account.passkeys.title')}</h2>
        <button type="button" class="tr-button" disabled={busy} onclick={add}>{t('account.passkeys.add')}</button>
    </div>
    {#if list.length === 0}
        <p class="tr-sub">{t('account.passkeys.empty')}</p>
    {:else}
        <ul class="flex flex-col gap-2">
            {#each list as passkey (passkey.id)}
                <li>
                    <button
                        type="button"
                        class="tr-choice w-full"
                        aria-haspopup="dialog"
                        aria-label={t('account.passkeys.edit', { name: passkey.name })}
                        onclick={() => edit(passkey)}
                    >
                        <span class="font-bold">{passkey.name}</span>
                        <span class="tr-sub">
                            {t('account.passkeys.added', { date: when(passkey.created_at) })}{#if passkey.last_used_at} · {t('account.passkeys.used', { date: when(passkey.last_used_at) })}{/if}
                        </span>
                    </button>
                </li>
            {/each}
        </ul>
    {/if}
    {#if problem}
        <p class="tr-error" role="alert">{problem}</p>
    {/if}
</section>

<section aria-labelledby="h-security" class="tr-panel">
    <h2 id="h-security" class="tr-panel-title">{t('account.security.title')}</h2>
    <dl class="tr-email-state">
        <div>
            <dt class="tr-sub">{t('account.security.two_factor')}</dt>
            <dd>{t(security.two_factor ? 'account.security.on' : 'account.security.off')}</dd>
        </div>
    </dl>
    <Link href="/settings/security" class="tr-button self-start">{t('account.security.manage')}</Link>
</section>

<Dialog bind:open={editOpen} title={editing?.name ?? ''}>
    <form class="flex flex-col gap-4" onsubmit={rename}>
        <Field purpose="name" label={t('account.passkeys.name')} bind:value={newName} required hint={t('account.passkeys.name_hint')} />
        <button type="submit" class="tr-button tr-button--primary" disabled={newName.trim() === ''}>{t('account.passkeys.save_name')}</button>
    </form>
    <section aria-labelledby="h-passkey-danger" class="flex flex-col gap-2">
        <h3 id="h-passkey-danger" class="font-bold">{t('account.passkeys.danger')}</h3>
        <p class="tr-sub">{t('account.passkeys.danger_text')}</p>
        <button type="button" class="tr-button tr-button--danger self-start" onclick={remove}>{t('account.passkeys.remove')}</button>
    </section>
</Dialog>
