<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'connections.title' };
</script>

<script lang="ts">
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import { Link, page, router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import AppHead from '@/components/AppHead.svelte';
    import ConnectionState from '@/components/ConnectionState.svelte';
    import SyncthingFolders from '@/components/connections/SyncthingFolders.svelte';
    import OpenLink from '@/components/OpenLink.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import Segmented from '@/components/ui/Segmented.svelte';
    import type { ConnectionDetail, Kind, TestAnswer } from '@/lib/connections';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import {
        errorKey,
        pollPlexLink,
        slugFrom,
        startPlexLink,
        testConnection,
        testDraft,
    } from '@/lib/connections';
    import { locale, t } from '@/lib/i18n';

    // The detail page of one connection (Connection-Edit.dc.html), also the
    // form for a new one. The key is written and never read back: the page
    // only knows that one is stored. A changed address needs the key typed
    // again (the server enforces it; the form says so up front). Plex has no
    // key to look up: the person signs in at plex.tv with a PIN, which creates
    // the token (shown as "signed in since"); pasting one is the second way.
    // Saving tests the typed values first; a failed test stops the save and
    // offers "Save anyway" (the server stores the real failure as the status).
    let {
        connection,
        kind,
        satellites,
        can_manage,
    }: {
        connection: ConnectionDetail | null;
        kind: Kind;
        satellites: { id: number; name: string }[];
        can_manage: boolean;
    } = $props();

    const placeholders: Record<Kind, string> = {
        plex: 'https://plex.example.invalid:32400',
        sonarr: 'http://sonarr.example.invalid:8989',
        radarr: 'http://radarr.example.invalid:7878',
        prowlarr: 'http://prowlarr.example.invalid:9696',
        syncthing: 'http://syncthing.example.invalid:8384',
    };
    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );
    const isNew = $derived(connection === null);
    const kindName = $derived(t(`connections.kind.${kind}`));

    // svelte-ignore state_referenced_locally
    let name = $state(connection?.name ?? '');
    // svelte-ignore state_referenced_locally
    let slug = $state(connection?.slug ?? '');
    // svelte-ignore state_referenced_locally
    let slugTouched = $state(connection !== null);
    // svelte-ignore state_referenced_locally
    let address = $state(connection?.base_url ?? '');
    // svelte-ignore state_referenced_locally
    let external = $state(connection?.external_url ?? '');
    let key = $state('');
    // svelte-ignore state_referenced_locally
    let replacing = $state(connection === null || !connection.has_key);
    // svelte-ignore state_referenced_locally
    let where = $state(
        connection?.via_satellite_id ? String(connection.via_satellite_id) : '',
    );
    let busy = $state(false);
    // Plex: the field of the token is closed while a token from the sign-in is stored; "replace by hand" opens it.
    let pasting = $state(false);

    // The same component shows the form of a new connection and, after saving, its detail page, and a
    // reload hands it new props: what the form holds follows the connection it is given.
    // A failed save hands the same stored connection back; only a different one (or a saved change) resets the form,
    // so that what was typed survives a validation error.
    let followed: string | null = null;
    $effect(() => {
        const c = connection;
        const signature = c
            ? JSON.stringify([
                  c.slug,
                  c.name,
                  c.base_url,
                  c.external_url ?? null,
                  c.via_satellite_id,
                  c.has_key,
                  c.key_set_at,
              ])
            : 'new';
        if (signature === followed) {
            return;
        }
        followed = signature;
        untrack(() => {
            name = c?.name ?? '';
            slug = c?.slug ?? '';
            slugTouched = c !== null;
            address = c?.base_url ?? '';
            external = c?.external_url ?? '';
            key = '';
            replacing = c === null || !c.has_key;
            where = c?.via_satellite_id ? String(c.via_satellite_id) : '';
            answer = c && c.state !== 'unchecked' ? c : null;
        });
    });

    $effect(() => {
        if (!slugTouched) {
            slug = slugFrom(name);
        }
    });

    const viaSatellite = $derived(where !== '');
    const targetChanged = $derived(
        connection !== null &&
            targetOf(address) !== targetOf(connection.base_url),
    );
    const dirty = $derived(
        connection !== null &&
            (name !== connection.name ||
                slug !== connection.slug ||
                address !== connection.base_url ||
                external !== (connection.external_url ?? '') ||
                key !== '' ||
                where !==
                    (connection.via_satellite_id
                        ? String(connection.via_satellite_id)
                        : '')),
    );
    const keyField = $derived(!viaSatellite);
    // Plex has no key to type: another address drops the stored token, and the person signs in again or pastes one.
    const needsKeyAgain = $derived(
        keyField && kind !== 'plex' && !isNew && targetChanged && key === '',
    );
    const dropsPlexToken = $derived(
        kind === 'plex' &&
            !isNew &&
            targetChanged &&
            key === '' &&
            (connection?.has_key ?? false),
    );
    // The PIN of plex.tv is only run against an address that is protected in transit; pasting stays possible.
    const plexNeedsHttps = $derived(
        kind === 'plex' &&
            connection !== null &&
            !connection.base_url.toLowerCase().startsWith('https://'),
    );

    function targetOf(value: string): string {
        try {
            // As the server compares (ConnectionAddress::sameAddress): origin and path, a trailing slash does not count.
            const url = new URL(value);

            return url.origin + url.pathname.replace(/\/+$/, '');
        } catch {
            return value;
        }
    }

    function payload(
        saveAnyway = false,
    ): Record<string, string | number | boolean | null> {
        return {
            ...(saveAnyway ? { save_anyway: true } : {}),
            ...(isNew ? { kind } : {}),
            name,
            slug,
            base_url: address,
            external_url: external.trim() === '' ? null : external.trim(),
            api_key: keyField && key !== '' ? key : null,
            via_satellite_id: viaSatellite ? Number(where) : null,
        };
    }

    async function save(saveAnyway = false): Promise<void> {
        if (busy || !can_manage) {
            return;
        }
        // A satellite sends its own key to the address: where it goes needs a fresh second factor.
        const satelliteChanged =
            viaSatellite &&
            (connection === null ||
                targetChanged ||
                where !== String(connection.via_satellite_id ?? ''));
        if (
            satelliteChanged &&
            !(await ensureConfirmed(
                'satellite_connection',
                t('confirmation.action.satellite_connection'),
            ))
        ) {
            return;
        }
        // A stored key or token is sent to the address: pointing it elsewhere needs a fresh second factor.
        if (
            !viaSatellite &&
            !isNew &&
            targetChanged &&
            (connection?.has_key ?? false) &&
            !(await ensureConfirmed(
                'connection_address',
                t('confirmation.action.connection_address'),
            ))
        ) {
            return;
        }
        busy = true;
        const options = {
            preserveScroll: true,
            // The typed key stays while the save came back with an error (a failed test offers "save anyway" with it).
            onSuccess: () => {
                key = '';
            },
            onFinish: () => {
                busy = false;
            },
        };
        if (connection === null) {
            router.post('/admin/connections', payload(saveAnyway), options);
        } else {
            router.put(
                `/admin/connections/${connection.slug}`,
                payload(saveAnyway),
                options,
            );
        }
    }

    // --- test ----------------------------------------------------------------

    let testing = $state(false);
    // svelte-ignore state_referenced_locally
    let answer = $state<TestAnswer | null>(
        connection && connection.state !== 'unchecked' ? connection : null,
    );
    let testFailed = $state(false);

    // What the form holds is what is tested: an untouched form of a stored connection asks the stored test (which is
    // kept as its status); typed values, and every new connection, ask the draft test, which writes nothing.
    async function test(): Promise<void> {
        if (testing || !can_manage) {
            return;
        }
        // A satellite that is sent somewhere new needs the same fresh confirmation as saving it.
        const satelliteMoved =
            viaSatellite &&
            (connection === null ||
                targetChanged ||
                where !== String(connection.via_satellite_id ?? ''));
        if (
            satelliteMoved &&
            !(await ensureConfirmed(
                'satellite_connection',
                t('confirmation.action.satellite_connection'),
            ))
        ) {
            return;
        }
        testing = true;
        testFailed = false;
        const result =
            connection !== null && !dirty
                ? await testConnection(connection.slug)
                : await testDraft({
                      kind,
                      slug: connection?.slug ?? null,
                      base_url: address,
                      api_key: keyField && key !== '' ? key : null,
                      via_satellite_id: viaSatellite ? Number(where) : null,
                  });
        testing = false;
        if (result === 'throttled') {
            // The rate limit has its toast (lib/throttled.ts); the test did not fail.
            return;
        }
        if (result === null) {
            testFailed = true;

            return;
        }
        answer = result;
    }

    // --- plex ----------------------------------------------------------------

    let plexNote = $state<
        | 'waiting'
        | 'linked'
        | 'failed'
        | 'expired'
        | 'wrong_server'
        | 'not_owned'
        | null
    >(null);
    let plexUrl = $state<string | null>(null);
    let stopped = false;
    let timer: ReturnType<typeof setTimeout> | undefined;

    onDestroy(() => {
        stopped = true;
        clearTimeout(timer);
    });

    async function plexSignIn(): Promise<void> {
        if (!connection || plexNote === 'waiting') {
            return;
        }
        const slugNow = connection.slug;
        const pin = await startPlexLink(slugNow);
        if (pin === 'throttled') {
            return;
        }
        if (pin === null) {
            plexNote = 'failed';

            return;
        }
        plexUrl = pin.auth_url;
        plexNote = 'waiting';
        window.open(pin.auth_url, '_blank', 'noopener,noreferrer');
        const deadline = Date.now() + pin.expires_in * 1000;
        const look = async (): Promise<void> => {
            if (stopped) {
                return;
            }
            if (Date.now() > deadline) {
                plexNote = 'expired';

                return;
            }
            const poll = await pollPlexLink(slugNow, pin.pin_id);
            if (stopped) {
                return;
            }
            if (poll === 'throttled') {
                // The limit of this instance, not an answer of plex.tv: look again after a pause, the PIN is still open.
                timer = setTimeout(look, 10_000);

                return;
            }
            if (
                poll === 'refused' ||
                poll === 'failed' ||
                poll === 'wrong_server' ||
                poll === 'not_owned'
            ) {
                plexNote = poll === 'refused' ? 'expired' : poll;

                return;
            }
            if (poll.linked) {
                plexNote = 'linked';
                answer = poll;
                router.reload({ only: ['connection'] });

                return;
            }
            timer = setTimeout(look, 2000);
        };
        timer = setTimeout(look, 2000);
    }

    // --- remove --------------------------------------------------------------

    let removing = $state(false);

    function remove(): void {
        if (connection) {
            router.delete(`/admin/connections/${connection.slug}`, {
                onFinish: () => (removing = false),
            });
        }
    }

    const dateFormat = $derived(
        new Intl.DateTimeFormat(locale(), { dateStyle: 'medium' }),
    );
    const runOptions = $derived([
        { value: '', label: t('connections.run_central') },
        ...satellites.map((s) => ({
            value: String(s.id),
            label: t('connections.run_satellite', { name: s.name }),
        })),
        // A satellite that is revoked is no longer offered, but the connection may still point at it: it can be moved off.
        ...(where !== '' && !satellites.some((s) => String(s.id) === where)
            ? [{ value: where, label: t('connections.run_revoked') }]
            : []),
    ]);
