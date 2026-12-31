<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { tick } from 'svelte';
    import { toast } from 'svelte-sonner';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import {
        emptyForm,
        formOf,
        LOGO_TYPES,
        MFA_TRUSTS,
        needsProof,
        payload,
        secretNeeded,
        shortIssuer,
        slugFrom,
    } from '@/lib/oidc-providers';
    import type {
        MfaTrust,
        OidcProviderForm,
        OidcProviderRow,
    } from '@/lib/oidc-providers';

    /**
     * The part "OIDC-Anbieter" of the sign-in settings (Settings-Auth.dc.html,
     * task 13): every provider with its switch (shown on the sign-in page or
     * not) and its trust in the provider's second factor, both saved at once;
     * below, the form of the provider picked (or of a new one), with the
     * address to register at the provider, the auto-link option and its
     * warning, the logo (uploaded on its own, once the provider exists), and
     * the danger zone. The client secret never comes back to
     * the page: an empty field keeps it. Adding a provider and changing a
     * security setting asks for a fresh second factor first (ConfirmDialog).
     */
    let { providers }: { providers: OidcProviderRow[] } = $props();

    // The provider whose switch was used last: its switch is described by the refusal under the list.
    let switched = $state<number | null>(null);
    const errors = $derived(
        (page.props as { errors?: { oidc?: Record<string, string> } }).errors
            ?.oidc ?? {},
    );

    let picked = $state<number | null>(null);
    let form = $state<OidcProviderForm>(emptyForm());
    // The state of the provider the form was filled from: the server refuses the save when it is no longer stored.
    let formVersion = $state<string | null>(null);
    // Counts each new filling of the form: an answer that comes later must not touch another filling.
    let filled = $state(0);
    // The filling whose change was refused: only its fields show the errors. The errors of the page before
    // anything was sent belong to the first filling.
    let refusedFilling = $state(0);
    const fieldErrors: Record<string, string> = $derived(
        refusedFilling === filled ? errors : {},
    );
    // Where the last change came from: its refusal is shown there.
    let fromForm = $state(false);
    let slugTouched = $state(false);
    let busy = $state(false);
    let removing = $state(false);
    let nameInput = $state<HTMLInputElement | null>(null);

    const current = $derived(providers.find((p) => p.id === picked) ?? null);

    function pick(row: OidcProviderRow): void {
        picked = row.id;
        form = formOf(row);
        formVersion = row.version;
        filled++;
        slugTouched = true;
        void focusForm();
    }

    function addNew(): void {
        picked = null;
        form = emptyForm(providers.length);
        filled++;
        slugTouched = false;
        void focusForm();
    }

    async function focusForm(): Promise<void> {
        await tick();
        document
            .getElementById('oidc-edit')
            ?.scrollIntoView({ block: 'start' });
        nameInput?.focus();
    }

    function nameChanged(): void {
        if (!slugTouched) {
            form.slug = slugFrom(form.display_name);
        }
    }

    /** A security setting (issuer, client, trust, max_age, auto-link) or a new provider needs a fresh second factor. */
    async function confirmed(
        form: OidcProviderForm,
        row: OidcProviderRow | null,
    ): Promise<boolean> {
        return (
            !needsProof(form, row) ||
            ensureConfirmed(
                'oidc_provider',
                t('confirmation.action.oidc_provider'),
            )
        );
    }

    /*
     * The changes of the providers go out one after the other. Inertia runs one visit at a time and drops the
     * running one for a new one, after the server may have saved it already; and a change sent before the answer
     * would name a state that is no longer stored, so the person's own change would count as somebody else's.
     */
    type Outcome = 'saved' | 'unsaved' | 'skipped';
    type Draft = { form: OidcProviderForm; version: string | null };
    type Write = {
        id: number | null;
        name: string;
        draft?: Draft;
        run: () => Promise<Outcome>;
        dropped?: () => void;
    };
    let queued: Write[] = [];
    let writing = false;

    function write(job: Write): void {
        queued.push(job);
        void next();
    }

    async function next(): Promise<void> {
        const job = writing ? undefined : queued.shift();
        if (!job) {
            return;
        }
        writing = true;
        const outcome = await job.run();
        // What waited for a change that was not saved is not sent after it blindly.
        const behind =
            outcome === 'unsaved' && job.id !== null
                ? queued.filter((other) => other.id === job.id)
                : [];
        if (behind.length > 0) {
            queued = queued.filter((other) => !behind.includes(other));
            behind.forEach((other) => other.dropped?.());
            toast.error(t('oidc.not_sent', { name: job.name }));
        }
        writing = false;
        if (job.id !== null && !queued.some((other) => other.id === job.id)) {
            await showStored(job.id);
        }
        void next();
    }

    type Options = {
        preserveScroll: boolean;
        errorBag: string;
        onSuccess: () => void;
        onError: (refused?: Record<string, string>) => void;
        onFinish: () => void;
    };

    /** One visit; also answered when Inertia dropped it or it got no answer. */
    function visit(
        send: (options: Options) => void,
        refused: (errors: Record<string, string>) => void = () => {},
    ): Promise<Outcome> {
        return new Promise((resolve) => {
            let outcome: Outcome = 'unsaved';
            send({
                preserveScroll: true,
                errorBag: 'oidc',
                onSuccess: () => (outcome = 'saved'),
                onError: (errors) => refused(errors ?? {}),
                onFinish: () => resolve(outcome),
            });
        });
    }

    /** A refusal at the fields of the filling it came for; another filling gets it by the provider's name. */
    function refuse(
        filling: number,
        name: string,
        refused: Record<string, string>,
    ): void {
        if (filled === filling) {
            refusedFilling = filling;

            return;
        }
        toast.error(
            t('oidc.refused_for', {
                name,
                reason: Object.values(refused)[0] ?? '',
            }),
        );
    }

    /**
     * After an own change of the provider was saved, the form and the changes waiting behind it that showed
     * the state before it now stand on the new state. One that somebody else's change had overtaken before
     * keeps its old state, and the server refuses it.
     */
    function follow(
        before: OidcProviderRow,
        patched: ('enabled' | 'mfa_trust')[],
        saved?: OidcProviderForm,
    ): void {
        const after = providers.find((p) => p.id === before.id);
        if (!after) {
            return;
        }
        const move = (draft: Draft): void => {
            // After a save only the form that was saved: one filled again meanwhile shows the values from before.
            if (
                draft.version !== before.version ||
                (saved && draft.form !== saved)
            ) {
                return;
            }
            draft.version = after.version;
            // A setting the person changed in the form meanwhile stays theirs.
            if (
                patched.includes('enabled') &&
                draft.form.enabled === before.enabled
            ) {
                draft.form.enabled = after.enabled;
            }
            if (
                patched.includes('mfa_trust') &&
                draft.form.mfa_trust === before.mfa_trust
            ) {
                draft.form.mfa_trust = after.mfa_trust;
            }
        };
        if (picked === before.id) {
            const shown = { form, version: formVersion };
            move(shown);
            formVersion = shown.version;
        }
        queued.forEach((job) => {
            if (job.id === before.id && job.draft) {
                move(job.draft);
            }
        });
    }

    // One save of the form at a time, also while it waits its turn.
    let saving = false;

    function save(event: SubmitEvent): void {
        event.preventDefault();
        if (saving) {
            return;
        }
        saving = true;
        const id = picked;
        const filling = filled;
        const draft: Draft = { form, version: formVersion };
        const name = current?.display_name ?? form.display_name;
        const done = (): void => {
            saving = false;
            busy = false;
        };
        write({
            id,
            name,
            draft,
            dropped: done,
            run: async () => {
                const row = providers.find((p) => p.id === id) ?? null;
                if (!(await confirmed(draft.form, row))) {
                    done();

                    return 'skipped';
                }
                // Only now: the dialog returns the focus to the button, which has to take it.
                busy = true;
                fromForm = true;
                switched = null;
                refusedFilling = -1;
                const sent = draft.version;
                const outcome = await visit(
                    (options) =>
                        id === null
                            ? router.post(
                                  '/settings/sign-in/oidc',
                                  payload(draft.form),
                                  options,
                              )
                            : router.put(
                                  `/settings/sign-in/oidc/${id}`,
                                  { ...payload(draft.form), version: sent },
                                  options,
                              ),
                    (refused) => refuse(filling, name, refused),
                );
                if (outcome === 'saved' && row && sent === row.version) {
                    follow(row, [], draft.form);
                }
                done();

                return outcome;
            },
        });
    }

    /** The switch and the trust of one provider: saved at once, the secret kept. */
    function change(
        row: OidcProviderRow,
        patch: { enabled?: boolean; mfa_trust?: MfaTrust },
    ): void {
        const id = row.id;
        write({
            id,
            name: row.display_name,
            run: async () => {
                const before = providers.find((p) => p.id === id) ?? row;
                const next = { ...formOf(before), ...patch };
                if (!(await confirmed(next, before))) {
                    return 'skipped';
                }
                if (patch.enabled !== undefined) {
                    switched = id;
                }
                fromForm = false;
                refusedFilling = -1;
                const outcome = await visit((options) =>
                    router.put(
                        `/settings/sign-in/oidc/${id}`,
                        { ...payload(next), version: before.version },
                        options,
                    ),
                );
                if (outcome === 'saved') {
                    follow(
                        before,
                        Object.keys(patch) as ('enabled' | 'mfa_trust')[],
                    );
                }

                return outcome;
            },
        });
    }

    /**
     * The switch and the trust of one provider show what the server holds:
     * after a cancel, a refusal or a failed request the browser still shows
     * the choice that was tried.
     */
    async function showStored(id: number): Promise<void> {
        await tick();
        const row = providers.find((p) => p.id === id);
        if (!row) {
            return;
        }
        const toggle = document.querySelector<HTMLInputElement>(
            `input[data-switch="${id}"]`,
        );
        if (toggle) {
            toggle.checked = row.enabled;
        }
        document
            .querySelectorAll<HTMLInputElement>(`input[name="trust-${id}"]`)
            .forEach(
                (radio) => (radio.checked = radio.value === row.mfa_trust),
            );
    }

    /** Uploads the chosen image as the provider's logo at once; the server checks its content. */
    function uploadLogo(event: Event): void {
        const field = event.currentTarget as HTMLInputElement;
        const file = field.files?.[0];
        if (!current || !file) {
            return;
        }
        const { id, display_name: name } = current;
        const filling = filled;
        write({
            id,
            name,
            run: async () => {
                refusedFilling = -1;
                const outcome = await visit(
                    (options) =>
                        router.post(
                            `/settings/sign-in/oidc/${id}/logo`,
                            { logo: file },
                            { ...options, forceFormData: true },
                        ),
                    (refused) => refuse(filling, name, refused),
                );
                field.value = '';

                return outcome;
            },
        });
    }

    function removeLogo(): void {
        if (!current) {
            return;
        }
        const { id, display_name: name } = current;
        write({
            id,
            name,
            run: () =>
                visit((options) =>
                    router.delete(`/settings/sign-in/oidc/${id}/logo`, options),
                ),
        });
    }

    /** Removing takes every account's way in through the provider: a fresh second factor first. */
    async function remove(): Promise<void> {
        if (!current) {
            return;
        }
        const { id, display_name: name } = current;
        if (
            !(await ensureConfirmed(
                'oidc_provider',
                t('confirmation.action.oidc_provider'),
            ))
        ) {
            return;
        }
        write({
            id,
            name,
            run: async () => {
                const outcome = await visit((options) =>
                    router.delete(`/settings/sign-in/oidc/${id}`, options),
                );
                if (outcome === 'saved') {
                    removing = false;
                    addNew();
                }

                return outcome;
            },
        });
    }

    function meta(row: OidcProviderRow): string {
        if (!row.enabled) {
            return t('oidc.list.off');
        }

        return [
            t('oidc.list.client', { id: row.client_id }),
            row.has_secret ? t('oidc.list.secret') : t('oidc.list.no_secret'),
            t('oidc.list.users', { count: String(row.users) }),
        ].join(' · ');
    }
