<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { onDestroy, tick } from 'svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { clearKeyRefusal, keyRefusal } from '@/lib/key-refusal.svelte';
    import { t } from '@/lib/i18n';
    import { fingerprintGroups, looksLikePublicKey } from '@/lib/pgp';

    /**
     * The own PGP public key (task 10a, pre-flight K21): mail to the account
     * (a recovery link, a confirmation link) is encrypted to it. The key holds
     * the address, so the server never sends it back; the section shows its
     * fingerprint, in groups of four, to compare with the key in the mail
     * program, and a warning when the stored key stopped encrypting
     * (expired, revoked): mail to the account is then not sent at all.
     */
    let {
        fingerprint,
        status = null,
    }: { fingerprint: string | null; status?: string | null } = $props();

    /** The warning for a key that no longer encrypts, or null while it does. */
    const stateNotice = $derived(
        status === null || status === 'usable'
            ? null
            : status === 'expired' || status === 'revoked'
              ? `account.pgp.state.${status}`
              : status === 'unchecked'
                ? 'account.pgp.state.unchecked'
                : 'account.pgp.state.unusable',
    );
    /** A stored key has a state, also while its fingerprint is not known. */
    const stored = $derived(fingerprint !== null || status !== null);

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );
    let armored = $state('');
    let busy = $state(false);
    let confirmRemove = $state(false);
    let confirmButton = $state<HTMLButtonElement>();
    let removeButton = $state<HTMLButtonElement>();
    // A change the server refused for want of a confirmation is said where it was asked for.
    let saveNote = $state<HTMLParagraphElement>();
    let removeNote = $state<HTMLParagraphElement>();
    onDestroy(clearKeyRefusal);

    /** The focus follows the question and comes back when it is taken back. */
    async function ask(value: boolean): Promise<void> {
        if (value) {
            clearKeyRefusal();
        }
        confirmRemove = value;
        await tick();
        (value ? confirmButton : removeButton)?.focus();
    }
    const plausible = $derived(looksLikePublicKey(armored));

    // The key decides whether mail to the account is encrypted: a fresh
    // second factor for each change (task 11).
    async function save(): Promise<void> {
        clearKeyRefusal();
        if (
            !(await ensureConfirmed(
                'pgp_key',
                t('confirmation.action.pgp_key'),
            ))
        ) {
            return;
        }
        busy = true;
        router.put(
            '/account/pgp-key',
            { pgp_public_key: armored },
            {
                preserveScroll: true,
                onSuccess: () => (armored = ''),
                onError: (refused) => {
                    keyRefusal.at = 'save';
                    keyRefusal.message = refused.confirmation ?? '';
                },
                onFinish: async () => {
                    busy = false;
                    if (keyRefusal.at === 'save') {
                        await tick();
                        saveNote?.scrollIntoView?.({ block: 'nearest' });
                    }
                },
            },
        );
    }

    async function remove(): Promise<void> {
        clearKeyRefusal();
        if (
            !(await ensureConfirmed(
                'pgp_key',
                t('confirmation.action.pgp_key_remove'),
            ))
        ) {
            return;
        }
        busy = true;
        router.delete('/account/pgp-key', {
            preserveScroll: true,
            // The stored key and its buttons are gone; the field for the next one takes the focus.
            onSuccess: async () => {
                await tick();
                document.getElementById('pgp-key')?.focus();
            },
            onError: (refused) => {
                keyRefusal.at = 'remove';
                keyRefusal.message = refused.confirmation ?? '';
            },
            onFinish: async () => {
                busy = false;
                confirmRemove = false;
                if (keyRefusal.at === 'remove') {
                    await tick();
                    // The confirming button is gone; the one that opened the question takes the focus.
                    removeButton?.focus({ preventScroll: true });
                    removeNote?.scrollIntoView?.({ block: 'nearest' });
                }
            },
        });
    }
</script>

<section aria-labelledby="h-pgp" class="tr-panel">
    <h2 id="h-pgp" class="tr-panel-title">{t('account.pgp.title')}</h2>
    <p class="tr-sub">{t('account.pgp.lead')}</p>

    {#if stored}
        {#if fingerprint}
            <dl class="tr-email-state">
                <div>
                    <dt class="tr-sub">{t('account.pgp.fingerprint')}</dt>
                    <dd>
                        <code class="tr-code tr-fingerprint">
                            {fingerprintGroups(fingerprint)}
                        </code>
                    </dd>
                </div>
            </dl>
        {/if}
        {#if stateNotice}
            <p
                id="pgp-state"
                class={status === 'unchecked' ? 'tr-sub' : 'tr-field-error'}
                role={status === 'unchecked' ? 'status' : 'alert'}
            >
                {t(stateNotice)}
            </p>
        {/if}
        <div class="tr-actions">
            {#if confirmRemove}
                <button
                    type="button"
                    class="tr-button tr-button--danger"
                    disabled={busy}
                    bind:this={confirmButton}
                    onclick={remove}
                >
                    {t('account.pgp.remove_confirm')}
                </button>
                <button
                    type="button"
                    class="tr-button"
                    onclick={() => ask(false)}
                >
                    {t('account.pgp.cancel')}
                </button>
            {:else}
                <button
                    type="button"
                    class="tr-button"
                    bind:this={removeButton}
                    onclick={() => ask(true)}
                >
                    {t('account.pgp.remove')}
                </button>
            {/if}
        </div>
    {/if}

    <!-- Outside the block above: the key may be gone by the time the answer is here. -->
    {#if keyRefusal.at === 'remove' && keyRefusal.message}
        <p bind:this={removeNote} class="tr-error" role="alert">
            {keyRefusal.message}
        </p>
    {/if}

    <form
        class="flex flex-col gap-3"
        onsubmit={(event) => {
            event.preventDefault();
            save();
        }}
    >
        <div class="tr-field">
            <label for="pgp-key" class="tr-field-label">
                {stored ? t('account.pgp.replace') : t('account.pgp.field')}
            </label>
            <textarea
                id="pgp-key"
                class="tr-field-input tr-pgp-input"
                rows="6"
                autocomplete="off"
                autocapitalize="none"
                autocorrect="off"
                spellcheck="false"
                placeholder="-----BEGIN PGP PUBLIC KEY BLOCK-----"
                aria-describedby="pgp-hint{errors.pgp_public_key
                    ? ' pgp-error'
                    : ''}"
                aria-invalid={errors.pgp_public_key ? 'true' : undefined}
                bind:value={armored}
            ></textarea>
            <p id="pgp-hint" class="tr-field-hint">{t('account.pgp.hint')}</p>
            {#if errors.pgp_public_key}
                <p id="pgp-error" class="tr-field-error">
                    {errors.pgp_public_key}
                </p>
            {/if}
        </div>
        <button
            type="submit"
            class="tr-button tr-button--primary self-start"
            disabled={busy || !plausible}
        >
            {t('account.pgp.save')}
        </button>
        {#if keyRefusal.at === 'save' && keyRefusal.message}
            <p bind:this={saveNote} class="tr-error" role="alert">
                {keyRefusal.message}
            </p>
        {/if}
    </form>
</section>
