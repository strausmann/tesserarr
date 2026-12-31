<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export type ReviewEntry = {
        kind:
            | 'passkey'
            | 'totp'
            | 'identity'
            | 'email'
            | 'pgp'
            | 'password'
            | 'codes'
            | 'token';
        id: number | null;
        method: string | null;
        name: string | null;
        created_at: string | null;
        last_used_at: string | null;
    };

    /** May this session answer, and if not, what is there to sign in with. */
    export type ReviewAnswer = {
        state: 'ok' | 'sign_in' | 'factor';
        ways: string[];
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { locale, t } from '@/lib/i18n';
    import { removeTotp } from '@/lib/mfa';
    import { fingerprintGroups } from '@/lib/pgp';
    import { identityLabel } from '@/lib/ways';

    /**
     * After a recovery (ADR-0037): the passkeys, the authenticator app, the
     * linked sign-ins, the confirmed address and the PGP key that were there
     * before it. Each can be removed here, with the same confirmation as in its
     * own section (the address has no removal: its field below changes it). The
     * notice stays until the list is empty or the person says they know all.
     * Always mounted, so that the answer has a place for the focus.
     */
    let {
        entries,
        answer = { state: 'ok', ways: [] },
    }: { entries: ReviewEntry[]; answer?: ReviewAnswer } = $props();

    let busy = $state(false);
    let problem = $state('');
    let dismissed = $state(false);
    let message = $state<HTMLParagraphElement>();

    const day = (iso: string | null): string =>
        iso === null
            ? ''
            : new Date(iso).toLocaleDateString(locale(), {
                  dateStyle: 'medium',
              });

    const blocked = $derived(
        answer.state === 'sign_in'
            ? answer.ways.length === 0
                ? t('account.review.sign_in_none')
                : t('account.review.sign_in', {
                      ways: answer.ways
                          .map((way) => t(`account.review.way_${way}`))
                          .join(', '),
                  })
            : answer.state === 'factor'
              ? t('account.review.factor')
              : '',
    );

    // Entries whose button changes rather than removes.
    const changes = (kind: ReviewEntry['kind']): string | null =>
        kind === 'email'
            ? 'account.review.change'
            : kind === 'codes'
              ? 'account.review.new_codes'
              : null;

    function label(entry: ReviewEntry): string {
        if (entry.kind === 'token') {
            return t('account.review.token', { name: entry.name ?? '' });
        }
        if (entry.kind === 'password') {
            return t('account.review.password');
        }
        if (entry.kind === 'codes') {
            return t('account.review.codes', { count: entry.name ?? '' });
        }
        if (entry.kind === 'passkey') {
            return t('account.review.passkey', { name: entry.name ?? '' });
        }
        if (entry.kind === 'totp') {
            return t('account.review.totp');
        }
        if (entry.kind === 'email') {
            return t('account.review.email', { address: entry.name ?? '' });
        }
        if (entry.kind === 'pgp') {
            return t('account.review.pgp', {
                fingerprint:
                    entry.name === null ? '' : fingerprintGroups(entry.name),
            });
        }

        return t('account.review.identity', {
            name: identityLabel(
                { method: entry.method ?? '', name: entry.name },
                t,
            ),
        });
    }

    function failed(): void {
        problem = t('account.review.remove_failed');
    }

    function remove(url: string): void {
        busy = true;
        router.delete(url, {
            preserveScroll: true,
            // A refusal (the last way in, a second factor that must stay) comes back as errors of the page.
            onSuccess: () => {
                if (Object.keys(page.props.errors ?? {}).length > 0) {
                    failed();
                }
            },
            onError: failed,
            onFinish: () => (busy = false),
        });
    }

    async function drop(entry: ReviewEntry): Promise<void> {
        problem = '';
        const name = label(entry);
        if (entry.kind === 'email') {
            document
                .querySelector<HTMLInputElement>('input[name="email"]')
                ?.focus();
        } else if (entry.kind === 'password') {
            if (
                await ensureConfirmed(
                    'change_password',
                    t('confirmation.action.change_password'),
                )
            ) {
                remove('/settings/password');
            }
        } else if (entry.kind === 'codes') {
            if (
                await ensureConfirmed(
                    'regenerate_recovery_codes',
                    t('confirmation.action.regenerate_recovery_codes'),
                )
            ) {
                busy = true;
                router.post(
                    '/account/recovery-codes',
                    {},
                    {
                        onError: () =>
                            (problem = t('account.review.remove_failed')),
                        onFinish: () => (busy = false),
                    },
                );
            }
        } else if (entry.kind === 'pgp') {
            if (
                await ensureConfirmed(
                    'pgp_key',
                    t('confirmation.action.pgp_key_remove'),
                )
            ) {
                remove('/account/pgp-key');
            }
        } else if (entry.kind === 'passkey') {
            if (
                await ensureConfirmed(
                    'remove_passkey',
                    t('confirmation.action.remove_passkey', {
                        name: entry.name ?? '',
                    }),
                )
            ) {
                remove(`/user/passkeys/${entry.id}`);
            }
        } else if (entry.kind === 'identity') {
            if (
                await ensureConfirmed(
                    'link_identity',
                    t('confirmation.action.unlink_identity', { name }),
                )
            ) {
                remove(`/account/identities/${entry.id}`);
            }
        } else if (
            await ensureConfirmed(
                'remove_totp',
                t('confirmation.action.remove_totp'),
            )
        ) {
            const result = await removeTotp();
            if (result.ok) {
                router.reload({ only: ['review', 'security', 'ways'] });
            } else {
                problem = result.message || t('account.review.remove_failed');
            }
        }
    }

    async function knowAll(): Promise<void> {
        if (
            !(await ensureConfirmed(
                'sign_in_review',
                t('confirmation.action.sign_in_review'),
            ))
        ) {
            return;
        }
        busy = true;
        router.post(
            '/account/sign-in-review',
            {},
            {
                preserveScroll: true,
                onSuccess: async () => {
                    dismissed = true;
                    await tick();
                    message?.focus();
                },
                onFinish: () => (busy = false),
            },
        );
    }
</script>

{#if entries.length > 0}
    <section aria-labelledby="h-review" class="tr-note flex flex-col gap-3">
        <h2 id="h-review" class="m-0 font-bold">{t('account.review.title')}</h2>
        <p class="m-0">{t('account.review.lead')}</p>
        <ul class="m-0 flex list-none flex-col gap-3 p-0">
            {#each entries as entry (`${entry.kind}:${entry.id}`)}
                <li class="flex flex-wrap items-center justify-between gap-2">
                    <span class="flex min-w-0 flex-col">
                        <span class="font-bold break-words">
                            {label(entry)}
                        </span>
                        <span class="tr-sub">
                            {entry.created_at === null
                                ? t('account.review.added_unknown')
                                : t('account.review.added', {
                                      date: day(entry.created_at),
                                  })}
                            <!-- An address and a key are not signed in with. -->
                            {#if
                                [
                                    'passkey',
                                    'totp',
                                    'identity',
                                    'token',
                                ].includes(entry.kind)
                            }
                                ·
                                {entry.last_used_at === null
                                    ? t('account.review.used_unknown')
                                    : t('account.review.used', {
                                          date: day(entry.last_used_at),
                                      })}
                            {/if}
                        </span>
                    </span>
                    {#if answer.state === 'ok'}
                        <span class="flex flex-wrap gap-2">
                            {#if entry.kind === 'token'}
                                <!-- Revoking has its own dialog (invitations of the token). -->
                                <a
                                    href="/tokens"
                                    class="tr-button"
                                    aria-label={`${t('account.review.manage')}: ${label(entry)}`}
                                >
                                    {t('account.review.manage')}
                                </a>
                            {/if}
                            {#if entry.kind === 'password'}
                                <a href="/settings/security" class="tr-button">
                                    {t('account.review.change')}
                                </a>
                            {/if}
                            <button
                                type="button"
                                hidden={entry.kind === 'token'}
                                class="tr-button {changes(entry.kind) === null
                                    ? 'tr-button--danger'
                                    : ''}"
                                aria-label={t(
                                    entry.kind === 'email'
                                        ? 'account.review.change_named'
                                        : entry.kind === 'codes'
                                          ? 'account.review.new_codes_named'
                                          : 'account.review.remove_named',
                                    { name: label(entry) },
                                )}
                                disabled={busy}
                                onclick={() => drop(entry)}
                            >
                                {t(
                                    changes(entry.kind) ??
                                        'account.review.remove',
                                )}
                            </button>
                        </span>
                    {/if}
                </li>
            {/each}
        </ul>
        {#if problem}
            <p class="tr-error m-0" role="alert">{problem}</p>
        {/if}
        {#if answer.state === 'ok'}
            <button
                type="button"
                class="tr-button tr-button--primary self-start"
                disabled={busy}
                onclick={knowAll}
            >
                {t('account.review.known')}
            </button>
        {:else}
            <p class="m-0">{blocked}</p>
        {/if}
    </section>
{:else if dismissed}
    <p class="tr-note" role="status" tabindex="-1" bind:this={message}>
        {t('account.review.done')}
    </p>
{/if}
