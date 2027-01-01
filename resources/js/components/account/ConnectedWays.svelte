<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { locale, t } from '@/lib/i18n';
    import {
        disconnectBlocked,
        identityLabel,
        linkBody,
        targetLabel,
        unlinkUrl,
    } from '@/lib/ways';
    import type { WayIdentity, WayTarget, Ways } from '@/lib/ways';

    // Connected sign-in methods (task 16): the ways in the account has, the
    // ones that can still be connected and the one that can be let go. Linking
    // and unlinking both ask for a fresh proof first (`link_identity`); the
    // server counts the ways in under a lock and refuses to remove the last.
    let { ways, hasFactor }: { ways: Ways; hasFactor: boolean } = $props();

    let busy = $state(false);
    let problem = $state<string | null>(null);
    let refusal = $state<string | null>(null);
    let note = $state<HTMLParagraphElement>();
    let refusalNote = $state<HTMLParagraphElement>();
    let open = $state(false);
    let editing = $state<WayIdentity | null>(null);

    const errors = $derived(
        (page.props.errors ?? {}) as Record<string, string>,
    );
    // Each refusal stands where its action was asked for: connecting in the panel, with what a provider sent the
    // person back with, disconnecting in the dialog. Other actions of the page say theirs themselves.
    const shownProblem = $derived(problem ?? errors.link ?? null);

    // The page is longer than the screen, and a dialog can be: a message nobody sees is none. Also on arrival, back
    // from a provider.
    $effect(() => {
        if (shownProblem) {
            note?.scrollIntoView?.({ block: 'nearest' });
        }
    });
    $effect(() => {
        if (refusal) {
            refusalNote?.scrollIntoView?.({ block: 'nearest' });
        }
    });

    function when(iso: string | null): string {
        return iso === null ? '' : new Date(iso).toLocaleDateString(locale());
    }

    async function connect(target: WayTarget): Promise<void> {
        const name = target.name ?? t(`identities.method.${target.method}`);
        if (
            busy ||
            !(await ensureConfirmed(
                'link_identity',
                t('confirmation.action.link_identity', { name }),
            ))
        ) {
            return;
        }
        busy = true;
        problem = null;
        // The server answers with the address of the provider: a full page visit, not an Inertia one.
        router.post('/account/identities/link', linkBody(target), {
            preserveScroll: 'errors',
            // What the server says of it comes first: a provider that does not answer, a way that is taken.
            onError: (refused) =>
                (problem =
                    refused.link ??
                    refused.confirmation ??
                    t('account.ways.connect_failed')),
            onFinish: () => (busy = false),
        });
    }

    function edit(identity: WayIdentity): void {
        editing = identity;
        refusal = null;
        problem = null;
        open = true;
    }

    async function disconnect(): Promise<void> {
        const target = editing;
        if (target === null || busy) {
            return;
        }
        const name = identityLabel(target, t);
        if (
            !(await ensureConfirmed(
                'link_identity',
                t('confirmation.action.unlink_identity', { name }),
            ))
        ) {
            return;
        }
        busy = true;
        refusal = null;
        router.delete(unlinkUrl(target), {
            preserveScroll: true,
            onSuccess: () => (open = false),
            onError: (refused) =>
                (refusal =
                    refused.login_method ??
                    refused.confirmation ??
                    t('account.ways.disconnect_failed')),
            onFinish: () => (busy = false),
        });
    }
</script>

<section aria-labelledby="h-ways" class="tr-panel">
    <h2 id="h-ways" class="tr-panel-title">{t('account.ways.title')}</h2>

    <ul class="flex flex-col gap-2">
        {#if ways.password}
            <li class="tr-card-choice">
                <span class="font-bold">{t('account.ways.password')}</span>
                <span class="tr-sub">{t('account.ways.password_meta')}</span>
            </li>
        {/if}
        {#if ways.password_off}
            <li class="tr-card-choice">
                <span class="font-bold">{t('account.ways.password')}</span>
                <span class="tr-tag">{t('users.ways.switched_off')}</span>
            </li>
        {/if}
        {#if ways.passkeys > 0}
            <li class="tr-card-choice">
                <span class="font-bold">{t('account.ways.passkeys')}</span>
                <span class="tr-sub">
                    {t('account.ways.passkeys_meta', { count: ways.passkeys })}
                </span>
            </li>
        {/if}
        {#if (ways.passkeys_off ?? 0) > 0}
            <li class="tr-card-choice">
                <span class="font-bold">{t('account.ways.passkeys')}</span>
                <span class="tr-tag">{t('users.ways.switched_off')}</span>
                <span class="tr-sub">
                    {t('account.ways.passkeys_off_meta', {
                        count: ways.passkeys_off ?? 0,
                    })}
                </span>
            </li>
        {/if}
        {#each ways.identities as identity (identity.id)}
            <li>
                <button
                    type="button"
                    class="tr-card-choice w-full"
                    aria-haspopup="dialog"
                    aria-label={t('account.ways.edit', {
                        name: identityLabel(identity, t),
                    })}
                    onclick={() => edit(identity)}
                >
                    <span class="font-bold">{identityLabel(identity, t)}</span>
                    {#if identity.off}
                        <span class="tr-tag">
                            {t('users.ways.switched_off')}
                        </span>
                    {/if}
                    <span class="tr-sub">
                        {t('account.ways.connected', {
                            date: when(identity.linked_at),
                        })}
                    </span>
                </button>
            </li>
        {/each}
    </ul>

    <h3 class="font-bold">{t('account.ways.connect_title')}</h3>
    {#if ways.targets.length === 0}
        <p class="tr-sub">{t('account.ways.none_left')}</p>
    {:else}
        <p class="tr-sub">
            {t(
                hasFactor
                    ? 'account.ways.connect_hint'
                    : 'account.ways.need_factor',
            )}
        </p>
        <div class="flex flex-wrap gap-2">
            {#each
                ways.targets as target (`${target.method}:${target.provider ?? ''}`)
            }
                <button
                    type="button"
                    class="tr-button"
                    disabled={busy || !hasFactor}
                    onclick={() => connect(target)}
                >
                    {targetLabel(target, t)}
                </button>
            {/each}
        </div>
    {/if}

    {#if shownProblem}
        <p bind:this={note} class="tr-error" role="alert">{shownProblem}</p>
    {/if}
</section>

<Dialog bind:open title={editing === null ? '' : identityLabel(editing, t)}>
    <section aria-labelledby="h-way-danger" class="flex flex-col gap-2">
        <h3 id="h-way-danger" class="font-bold">{t('account.ways.danger')}</h3>
        <p class="tr-sub">{t('account.ways.danger_text')}</p>
        {#if editing !== null && disconnectBlocked(ways, editing)}
            <p class="tr-sub" role="note">{t('account.ways.only')}</p>
        {/if}
        <button
            type="button"
            class="tr-button tr-button--danger self-start"
            disabled={
                busy || (editing !== null && disconnectBlocked(ways, editing))
            }
            onclick={disconnect}
        >
            {t('account.ways.disconnect')}
        </button>
        {#if refusal}
            <p bind:this={refusalNote} class="tr-error" role="alert">
                {refusal}
            </p>
        {/if}
    </section>
</Dialog>
