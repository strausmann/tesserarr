<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'mail_settings.title' };
</script>

<script lang="ts">
    import Check from '@lucide/svelte/icons/check';
    import Copy from '@lucide/svelte/icons/copy';
    import ExternalLink from '@lucide/svelte/icons/external-link';
    import { page, router } from '@inertiajs/svelte';
    import { onDestroy } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import Field from '@/components/ui/Field.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { copyText } from '@/lib/clipboard';
    import { t } from '@/lib/i18n';
    import {
        mailState,
        pollDelay,
        safeHttpsUrl,
        smtpPasswordNeeded,
        sourceLabel,
    } from '@/lib/mail';
    import type { MailAccount, MailPending } from '@/lib/mail';

    // Mail settings (task 10a; the canvas draws no mail section, so the page
    // follows the settings pages in the token system). One sending account
    // as a short flow: the sender's address finds the JMAP server, the
    // operator signs in with the mail account (a code to confirm at the mail
    // server, the primary way), then sends a test mail to the own address.
    // SMTP is the alternative. Passwords and tokens never come back from the
    // server; a stored password shows as "set".
    let {
        account,
        pending,
        policy,
        callback_url: callbackUrl,
        own_address: ownAddress,
        mailer_override: mailerOverride = null,
    }: {
        account: MailAccount;
        pending: MailPending | null;
        policy: {
            without_key: 'send_plain' | 'withhold';
            allow_private_hosts: boolean;
        };
        callback_url: string;
        own_address: boolean;
        mailer_override?: string | null;
    } = $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );
    const status = $derived(mailState(account));

    // The fields start from what the server sent; later visits do not overwrite what is typed.
    const initial = () => ({
        transport: (account.transport === 'smtp' ? 'smtp' : 'jmap') as
            | 'jmap'
            | 'smtp',
        address: pending?.address ?? account.from_address ?? '',
        name: pending?.name ?? account.from_name ?? '',
        smtp: {
            host: account.smtp.host ?? '',
            port: String(account.smtp.port ?? 587),
            encryption: account.smtp.encryption ?? 'starttls',
            username: account.smtp.username ?? '',
            password: '',
            from_address: account.from_address ?? '',
            from_name: account.from_name ?? '',
        },
        withoutKey: policy.without_key as string,
        allowPrivate: policy.allow_private_hosts,
    });
    const start = initial();

    let transport = $state<'jmap' | 'smtp'>(start.transport);
    let busy = $state('');
    let tested = $state(false);

    // JMAP: find the server.
    let address = $state(start.address);
    let name = $state(start.name);
    let sessionUrl = $state('');
    let manual = $state(false);

    // JMAP: the other ways to sign in.
    let clientId = $state('');
    let secretMethod = $state<'token' | 'password'>('token');
    let secretUser = $state('');
    let secret = $state('');

    // SMTP.
    let smtp = $state(start.smtp);
    const passwordNeeded = $derived(smtpPasswordNeeded(account.smtp, smtp));
    // The look-up this page shows: a sign-in or a secret is only for that server.
    const shown = $derived(
        pending?.discovery ? { discovery: pending.discovery } : {},
    );

    let withoutKey = $state<string>(start.withoutKey);
    let allowPrivate = $state(start.allowPrivate);

    // Every change of the sending account, its credentials or the rule needs a
    // fresh second factor (task 11, routes `confirmed:mail_settings`); the
    // lookup, the poll and the test mail do not.
    const CONFIRMED = [
        '/settings/mail/smtp',
        '/settings/mail/device',
        '/settings/mail/code',
        '/settings/mail/secret',
        '/settings/mail/policy',
        '/settings/mail',
    ];

    async function send(
        method: 'post' | 'put' | 'delete',
        url: string,
        data: Record<string, unknown>,
        step: string,
        done?: () => void,
    ): Promise<void> {
        if (
            CONFIRMED.includes(url) &&
            !(await ensureConfirmed(
                'mail_settings',
                t('confirmation.action.mail_settings'),
            ))
        ) {
            return;
        }
        busy = step;
        const options = {
            preserveScroll: true,
            onSuccess: () => done?.(),
            onFinish: () => (busy = ''),
        };
        // DELETE takes its options as the second argument, POST and PUT as the third.
        if (method === 'delete') {
            router.delete(url, options);
        } else {
            router[method](url, data as never, options);
        }
    }

    function discover(): void {
        // A new discovery is another server: what was learned about the last one (a refused registration, the client id typed for it) does not carry over.
        refused = false;
        clientId = '';
        send(
            'post',
            '/settings/mail/discover',
            {
                from_address: address,
                from_name: name,
                session_url: manual ? sessionUrl : '',
            },
            'discover',
        );
    }

    // The device sign-in polls the server, never faster than the interval it set.
    let timer: ReturnType<typeof setTimeout> | null = null;
    function schedulePoll(): void {
        if (timer !== null) clearTimeout(timer);
        timer = null;
        if (pending?.step !== 'device' || pending.device === null) return;
        timer = setTimeout(() => {
            // In the background (async): nobody sent it, so a refusal of it moves no focus (lib/refusals.ts).
            router.post(
                '/settings/mail/device/poll',
                {},
                {
                    async: true,
                    showProgress: false,
                    preserveScroll: true,
                    // Its own refusal is added to the messages that stand, not put in their place.
                    onBeforeUpdate: (next) => {
                        next.props.errors = {
                            ...page.props.errors,
                            ...next.props.errors,
                        };
                    },
                    onFinish: () => schedulePoll(),
                },
            );
        }, pollDelay(pending.device));
    }
    $effect(() => {
        void pending?.step;
        schedulePoll();
    });
    onDestroy(() => {
        if (timer !== null) clearTimeout(timer);
    });

    let copied = $state(false);
    async function copyCode(code: string): Promise<void> {
        try {
            await copyText(code);
            copied = true;
            setTimeout(() => (copied = false), 1600);
        } catch {
            copied = false;
        }
    }

    // The verification page of the mail server, only when it is an absolute https URL.
    // A server that refused to register a client is answered at the client id field (issue 215): it stays open,
    // with the reason beside it, and the button then starts the sign-in with the id that was typed. It stays open
    // once it was asked for: a later failure of the sign-in (another error key) does not close it again.
    let refused = $state(false);
    $effect(() => {
        if (errors.client_id !== undefined) refused = true;
    });
    const askClientId = $derived(refused);
    const deviceLink = $derived(
        safeHttpsUrl(pending?.device?.verification_uri_complete) ??
            safeHttpsUrl(pending?.device?.verification_uri),
    );

    // The section of token and app password stands open where it is the only way. Bound, not set from the ways: an
    // attribute is written again with every change around it and would close what the person opened, refusal and all.
    let secretOpen = $state(false);
    $effect(() => {
        const methods = pending?.methods;
        if (
            methods &&
            !methods.includes('device') &&
            !methods.includes('code')
        ) {
            secretOpen = true;
        }
    });

    let confirmDisconnect = $state(false);
    const encryptions = $derived(
        ['starttls', 'tls', 'auto'].map((v) => ({
            value: v,
            label: t(`mail_settings.smtp.encryption.${v}`),
        })),
    );
    const transports = $derived([
        { value: 'jmap', label: 'JMAP' },
        { value: 'smtp', label: 'SMTP' },
    ]);
    const policies = $derived(
        ['send_plain', 'withhold'].map((v) => ({
            value: v,
            label: t(`mail_settings.policy.${v}`),
        })),
    );
    const secretMethods = $derived(
        ['token', 'password'].map((v) => ({
            value: v,
            label: t(`mail_settings.secret.${v}`),
        })),
    );