</script>

<AppHead
    title={
        isNew
            ? t('connections.new_title', { kind: kindName })
            : (connection?.name ?? '')
    }
/>

<div class="tr-page">
    <Link href="/connections" class="tr-back">
        <ArrowLeft size={18} aria-hidden="true" />
        <span>{t('connections.back')}</span>
    </Link>

    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title tr-page-title--own">
                {isNew
                    ? t('connections.new_title', { kind: kindName })
                    : connection?.name}
            </h1>
            {#if !isNew && connection}
                <p class="tr-lead">
                    {kindName} · <code>{connection.slug}</code>
                </p>
            {/if}
        </div>
    </header>

    {#if !can_manage}
        <p class="tr-sub">{t('connections.no_manage')}</p>
    {/if}

    <form
        id="tr-connection-form"
        class="tr-panel tr-connection-form"
        onsubmit={(e) => {
            e.preventDefault();
            save();
        }}
    >
        <Field
            purpose="name"
            label={t('connections.name')}
            bind:value={name}
            error={errors.name ?? null}
            disabled={!can_manage}
            required
        />
        <Field
            purpose="identifier"
            label={t('connections.slug')}
            bind:value={slug}
            hint={t(`connections.slug_hint.${kind}`)}
            error={errors.slug ?? null}
            disabled={!can_manage}
            oninput={() => (slugTouched = true)}
            required
        />
        <Field
            purpose="url"
            label={t('connections.address')}
            bind:value={address}
            hint={t(`connections.address_hint.${kind}`)}
            placeholder={placeholders[kind]}
            error={errors.base_url ?? null}
            disabled={!can_manage}
            required
        />
        <div class="flex flex-col gap-1.5">
            <Field
                purpose="url"
                label={t('connections.external')}
                bind:value={external}
                hint={
                    kind === 'plex'
                        ? t('connections.external_hint.plex')
                        : t('connections.external_hint')
                }
                placeholder={placeholders[kind].replace(
                    '.example.invalid',
                    '.example.org',
                )}
                error={errors.external_url ?? null}
                disabled={!can_manage}
            />
            {#if !isNew && connection}
                <OpenLink
                    href={
                        external === (connection.external_url ?? '')
                            ? (connection.open_url ?? null)
                            : null
                    }
                    label={t('connections.open.named', {
                        name: connection.name,
                    })}
                    text={t('connections.open')}
                    hint={t('connections.open.none')}
                />
            {/if}
        </div>

        {#if kind === 'syncthing' && (satellites.length > 0 || where !== '')}
            <Segmented
                id="tr-run-at"
                label={t('connections.run_at')}
                options={runOptions}
                bind:value={where}
                disabled={!can_manage}
                error={errors.via_satellite_id ?? null}
            />
        {/if}

        {#if viaSatellite}
            <p class="tr-sub">{t('connections.satellite_key')}</p>
        {:else if kind === 'plex'}
            <div class="flex flex-col gap-1.5">
                <span class="tr-field-label">{t('connections.key_plex')}</span>
                {#if connection?.has_key}
                    <span class="tr-sub">
                        {t('connections.plex.signed_in', {
                            date: connection.key_set_at
                                ? dateFormat.format(
                                      new Date(connection.key_set_at),
                                  )
                                : '–',
                        })}
                    </span>
                    {#if dropsPlexToken}
                        <p class="tr-sub" role="status">
                            {t('connections.plex.address_drops_token')}
                        </p>
                    {/if}
                {:else if connection}
                    <span class="tr-sub">
                        {t('connections.plex.not_signed_in')}
                    </span>
                {:else}
                    <span class="tr-sub">
                        {t('connections.plex.sign_in_after_save')}
                    </span>
                {/if}
                {#if connection && can_manage}
                    <div class="tr-actions">
                        <button
                            type="button"
                            class="tr-button"
                            onclick={plexSignIn}
                            disabled={plexNote === 'waiting' || plexNeedsHttps}
                            aria-describedby={
                                plexNeedsHttps ? 'plex-https-note' : undefined
                            }
                        >
                            {connection.has_key
                                ? t('connections.plex.sign_in_again')
                                : t('connections.plex.sign_in')}
                        </button>
                        {#if connection.has_key && !pasting}
                            <button
                                type="button"
                                class="tr-button"
                                onclick={() => (pasting = true)}
                            >
                                {t('connections.plex.manual')}
                            </button>
                        {/if}
                    </div>
                    {#if plexNeedsHttps}
                        <p id="plex-https-note" class="tr-sub">
                            {t('connections.plex.https_required')}
                        </p>
                    {/if}
                {/if}
                <div role="status" class="flex flex-col gap-1.5">
                    {#if plexNote === 'waiting'}
                        <span class="tr-sub">
                            {t('connections.plex.waiting')}
                        </span>
                        {#if plexUrl}
                            <a
                                class="tr-row-link"
                                href={plexUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                {t('connections.plex.open')}
                            </a>
                        {/if}
                    {:else if plexNote}
                        <span
                            class={
                                plexNote === 'linked' ? 'tr-sub' : 'tr-error'
                            }
                        >
                            {t(`connections.plex.${plexNote}`)}
                        </span>
                    {/if}
                </div>
                {#if !connection?.has_key || pasting}
                    <Field
                        purpose="api-key"
                        label={t('connections.key_plex')}
                        bind:value={key}
                        hint={t('connections.plex.paste_hint')}
                        error={errors.api_key ?? null}
                        disabled={!can_manage}
                    />
                {/if}
            </div>
        {:else if connection?.has_key && !replacing}
            <div class="flex flex-col gap-1.5">
                <span class="tr-field-label">{t('connections.key')}</span>
                <div class="flex items-center justify-between gap-3">
                    <span class="tr-sub">
                        {t('connections.key_set', {
                            date: connection.key_set_at
                                ? dateFormat.format(
                                      new Date(connection.key_set_at),
                                  )
                                : '–',
                        })}
                    </span>
                    {#if can_manage}
                        <button
                            type="button"
                            class="tr-button shrink-0"
                            onclick={() => (replacing = true)}
                        >
                            {t('connections.key_replace')}
                        </button>
                    {/if}
                </div>
                {#if targetChanged}
                    <p class="tr-error" role="alert">
                        {t('connections.key_new_address')}
                    </p>
                {/if}
            </div>
        {:else}
            <Field
                purpose="api-key"
                label={t('connections.key')}
                bind:value={key}
                hint={
                    needsKeyAgain
                        ? t('connections.key_new_address')
                        : t(`connections.key_hint.${kind}`)
                }
                error={errors.api_key ?? null}
                disabled={!can_manage}
                required={isNew || needsKeyAgain}
            />
        {/if}

        {#if errors.connection_test}
            <div
                class="tr-panel-note"
                role="alert"
                data-refusal="connection_test"
            >
                <p class="tr-error">
                    {t('connections.save_blocked')}
                    {t(`connections.error.${errors.connection_test}`)}
                </p>
                <p class="tr-sub">{t('connections.save_blocked_hint')}</p>
                {#if can_manage}
                    <button
                        type="button"
                        class="tr-button"
                        disabled={busy}
                        onclick={() => save(true)}
                    >
                        {t('connections.save_anyway')}
                    </button>
                {/if}
            </div>
        {/if}

        {#if can_manage}
            <div class="tr-actions">
                <button
                    type="submit"
                    class="tr-button tr-button--primary"
                    disabled={busy}
                >
                    {isNew ? t('connections.create') : t('connections.save')}
                </button>
                <Link href="/connections" class="tr-button">
                    {t('connections.cancel')}
                </Link>
            </div>
        {/if}
    </form>

    <section class="tr-panel" aria-labelledby="h-conn-link">
        <h2 id="h-conn-link" class="tr-panel-title">
            {t('connections.link_audience.title')}
        </h2>
        <p class="tr-sub">{t('connections.link_audience.text')}</p>
    </section>

    <section class="tr-panel" aria-labelledby="h-conn-test">
        <div class="tr-panel-head">
            <h2 id="h-conn-test" class="tr-panel-title">
                {t('connections.test_title')}
            </h2>
            <span class="tr-sub">{t('connections.test_note')}</span>
        </div>
        <div class="tr-actions">
            {#if can_manage}
                <button
                    type="button"
                    class="tr-button"
                    onclick={test}
                    disabled={testing}
                >
                    {testing ? t('connections.testing') : t('connections.test')}
                </button>
            {/if}
        </div>
        <div role="status" class="flex flex-col gap-1.5">
            {#if testing}
                <span class="tr-sub">{t('connections.testing')}</span>
            {:else if testFailed}
                <span class="tr-error">
                    {t('connections.error.unreachable')}
                </span>
            {:else if answer}
                <ConnectionState state={answer.state} />
                {#if answer.state === 'ok'}
                    <span class="tr-sub">
                        {t('connections.version', {
                            version: answer.version ?? '–',
                        })}{answer.latency_ms !== null
                            ? ` · ${answer.latency_ms} ms`
                            : ''}
                    </span>
                {:else}
                    <span class="tr-error">{t(errorKey(answer))}</span>
                {/if}
            {:else}
                <ConnectionState state="unchecked" />
            {/if}
            {#if dirty || isNew}
                <span class="tr-sub">{t('connections.unsaved')}</span>
            {/if}
        </div>
    </section>

    {#if kind === 'syncthing' && connection}
        <SyncthingFolders
            slug={connection.slug}
            source={`${connection.base_url}|${connection.via_satellite_id ?? ''}`}
        />
    {/if}

    {#if connection && can_manage}
        <section class="tr-danger-zone" aria-labelledby="h-conn-danger">
            <div>
                <h2 id="h-conn-danger" class="tr-panel-title">
                    {t('connections.danger')}
                </h2>
                <p class="text-ink-2">{t('connections.danger_text')}</p>
            </div>
            <button
                type="button"
                class="tr-button tr-button--danger"
                onclick={() => (removing = true)}
            >
                {t('connections.remove')}
            </button>
        </section>
    {/if}
</div>

<Dialog
    open={removing && connection !== null}
    title={t('connections.remove_title', { name: connection?.name ?? '' })}
    onclose={() => (removing = false)}
>
    <p>{t('connections.remove_confirm')}</p>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (removing = false)}
        >
            {t('connections.keep')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={remove}
        >
            {t('connections.remove_now')}
        </button>
    {/snippet}
</Dialog>