</script>

<section aria-labelledby="h-oidc" class="tr-panel">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex min-w-0 flex-col gap-1">
            <h2 id="h-oidc" class="tr-panel-title">{t('oidc.title')}</h2>
            <p class="tr-sub">{t('oidc.lead')}</p>
        </div>
        <button type="button" class="tr-button" onclick={addNew}>
            {t('oidc.add')}
        </button>
    </div>

    {#if providers.length === 0}
        <p class="tr-sub">{t('oidc.empty')}</p>
    {:else}
        <ul class="tr-oidc-list">
            {#each providers as row (row.id)}
                <li class="tr-oidc-row">
                    <div
                        class="flex flex-wrap items-start justify-between gap-3"
                    >
                        <span class="flex min-w-0 flex-col gap-1">
                            <a
                                id="oidc-{row.id}"
                                href="#oidc-edit"
                                class="tr-oidc-name"
                                onclick={(e) => (e.preventDefault(), pick(row))}
                            >
                                {row.display_name}
                            </a>
                            <code class="tr-oidc-issuer" title={row.issuer}>
                                {shortIssuer(row.issuer)}
                            </code>
                            <span class="tr-sub tr-oidc-meta">{meta(row)}</span>
                        </span>
                        <label class="tr-check">
                            <input
                                type="checkbox"
                                role="switch"
                                class="tr-switch"
                                checked={row.enabled}
                                data-switch={row.id}
                                aria-labelledby="oidc-{row.id}"
                                aria-describedby={
                                    errors.enabled && switched === row.id
                                        ? 'oidc-enabled-error'
                                        : undefined
                                }
                                onchange={(e) =>
                                    change(row, {
                                        enabled: (
                                            e.currentTarget as HTMLInputElement
                                        ).checked,
                                    })
                                }
                            />
                            <span class="tr-sub">
                                {row.enabled
                                    ? t('oidc.list.shown')
                                    : t('oidc.list.hidden')}
                            </span>
                        </label>
                    </div>
                    <fieldset class="tr-oidc-trust">
                        <legend class="font-bold">
                            {t('oidc.trust.legend')}
                        </legend>
                        {#each MFA_TRUSTS as trust (trust)}
                            <label class="tr-choice-option">
                                <input
                                    type="radio"
                                    name="trust-{row.id}"
                                    value={trust}
                                    checked={row.mfa_trust === trust}
                                    onchange={() =>
                                        change(row, { mfa_trust: trust })
                                    }
                                />
                                <span class="flex flex-col">
                                    <span>{t('oidc.trust.' + trust)}</span>
                                    <span class="tr-sub">
                                        {t('oidc.trust.' + trust + '_hint')}
                                    </span>
                                </span>
                            </label>
                        {/each}
                    </fieldset>
                </li>
            {/each}
        </ul>
        {#if errors.enabled && !fromForm}
            <p id="oidc-enabled-error" class="tr-field-error" role="alert">
                {errors.enabled}
            </p>
        {/if}
        <p class="tr-sub">{t('oidc.trust.note')}</p>
    {/if}

    <section id="oidc-edit" aria-labelledby="h-oedit" class="tr-oidc-edit">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 id="h-oedit" class="font-bold">
                {current
                    ? t('oidc.edit.title', { name: current.display_name })
                    : t('oidc.edit.new')}
            </h3>
            {#if current}
                <span class="tr-sub">
                    {t('oidc.list.users', { count: String(current.users) })}
                </span>
            {/if}
        </div>
        <form class="flex flex-col gap-3" onsubmit={save} novalidate>
            <div class="tr-oidc-grid">
                <Field
                    purpose="name"
                    label={t('oidc.field.display_name')}
                    bind:value={form.display_name}
                    bind:input={nameInput}
                    oninput={nameChanged}
                    required
                    error={fieldErrors.display_name ?? null}
                />
                <Field
                    purpose="url"
                    label={t('oidc.field.issuer')}
                    bind:value={form.issuer}
                    required
                    error={fieldErrors.issuer ?? null}
                    hint={t('oidc.field.issuer_hint')}
                />
                <Field
                    purpose="identifier"
                    label={t('oidc.field.slug')}
                    bind:value={form.slug}
                    oninput={() => (slugTouched = true)}
                    required
                    error={fieldErrors.slug ?? null}
                    hint={t('oidc.field.slug_hint')}
                />
                <Field
                    purpose="identifier"
                    label={t('oidc.field.client_id')}
                    bind:value={form.client_id}
                    required
                    error={fieldErrors.client_id ?? null}
                />
                <Field
                    purpose="api-key"
                    label={t('oidc.field.client_secret')}
                    bind:value={form.client_secret}
                    required={secretNeeded(form, current)}
                    error={fieldErrors.client_secret ?? null}
                    hint={
                        !current?.has_secret
                            ? ''
                            : secretNeeded(form, current)
                              ? t('oidc.field.client_secret_needed')
                              : t('oidc.field.client_secret_kept')
                    }
                />
                <Field
                    purpose="identifier"
                    label={t('oidc.field.scopes')}
                    bind:value={form.scopes}
                    error={fieldErrors.scopes ?? null}
                />
                <Field
                    purpose="number"
                    label={t('oidc.field.max_age')}
                    bind:value={form.max_age}
                    required
                    error={fieldErrors.max_age ?? null}
                    hint={t('oidc.field.max_age_hint')}
                />
                <Field
                    purpose="number"
                    label={t('oidc.field.sort_order')}
                    bind:value={form.sort_order}
                    required
                    error={fieldErrors.sort_order ?? null}
                />
            </div>
            {#if current}
                <p class="flex flex-col gap-1">
                    <span class="font-bold">{t('oidc.field.callback')}</span>
                    <code class="tr-oidc-issuer">{current.callback_url}</code>
                </p>
            {/if}
            <label class="tr-check">
                <input type="checkbox" bind:checked={form.enabled} />
                <span>{t('oidc.field.enabled')}</span>
            </label>
            <label class="tr-check">
                <input
                    type="checkbox"
                    bind:checked={form.auto_link_by_verified_email}
                    aria-describedby="oidc-autolink-warning"
                />
                <span class="flex flex-col">
                    <span class="font-bold">{t('oidc.field.auto_link')}</span>
                    <span class="tr-sub">{t('oidc.field.auto_link_desc')}</span>
                </span>
            </label>
            <p
                id="oidc-autolink-warning"
                class="tr-oidc-warning"
                role={form.auto_link_by_verified_email ? 'alert' : undefined}
            >
                {t('oidc.field.auto_link_warning')}
            </p>
            {#if fieldErrors.enabled && fromForm}
                <p id="oidc-enabled-error" class="tr-field-error" role="alert">
                    {fieldErrors.enabled}
                </p>
            {/if}
            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="submit"
                    class="tr-button tr-button--primary"
                    disabled={busy}
                >
                    {t('oidc.save')}
                </button>
            </div>
        </form>

        <section aria-labelledby="h-ologo" class="flex flex-col gap-2">
            <h4 id="h-ologo" class="font-bold">{t('oidc.logo.title')}</h4>
            {#if current}
                <div class="flex flex-wrap items-center gap-3">
                    {#if current.logo}
                        <img
                            class="tr-oidc-logo"
                            src={current.logo}
                            alt={t('oidc.logo.current', {
                                name: current.display_name,
                            })}
                            width="32"
                            height="32"
                        />
                    {:else}
                        <span class="tr-sub">{t('oidc.logo.none')}</span>
                    {/if}
                    <label class="tr-button">
                        {current.logo
                            ? t('oidc.logo.replace')
                            : t('oidc.logo.choose')}
                        <input
                            class="sr-only"
                            type="file"
                            accept={LOGO_TYPES}
                            aria-describedby="oidc-logo-hint{fieldErrors.logo
                                ? ' oidc-logo-error'
                                : ''}"
                            onchange={uploadLogo}
                        />
                    </label>
                    {#if current.logo}
                        <button
                            type="button"
                            class="tr-button"
                            onclick={removeLogo}
                        >
                            {t('oidc.logo.remove')}
                        </button>
                    {/if}
                </div>
                <p id="oidc-logo-hint" class="tr-sub">{t('oidc.logo.hint')}</p>
                {#if fieldErrors.logo}
                    <p id="oidc-logo-error" class="tr-field-error" role="alert">
                        {fieldErrors.logo}
                    </p>
                {/if}
            {:else}
                <p class="tr-sub">{t('oidc.logo.after_save')}</p>
            {/if}
        </section>

        {#if current}
            <section aria-labelledby="h-gefahr" class="tr-danger-zone">
                <div class="flex flex-1 flex-col gap-1">
                    <h4 id="h-gefahr" class="font-bold">
                        {t('oidc.danger.title')}
                    </h4>
                    <p class="tr-sub">
                        {current.users > 0
                            ? t('oidc.danger.body_users', {
                                  count: String(current.users),
                              })
                            : t('oidc.danger.body_none')}
                    </p>
                </div>
                <button
                    type="button"
                    class="tr-button tr-button--danger"
                    onclick={() => (removing = true)}
                >
                    {t('oidc.remove', { name: current.display_name })}
                </button>
            </section>
        {/if}
    </section>
</section>

<Dialog
    open={removing}
    title={t('oidc.remove_confirm.title', {
        name: current?.display_name ?? '',
    })}
    onclose={() => (removing = false)}
>
    <p>
        {current && current.users > 0
            ? t('oidc.danger.body_users', { count: String(current.users) })
            : t('oidc.danger.body_none')}
    </p>
    {#if errors.provider}
        <p id="oidc-provider-error" class="tr-field-error" role="alert">
            {errors.provider}
        </p>
    {/if}
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (removing = false)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={remove}
        >
            {t('oidc.remove', { name: current?.display_name ?? '' })}
        </button>
    {/snippet}
</Dialog>

<style>
    /* The file field is hidden; its label is the button and shows the focus. */
    label.tr-button:focus-within {
        outline: var(--tr-focus-ring);
        outline-offset: var(--tr-focus-offset);
    }
    .tr-oidc-logo {
        width: 32px;
        height: 32px;
        object-fit: contain;
    }
    .tr-oidc-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .tr-oidc-row {
        border: 1px solid var(--tr-line);
        border-radius: 10px;
        padding: 12px;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .tr-oidc-name {
        font-weight: 700;
        color: var(--tr-link);
        min-height: 44px;
        display: inline-flex;
        align-items: center;
        overflow-wrap: anywhere;
    }
    .tr-oidc-issuer {
        font-family: var(--tr-font-mono, monospace);
        font-size: 13px;
        overflow-wrap: anywhere;
    }
    .tr-oidc-meta {
        overflow-wrap: anywhere;
    }
    .tr-oidc-trust {
        border: 0;
        margin: 0;
        padding: 0;
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
        gap: 8px;
    }
    .tr-oidc-trust legend {
        margin-bottom: 4px;
    }
    .tr-oidc-edit {
        border-top: 1px solid var(--tr-line);
        padding-top: 16px;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .tr-oidc-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
        gap: 12px;
    }
    .tr-oidc-warning {
        margin: 0;
        padding: 10px 12px;
        border-radius: 10px;
        background: var(--tr-sunken);
        color: var(--tr-ink);
        border-left: 0;
        font-size: 14px;
    }
</style>