</script>

<AppHead title={t('mail_settings.title')} />

<div class="tr-page tr-settings">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('mail_settings.title')}</h1>
            <p class="tr-lead">{t('mail_settings.lead')}</p>
        </div>
    </header>

    <section aria-labelledby="h-account" class="tr-panel">
        <h2 id="h-account" class="tr-panel-title">
            {t('mail_settings.account.title')}
        </h2>
        {#if mailerOverride}
            <p id="mail-override" class="tr-field-error" role="alert">
                {t('mail_settings.override', { mailer: mailerOverride })}
            </p>
        {/if}
        <dl class="tr-email-state">
            <div>
                <dt class="tr-sub">{t('mail_settings.account.state')}</dt>
                <dd>
                    <span class="tr-tag" class:tr-tag--bad={status !== 'ready'}>
                        {t(`mail_settings.state.${status}`)}
                    </span>
                </dd>
            </div>
            {#if account.transport}
                <div>
                    <dt class="tr-sub">
                        {t('mail_settings.account.transport')}
                    </dt>
                    <dd>
                        {account.transport === 'jmap'
                            ? `JMAP · ${t(`mail_settings.auth.${account.jmap.auth ?? 'token'}`)}`
                            : `SMTP · ${account.smtp.host}`}
                    </dd>
                </div>
                <div>
                    <dt class="tr-sub">{t('mail_settings.account.sender')}</dt>
                    <dd class="tr-email-address">
                        {account.from_name
                            ? `${account.from_name} <${account.from_address}>`
                            : account.from_address}
                    </dd>
                </div>
            {/if}
        </dl>
        {#if status === 'reauth_required'}
            <p class="tr-field-error" role="alert">
                {t('mail_settings.account.reauth')}
            </p>
        {/if}
        {#if account.transport}
            <div class="tr-actions">
                <button
                    type="button"
                    class="tr-button tr-button--primary"
                    disabled={!ownAddress || status !== 'ready' || busy !== ''}
                    aria-describedby="test-hint"
                    onclick={() =>
                        send(
                            'post',
                            '/settings/mail/test',
                            {},
                            'test',
                            () => (tested = true),
                        )
                    }
                >
                    {busy === 'test'
                        ? t('mail_settings.test.sending')
                        : t('mail_settings.test.send')}
                </button>
                {#if confirmDisconnect}
                    <button
                        type="button"
                        class="tr-button tr-button--danger"
                        onclick={() =>
                            send(
                                'delete',
                                '/settings/mail',
                                {},
                                'disconnect',
                                () => (confirmDisconnect = false),
                            )
                        }
                    >
                        {t('mail_settings.disconnect.confirm')}
                    </button>
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => (confirmDisconnect = false)}
                    >
                        {t('mail_settings.cancel')}
                    </button>
                {:else}
                    <button
                        type="button"
                        class="tr-button"
                        onclick={() => (confirmDisconnect = true)}
                    >
                        {t('mail_settings.disconnect.button')}
                    </button>
                {/if}
            </div>
            <p
                id="test-hint"
                class="tr-field-hint"
                role="status"
                aria-live="polite"
            >
                {#if errors.test}
                    <span class="tr-field-error">{errors.test}</span>
                {:else if tested}
                    {t('mail_settings.test.sent')}
                {:else if !ownAddress}
                    {t('mail_settings.test.no_address')}
                {:else}
                    {t('mail_settings.test.hint')}
                {/if}
            </p>
        {/if}
    </section>

    <section aria-labelledby="h-setup" class="tr-panel">
        <h2 id="h-setup" class="tr-panel-title">
            {t('mail_settings.setup.title')}
        </h2>
        <Segmented
            id="transport"
            label={t('mail_settings.setup.transport')}
            options={transports}
            bind:value={transport}
            hint={t(`mail_settings.setup.hint.${transport}`)}
        />

        {#if transport === 'jmap'}
            <form
                class="flex flex-col gap-4"
                onsubmit={(event) => {
                    event.preventDefault();
                    discover();
                }}
            >
                <h3 class="font-bold">{t('mail_settings.step.find')}</h3>
                <div class="tr-settings-grid tr-settings-grid--two">
                    <Field
                        purpose="email"
                        label={t('mail_settings.field.address')}
                        bind:value={address}
                        hint={t('mail_settings.hint.address')}
                        error={errors.from_address ?? null}
                        required
                    />
                    <Field
                        purpose="name"
                        label={t('mail_settings.field.name')}
                        bind:value={name}
                        hint={t('mail_settings.hint.name')}
                        error={errors.from_name ?? null}
                    />
                </div>
                <label class="tr-check">
                    <input type="checkbox" bind:checked={manual} />
                    <span>{t('mail_settings.manual')}</span>
                </label>
                {#if manual}
                    <Field
                        purpose="url"
                        label={t('mail_settings.field.session_url')}
                        bind:value={sessionUrl}
                        hint={t('mail_settings.hint.session_url')}
                        error={errors.session_url ?? null}
                    />
                {/if}
                {#if errors.discover}
                    <p class="tr-field-error" role="alert">{errors.discover}</p>
                {/if}
                <button
                    type="submit"
                    class="tr-button tr-button--primary self-start"
                    disabled={busy !== '' || address.trim() === ''}
                >
                    {busy === 'discover'
                        ? t('mail_settings.finding')
                        : t('mail_settings.find')}
                </button>
            </form>

            {#if pending && pending.session_url}
                <div class="flex flex-col gap-4" aria-labelledby="h-signin">
                    <h3 id="h-signin" class="font-bold">
                        {t('mail_settings.step.signin')}
                    </h3>
                    <p class="tr-sub">
                        {t('mail_settings.found', {
                            source: t(sourceLabel(pending.source)),
                        })}
                        <code class="tr-code">{pending.session_url}</code>
                    </p>

                    {#if pending.step === 'device' && pending.device}
                        <div class="tr-device-code">
                            <p class="tr-sub">
                                {t('mail_settings.device.lead')}
                            </p>
                            <div class="flex flex-wrap items-center gap-3">
                                <output
                                    class="tr-device-code-value"
                                    aria-label={t('mail_settings.device.code')}
                                >
                                    {pending.device.user_code}
                                </output>
                                <button
                                    type="button"
                                    class="tr-icon-button"
                                    aria-label={t('mail_settings.device.copy')}
                                    onclick={() =>
                                        copyCode(
                                            pending.device?.user_code ?? '',
                                        )
                                    }
                                >
                                    {#if copied}
                                        <Check
                                            class="size-[18px]"
                                            aria-hidden="true"
                                        />
                                    {:else}
                                        <Copy
                                            class="size-[18px]"
                                            aria-hidden="true"
                                        />
                                    {/if}
                                </button>
                            </div>
                            {#if deviceLink}
                                <a
                                    class="tr-button tr-button--primary self-start"
                                    href={deviceLink}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {t('mail_settings.device.open')}
                                    <ExternalLink
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </a>
                            {/if}
                            <p
                                class="tr-field-hint"
                                role="status"
                                aria-live="polite"
                            >
                                {t('mail_settings.device.waiting')}
                            </p>
                        </div>
                    {:else}
                        {#if pending.methods.includes('device')}
                            {#if !pending.registers || askClientId}
                                <!-- No dynamic registration, or the server refused it: the client the mail server's administrator registered. -->
                                <Field
                                    purpose="identifier"
                                    label={t('mail_settings.field.client_id')}
                                    bind:value={clientId}
                                    hint={t('mail_settings.device.client_hint')}
                                    error={errors.client_id ?? null}
                                />
                            {/if}
                            <button
                                type="button"
                                class="tr-button tr-button--primary self-start"
                                disabled={
                                    busy !== '' ||
                                    ((!pending.registers || askClientId) &&
                                        clientId.trim() === '')
                                }
                                onclick={() =>
                                    send(
                                        'post',
                                        '/settings/mail/device',
                                        pending?.registers && !askClientId
                                            ? shown
                                            : {
                                                  client_id: clientId,
                                                  ...shown,
                                              },
                                        'device',
                                    )
                                }
                            >
                                {busy === 'device'
                                    ? t('mail_settings.device.starting')
                                    : t('mail_settings.device.start')}
                            </button>
                        {/if}
                    {/if}
                    {#if errors.device}
                        <p class="tr-field-error" role="alert">
                            {errors.device}
                        </p>
                    {/if}

                    {#if pending.methods.includes('code')}
                        <details class="tr-details">
                            <summary>{t('mail_settings.code.title')}</summary>
                            <p class="tr-field-hint">
                                {t('mail_settings.code.lead')}
                                <code class="tr-code">{callbackUrl}</code>
                            </p>
                            <Field
                                purpose="identifier"
                                label={t('mail_settings.field.client_id')}
                                bind:value={clientId}
                                error={errors.client_id ?? errors.code ?? null}
                            />
                            <button
                                type="button"
                                class="tr-button self-start"
                                disabled={busy !== '' || clientId.trim() === ''}
                                onclick={() =>
                                    send(
                                        'post',
                                        '/settings/mail/code',
                                        { client_id: clientId, ...shown },
                                        'code',
                                    )
                                }
                            >
                                {t('mail_settings.code.start')}
                            </button>
                        </details>
                    {/if}

                    <details class="tr-details" bind:open={secretOpen}>
                        <summary>{t('mail_settings.secret.title')}</summary>
                        <Segmented
                            id="secret-method"
                            label={t('mail_settings.secret.method')}
                            options={secretMethods}
                            bind:value={secretMethod}
                        />
                        {#if secretMethod === 'password'}
                            <Field
                                purpose="username"
                                label={t('mail_settings.field.username')}
                                bind:value={secretUser}
                                error={errors.jmap_username ?? null}
                            />
                        {/if}
                        <Field
                            purpose="password"
                            label={t(`mail_settings.field.${secretMethod}`)}
                            bind:value={secret}
                            error={errors.secret ?? null}
                        />
                        <button
                            type="button"
                            class="tr-button self-start"
                            disabled={busy !== '' || secret === ''}
                            onclick={() =>
                                send(
                                    'post',
                                    '/settings/mail/secret',
                                    {
                                        method: secretMethod,
                                        jmap_username: secretUser,
                                        secret,
                                        ...shown,
                                    },
                                    'secret',
                                    () => (secret = ''),
                                )
                            }
                        >
                            {t('mail_settings.secret.connect')}
                        </button>
                    </details>
                </div>
            {/if}
        {:else}
            <form
                class="flex flex-col gap-4"
                onsubmit={(event) => {
                    event.preventDefault();
                    send(
                        'put',
                        '/settings/mail/smtp',
                        {
                            host: smtp.host,
                            port: Number(smtp.port),
                            encryption: smtp.encryption,
                            smtp_username: smtp.username,
                            password: smtp.password,
                            from_address: smtp.from_address,
                            from_name: smtp.from_name,
                        },
                        'smtp',
                        () => (smtp.password = ''),
                    );
                }}
            >
                <div class="tr-settings-grid tr-settings-grid--two">
                    <Field
                        purpose="host"
                        label={t('mail_settings.field.host')}
                        bind:value={smtp.host}
                        error={errors.host ?? null}
                        required
                    />
                    <Field
                        purpose="number"
                        label={t('mail_settings.field.port')}
                        bind:value={smtp.port}
                        error={errors.port ?? null}
                        required
                    />
                </div>
                <Segmented
                    id="encryption"
                    label={t('mail_settings.smtp.encryption.label')}
                    options={encryptions}
                    bind:value={smtp.encryption}
                    hint={t('mail_settings.smtp.encryption.hint')}
                />
                <div class="tr-settings-grid tr-settings-grid--two">
                    <Field
                        purpose="username"
                        label={t('mail_settings.field.username')}
                        bind:value={smtp.username}
                        error={errors.smtp_username ?? null}
                    />
                    <Field
                        purpose="password"
                        label={t('mail_settings.field.password')}
                        bind:value={smtp.password}
                        required={passwordNeeded}
                        hint={
                            passwordNeeded
                                ? t('mail_settings.hint.password_required')
                                : account.smtp.password_set
                                  ? t('mail_settings.hint.password_kept')
                                  : ''
                        }
                        error={errors.password ?? null}
                    />
                    <Field
                        purpose="email"
                        label={t('mail_settings.field.address')}
                        bind:value={smtp.from_address}
                        error={errors.from_address ?? null}
                        required
                    />
                    <Field
                        purpose="name"
                        label={t('mail_settings.field.name')}
                        bind:value={smtp.from_name}
                        error={errors.from_name ?? null}
                    />
                </div>
                <button
                    type="submit"
                    class="tr-button tr-button--primary self-start"
                    disabled={busy !== ''}
                >
                    {t('mail_settings.smtp.save')}
                </button>
            </form>
        {/if}
    </section>

    <section aria-labelledby="h-policy" class="tr-panel">
        <h2 id="h-policy" class="tr-panel-title">
            {t('mail_settings.policy.title')}
        </h2>
        <Segmented
            id="without-key"
            rowsOnPhone
            label={t('mail_settings.policy.label')}
            options={policies}
            bind:value={withoutKey}
            hint={t(`mail_settings.policy.hint.${withoutKey}`)}
            error={errors.without_key ?? null}
        />
        <label class="tr-check">
            <input type="checkbox" bind:checked={allowPrivate} />
            <span>{t('mail_settings.policy.private_hosts')}</span>
        </label>
        <p class="tr-field-hint">
            {t('mail_settings.policy.private_hosts_hint')}
        </p>
        <button
            type="button"
            class="tr-button self-start"
            disabled={
                busy !== '' ||
                (withoutKey === policy.without_key &&
                    allowPrivate === policy.allow_private_hosts)
            }
            onclick={() =>
                send(
                    'put',
                    '/settings/mail/policy',
                    {
                        without_key: withoutKey,
                        allow_private_hosts: allowPrivate,
                    },
                    'policy',
                )
            }
        >
            {t('mail_settings.policy.save')}
        </button>
    </section>
</div>
