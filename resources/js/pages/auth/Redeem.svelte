<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = {
        title: 'invitations.redeem.title',
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { onMount } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import FirstFactorStep from '@/components/invitations/FirstFactorStep.svelte';
    import OidcButtons from '@/components/OidcButtons.svelte';
    import HeaderButton from '@/components/HeaderButton.svelte';
    import PlexButton from '@/components/PlexButton.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { appRequest } from '@/lib/app-api';
    import { onStay, type Step } from '@/lib/door.svelte';
    import { locale, t } from '@/lib/i18n';
    import { reload } from '@/lib/reload';
    import { tokenFromHash, tokenFromInput } from '@/lib/invitations';
    import type { OidcButton } from '@/lib/oidc';

    // The page behind the link of an invitation (Invite-Phone.dc.html). The
    // token is in the fragment of the link (/invite#<token>), which the
    // browser never sends: it is read here, taken out of the address bar and
    // posted in the body to see who invites. Nothing is used up by that.
    //
    // Two steps: the welcome with who invites and until when, then the first
    // way to sign in. "Let's go" reserves the invitation for this session
    // (ten minutes); the passkey or the password then makes the account
    // (task 11). An OIDC provider redeems it in its own sign-in (task 13);
    // Plex redeems it the same way (task 14); behind a sign-in proxy the header
    // sign-in hands the token over and enters (task 15).
    type Invitation = {
        kind: 'access' | 'recovery';
        inviter: string | null;
        expires_at: string;
        account: string | null;
        second_factor?: boolean;
        unproven?: string[];
    };
    type Reservation = { invitation: number; until: string };

    let {
        invitation = null,
        methods = [],
        oidc = [],
        plex = false,
        header = false,
        reservation = null,
        owes = null,
    }: {
        invitation?: Invitation | null;
        methods?: string[];
        oidc?: OidcButton[];
        plex?: boolean;
        header?: boolean;
        reservation?: Reservation | null;
        /** A signed-in session that still owes its factor: it chooses between that and signing out (ADR-0029). */
        owes?: 'challenge' | 'enroll' | null;
    } = $props();

    const shared = $derived(
        page.props as { name?: string; errors?: Record<string, string> },
    );
    const errors = $derived(shared.errors ?? {});

    let token = $state('');
    let pasted = $state('');
    let looking = $state(false);
    let step = $state(0);
    let reserving = $state(false);
    let acknowledged = $state(false);
    let leaving = $state(false);
    let leaveFailed = $state(false);
    // Signed in elsewhere since the page was opened: the door refused what was pressed here.
    let refused = $state<Step | null>(null);
    const owed = $derived(owes ?? refused);
    const unproven = $derived(invitation?.unproven ?? []);
    const shownStep = $derived(owed ? 0 : reservation ? 1 : step);

    const steps = 2;

    onMount(() => {
        const raw = window.location.hash;
        // Out of the address bar, the history and a bookmark.
        if (raw !== '') {
            window.history.replaceState(
                window.history.state,
                '',
                window.location.pathname + window.location.search,
            );
        }
        token = tokenFromHash(raw);
        if (token !== '' && invitation === null) {
            look(token);
        }

        return onStay((next) => (refused = next));
    });

    function reserve(): void {
        if (methods.length === 0) {
            step = 1;

            return;
        }
        reserving = true;
        router.post(
            '/invite/reserve',
            { token },
            { preserveScroll: true, onFinish: () => (reserving = false) },
        );
    }

    // Signs out and opens the same link again as a guest: the token goes back into the fragment, which no
    // server sees, and the page is loaded anew.
    async function signOutAndRedeem(): Promise<void> {
        leaving = true;
        leaveFailed = false;
        try {
            const response = await appRequest('/logout', 'POST');
            if (!response.ok) {
                throw new Error('logout refused');
            }
        } catch {
            leaveFailed = true;
            leaving = false;

            return;
        }
        window.history.replaceState(
            window.history.state,
            '',
            `/invite#${token}`,
        );
        reload();
    }

    function look(value: string): void {
        looking = true;
        router.post(
            '/invite',
            { token: value },
            { preserveScroll: true, onFinish: () => (looking = false) },
        );
    }

    function lookPasted(event: SubmitEvent): void {
        event.preventDefault();
        const value = tokenFromInput(pasted);
        token = value;
        look(value === '' ? pasted.trim() : value);
    }

    const until = $derived(
        invitation
            ? new Date(invitation.expires_at).toLocaleString(locale(), {
                  dateStyle: 'long',
                  timeStyle: 'short',
              })
            : '',
    );
</script>

<AppHead title={t('invitations.redeem.title')} />

<div class="tr-redeem flex flex-col gap-6">
    {#if invitation}
        <div
            class="tr-steps"
            role="progressbar"
            aria-label={t('invitations.redeem.progress')}
            aria-valuemin="1"
            aria-valuemax={steps}
            aria-valuenow={shownStep + 1}
            aria-valuetext={t('invitations.redeem.step', {
                step: String(shownStep + 1),
                total: String(steps),
            })}
        >
            {#each Array.from({ length: steps }) as _, index (index)}
                <span class:tr-steps-done={index <= shownStep}></span>
            {/each}
        </div>

        {#if shownStep === 0}
            <section aria-labelledby="h-welcome" class="flex flex-col gap-4">
                <h2 id="h-welcome" class="tr-redeem-title">
                    {invitation.kind === 'recovery'
                        ? t('invitations.redeem.recovery_title')
                        : t('invitations.redeem.welcome', {
                              name: shared.name ?? 'Tesserarr',
                          })}
                </h2>
                <p class="tr-sub">
                    {#if invitation.kind === 'recovery'}
                        {t('invitations.redeem.recovery_lead', {
                            account: invitation.account ?? '',
                        })}
                    {:else if invitation.inviter}
                        {t('invitations.redeem.lead_by', {
                            name: invitation.inviter,
                        })}
                    {:else}
                        {t('invitations.redeem.lead')}
                    {/if}
                </p>
                <dl class="tr-facts tr-redeem-card">
                    {#if invitation.inviter}
                        <dt>{t('invitations.redeem.invited_by')}</dt>
                        <dd class="font-bold">{invitation.inviter}</dd>
                    {/if}
                    {#if invitation.account}
                        <dt>{t('invitations.redeem.account')}</dt>
                        <dd class="font-bold">{invitation.account}</dd>
                    {/if}
                    <dt>{t('invitations.col.until')}</dt>
                    <dd class="font-bold">{until}</dd>
                </dl>
                <p class="tr-sub">{t('invitations.redeem.once')}</p>
                {#if errors.token}
                    <p class="tr-error" role="alert">{errors.token}</p>
                {/if}
                {#if owed}
                    <p role="status">{t('invitations.redeem.signed_in')}</p>
                    {#if leaveFailed}
                        <p class="tr-error" role="alert">
                            {t('invitations.redeem.sign_out_failed')}
                        </p>
                    {/if}
                    {#if token !== ''}
                        <button
                            type="button"
                            class="tr-button tr-button--primary tr-redeem-next"
                            disabled={leaving}
                            onclick={signOutAndRedeem}
                        >
                            {t('invitations.redeem.sign_out')}
                        </button>
                    {/if}
                    <a class="tr-button self-start" href="/mfa/{owed}">
                        {t(`invitations.redeem.to_${owed}`)}
                    </a>
                {:else}
                    {#if
                        methods.length > 0 ||
                        (oidc.length === 0 && !plex && !header)
                    }
                        <button
                            type="button"
                            class="tr-button tr-button--primary tr-redeem-next"
                            disabled={reserving}
                            onclick={reserve}
                        >
                            {t('invitations.redeem.start')}
                        </button>
                    {/if}
                    {#if token !== ''}
                        {#if unproven.length > 0}
                            <p id="provider-factor-notice" role="status">
                                {methods.includes('passkey')
                                    ? t(
                                          'invitations.redeem.second_factor_password',
                                      )
                                    : t(
                                          'invitations.redeem.second_factor_password_only',
                                      )}
                            </p>
                            <label class="tr-check">
                                <input
                                    type="checkbox"
                                    aria-describedby="provider-factor-notice"
                                    bind:checked={acknowledged}
                                />
                                <span>
                                    {t('invitations.redeem.second_factor_ack')}
                                </span>
                            </label>
                        {/if}
                        <OidcButtons
                            providers={oidc}
                            {token}
                            {acknowledged}
                            locked={unproven
                                .filter((way) => way.startsWith('oidc:'))
                                .map((way) => way.slice('oidc:'.length))}
                        />
                        {#if plex}
                            <PlexButton
                                {token}
                                {acknowledged}
                                locked={unproven.includes('plex')}
                                divider={oidc.length === 0}
                            />
                        {/if}
                        {#if header}
                            <HeaderButton
                                {token}
                                {acknowledged}
                                locked={unproven.includes('header')}
                                divider={oidc.length === 0 && !plex}
                            />
                        {/if}
                    {/if}
                {/if}
            </section>
        {:else if reservation}
            <FirstFactorStep
                invitation={reservation.invitation}
                {methods}
                needsUsername={invitation.kind !== 'recovery'}
                secondFactor={invitation.second_factor === true}
            />
        {:else}
            <section aria-labelledby="h-method" class="flex flex-col gap-4">
                <h2 id="h-method" class="tr-redeem-title">
                    {t('invitations.redeem.method_title')}
                </h2>
                <p role="status">
                    {invitation.inviter
                        ? t('invitations.redeem.no_method_by', {
                              name: invitation.inviter,
                          })
                        : t('invitations.redeem.no_method')}
                </p>
                <button
                    type="button"
                    class="tr-button self-start"
                    onclick={() => (step = 0)}
                >
                    {t('invitations.redeem.back')}
                </button>
            </section>
        {/if}
    {:else}
        {#if errors.token}
            <p class="tr-error" role="alert">{errors.token}</p>
        {:else if token === '' && !looking}
            <p>{t('invitations.redeem.paste_lead')}</p>
        {/if}
        {#if looking && !errors.token}
            <p role="status">{t('invitations.redeem.looking')}</p>
        {:else}
            <!-- novalidate: a bare token is no URL, and tokenFromInput takes both. -->
            <form class="flex flex-col gap-4" novalidate onsubmit={lookPasted}>
                <Field
                    purpose="url"
                    label={t('invitations.redeem.paste')}
                    bind:value={pasted}
                    required
                />
                <button
                    type="submit"
                    class="tr-button tr-button--primary tr-redeem-next"
                    disabled={pasted.trim() === ''}
                >
                    {t('invitations.redeem.open')}
                </button>
            </form>
        {/if}
    {/if}
</div>
