<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export const layout = { title: 'roles.title' };
</script>

<script lang="ts">
    import Check from '@lucide/svelte/icons/check';
    import { page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import DataList from '@/components/ui/DataList.svelte';
    import Dialog from '@/components/ui/Dialog.svelte';
    import Field from '@/components/ui/Field.svelte';
    import type { DataColumn } from '@/lib/data-list';
    import { ensureConfirmed } from '@/lib/confirmation.svelte';
    import { t } from '@/lib/i18n';
    import { useCompact } from '@/lib/media.svelte';

    // Roles and permissions (Roles.dc.html): one column per role. The
    // built-in roles show their fixed permissions; own roles have a box per
    // permission, and only the permissions the signed-in account holds can be
    // ticked (nobody grants what they lack). satellite.execute is never shown
    // as a box: only satellite tokens carry it.
    type Group = { key: string; permissions: string[] };
    type Role = {
        id: number;
        name: string;
        built_in: boolean;
        permissions: string[];
        members: number;
        // Open invitation links its members issued (ADR-0030).
        open_links?: number;
    };

    let {
        groups,
        roles,
        grantable,
        confirm = ensureConfirmed,
    }: {
        groups: Group[];
        roles: Role[];
        grantable: string[];
        confirm?: typeof ensureConfirmed;
    } = $props();

    const errors = $derived(
        ((page.props as { errors?: Record<string, string> }).errors ??
            {}) as Record<string, string>,
    );

    // The boxes as ticked now, per own role; saved together.
    let draft = $state<Record<number, string[]>>({});
    // A role's boxes are taken over only when its stored permissions change: a new role, a refused change or the save
    // of another role brings the props again, and what was ticked and not yet saved stays.
    let followed: Record<number, string> = {};
    $effect(() => {
        const stored: Record<number, string> = {};
        for (const role of roles.filter((r) => !r.built_in)) {
            stored[role.id] = [...role.permissions].sort().join();
            if (stored[role.id] !== followed[role.id]) {
                draft[role.id] = [...role.permissions];
            }
        }
        followed = stored;
    });

    const own = $derived(roles.filter((r) => !r.built_in));
    const changed = $derived(
        own.filter(
            (r) =>
                [...(draft[r.id] ?? [])].sort().join() !==
                [...r.permissions].sort().join(),
        ),
    );

    function roleName(role: Role): string {
        return role.built_in ? t(`roles.name.${role.name}`) : role.name;
    }

    function toggle(role: Role, permission: string, on: boolean): void {
        const current = draft[role.id] ?? [];
        draft[role.id] = on
            ? [...current, permission]
            : current.filter((p) => p !== permission);
    }

    /**
     * Saves the changed own roles one after the other: two visits at once
     * would cancel each other (Inertia keeps one), and only the last role
     * would be saved. What is saved is taken when Save is pressed; a refused
     * change stops the rest, and its message shows.
     */
    function save(): void {
        const queue = changed.map((r) => ({
            id: r.id,
            openLinks: r.open_links ?? 0,
            permissions: [...(draft[r.id] ?? [])],
        }));
        const next = async (): Promise<void> => {
            const item = queue.shift();
            if (item) {
                // Each change needs its own fresh proof; cancelling stops the rest.
                const label =
                    item.openLinks > 0
                        ? `${t('confirmation.action.change_role')} ${t('users.links.role_change', { count: item.openLinks })}`
                        : t('confirmation.action.change_role');
                if (!(await confirm('change_role', label))) {
                    return;
                }
                router.put(
                    `/roles/${item.id}`,
                    { permissions: item.permissions },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: next,
                    },
                );
            }
        };
        void next();
    }

    // The boxes are one tab stop (roving tabindex): Tab reaches the matrix
    // once, the arrow keys move inside it, Space ticks. Otherwise every box
    // would be a stop of its own, a few dozen of them on the way to "Save".
    const boxKey = (role: Role, permission: string) =>
        `${role.id}:${permission}`;
    const boxes = $derived(
        groups.flatMap((g) =>
            g.permissions.flatMap((p) =>
                own
                    .filter(() => grantable.includes(p))
                    .map((r) => boxKey(r, p)),
            ),
        ),
    );
    let focused = $state<string | null>(null);
    const current = $derived(
        focused !== null && boxes.includes(focused)
            ? focused
            : (boxes[0] ?? null),
    );

    function move(event: KeyboardEvent): void {
        const at = current === null ? -1 : boxes.indexOf(current);
        const step: Record<string, number> = {
            ArrowDown: 1,
            ArrowRight: 1,
            ArrowUp: -1,
            ArrowLeft: -1,
        };
        let next = at;
        if (event.key in step) {
            next = Math.min(
                boxes.length - 1,
                Math.max(0, at + step[event.key]),
            );
        } else if (event.key === 'Home') {
            next = 0;
        } else if (event.key === 'End') {
            next = boxes.length - 1;
        } else {
            return;
        }
        event.preventDefault();
        focused = boxes[next];
        document
            .querySelector<HTMLInputElement>(`[data-box="${boxes[next]}"]`)
            ?.focus();
    }

    // The matrix as rows: one per permission, under the heading of its group; one column per role.
    const permissionRows = $derived(
        groups.flatMap((g) =>
            g.permissions.map((permission) => ({
                permission,
                group: t(`roles.group.${g.key}`),
            })),
        ),
    );
    const roleColumns = $derived<DataColumn[]>(
        roles.map((role) => ({
            key: `role-${role.id}`,
            header: roleName(role),
        })),
    );
    const roleOf = (column: DataColumn): Role | undefined =>
        roles.find((r) => `role-${r.id}` === column.key);

    // On a phone the matrix is turned round: one role is chosen, and its permissions stand under it by group, a box
    // for each. The boxes are the same ones as in the table (the same draft, the same save, the same server checks).
    const compact = useCompact();
    let pickedId = $state<number | null>(null);
    const picked = $derived(
        roles.find((r) => r.id === pickedId) ?? own[0] ?? roles[0] ?? null,
    );
    // "Save" saves every changed role, not only the one on view: the others are named, or a draft left behind by a
    // change of the role would be invisible.
    const satelliteHint = $derived(
        t('roles.satellite_hint', { permission: '\u0000' }).split('\u0000'),
    );
    const othersChanged = $derived(changed.filter((r) => r.id !== picked?.id));

    let creating = $state(false);
    let newName = $state('');

    function create(): void {
        router.post(
            '/roles',
            { name: newName, permissions: [] },
            {
                preserveScroll: true,
                onSuccess: () => {
                    creating = false;
                    newName = '';
                },
            },
        );
    }

    let deleting = $state<Role | null>(null);

    async function remove(): Promise<void> {
        const role = deleting;
        if (!role) {
            return;
        }
        // Closed first: the confirmation is a dialog of its own.
        deleting = null;
        // Deleting a role takes it from its members: like any change of a role (ADR-0030).
        const openLinks = role.open_links ?? 0;
        const label =
            openLinks > 0
                ? `${t('confirmation.action.change_role')} ${t('users.links.role_change', { count: openLinks })}`
                : t('confirmation.action.change_role');
        if (await confirm('change_role', label)) {
            router.delete(`/roles/${role.id}`, { preserveScroll: true });
        }
    }
</script>

<AppHead title={t('roles.title')} />

<div class="tr-page">
    <header class="tr-page-header">
        <div>
            <h1 class="tr-page-title">{t('roles.title')}</h1>
            <p class="tr-lead">{t('roles.lead')}</p>
        </div>
        <button
            type="button"
            class="tr-button tr-button--primary"
            onclick={() => (creating = true)}
        >
            {t('roles.create')}
        </button>
    </header>

    <div class="tr-notes">
        <p class="tr-note" role="note">
            <strong>{t('roles.note.operator.title')}</strong>
            {t('roles.note.operator.body')}
        </p>
        <p class="tr-note" role="note">
            <strong>{t('roles.note.grant.title')}</strong>
            {t('roles.note.grant.body')}
        </p>
    </div>

    {#if errors.permissions || errors.role}
        <p class="tr-error" role="alert">{errors.permissions ?? errors.role}</p>
    {/if}

    <section aria-labelledby="h-matrix" class="flex flex-col gap-3">
        <h2 id="h-matrix" class="tr-panel-title">{t('roles.matrix')}</h2>
        {#if compact.matches && picked}
            <div class="flex flex-col gap-3">
                <div class="flex flex-col gap-1">
                    <label for="role-pick" class="tr-field-label">
                        {t('roles.pick')}
                    </label>
                    <select
                        id="role-pick"
                        class="tr-select"
                        aria-label={t('roles.pick')}
                        value={picked.id}
                        onchange={(e) =>
                            (pickedId = Number(e.currentTarget.value))
                        }
                    >
                        {#each roles as role (role.id)}
                            <option value={role.id}>
                                {changed.some((r) => r.id === role.id)
                                    ? t('roles.unsaved_option', {
                                          name: roleName(role),
                                      })
                                    : roleName(role)}
                            </option>
                        {/each}
                    </select>
                    {#if othersChanged.length > 0}
                        <p class="tr-sub" role="status">
                            {t('roles.unsaved_others', {
                                roles: othersChanged.map(roleName).join(', '),
                            })}
                        </p>
                    {/if}
                    <p class="tr-sub">
                        {picked.built_in ? t('roles.built_in') : t('roles.own')}
                        ·
                        {t(
                            picked.members === 1
                                ? 'roles.members_one'
                                : 'roles.members',
                            { count: picked.members },
                        )}
                    </p>
                </div>
                {#each groups as group, index (group.key)}
                    <details class="tr-cards-fold" open={index === 0}>
                        <summary class="tr-cards-group">
                            {t(`roles.group.${group.key}`)}
                        </summary>
                        <ul
                            class="tr-cards tr-cards--lines"
                            aria-label={t(`roles.group.${group.key}`)}
                        >
                            {#each group.permissions as permission (permission)}
                                <li class="tr-card">
                                    {#if picked.built_in}
                                        <!-- A built-in role is fixed: the mark says so, as in the table (no box to tick). -->
                                        <span class="tr-check">
                                            {#if
                                                picked.permissions.includes(
                                                    permission,
                                                )
                                            }
                                                <span
                                                    role="img"
                                                    aria-label={t(
                                                        'roles.fixed_granted',
                                                    )}
                                                >
                                                    <Check
                                                        size={20}
                                                        aria-hidden="true"
                                                    />
                                                </span>
                                            {:else}
                                                <span
                                                    role="img"
                                                    aria-label={t(
                                                        'roles.fixed_missing',
                                                    )}
                                                >
                                                    –
                                                </span>
                                            {/if}
                                            <span class="tr-line-toggle-text">
                                                <span>
                                                    {t(`perm.${permission}`)}
                                                </span>
                                                <code class="tr-code tr-sub">
                                                    {permission}
                                                </code>
                                            </span>
                                        </span>
                                    {:else}
                                        <label class="tr-check">
                                            <input
                                                type="checkbox"
                                                checked={(
                                                    draft[picked.id] ?? []
                                                ).includes(permission)}
                                                disabled={
                                                    !grantable.includes(
                                                        permission,
                                                    )
                                                }
                                                onchange={(e) =>
                                                    toggle(
                                                        picked,
                                                        permission,
                                                        e.currentTarget.checked,
                                                    )
                                                }
                                            />
                                            <span class="tr-line-toggle-text">
                                                <span>
                                                    {t(`perm.${permission}`)}
                                                </span>
                                                <code class="tr-code tr-sub">
                                                    {permission}
                                                </code>
                                            </span>
                                        </label>
                                    {/if}
                                </li>
                            {/each}
                        </ul>
                    </details>
                {/each}
            </div>
        {:else}
            <DataList
                label={t('roles.matrix')}
                rows={permissionRows}
                rowKey={(row) => row.permission}
                columns={roleColumns}
                titleHeader={t('roles.col.permission')}
                groupOf={(row) => row.group}
                tableClass="tr-matrix"
            >
                {#snippet head(column)}
                    {@const role = roleOf(column)}
                    {#if role}
                        <span class="font-bold">{roleName(role)}</span>
                        <span class="tr-sub">
                            {role.built_in
                                ? t('roles.built_in')
                                : t('roles.own')}
                            ·
                            {t(
                                role.members === 1
                                    ? 'roles.members_one'
                                    : 'roles.members',
                                { count: role.members },
                            )}
                        </span>
                    {/if}
                {/snippet}
                {#snippet title(row)}
                    <span>{t(`perm.${row.permission}`)}</span>
                    <code class="tr-code tr-sub">{row.permission}</code>
                {/snippet}
                {#snippet cell(row, column)}
                    {@const role = roleOf(column)}
                    {#if role}
                        {#if role.built_in}
                            {#if role.permissions.includes(row.permission)}
                                <span
                                    class="tr-check"
                                    role="img"
                                    aria-label={t('roles.fixed_granted')}
                                >
                                    <Check size={16} aria-hidden="true" />
                                </span>
                            {:else}
                                <span
                                    class="tr-check"
                                    role="img"
                                    aria-label={t('roles.fixed_missing')}
                                >
                                    –
                                </span>
                            {/if}
                        {:else}
                            <label class="tr-check">
                                <input
                                    type="checkbox"
                                    checked={(draft[role.id] ?? []).includes(
                                        row.permission,
                                    )}
                                    disabled={
                                        !grantable.includes(row.permission)
                                    }
                                    aria-label={t('roles.box', {
                                        permission: t(`perm.${row.permission}`),
                                        role: role.name,
                                    })}
                                    data-box="{role.id}:{row.permission}"
                                    tabindex={
                                        boxKey(role, row.permission) === current
                                            ? 0
                                            : -1
                                    }
                                    onfocus={() =>
                                        (focused = boxKey(role, row.permission))
                                    }
                                    onkeydown={move}
                                    onchange={(e) =>
                                        toggle(
                                            role,
                                            row.permission,
                                            e.currentTarget.checked,
                                        )
                                    }
                                />
                            </label>
                        {/if}
                    {/if}
                {/snippet}
            </DataList>
        {/if}
        <!-- The name of the permission is a technical name: set apart as code, as in the table. -->
        <p class="tr-sub">
            {satelliteHint[0]}<code class="tr-code">satellite.execute</code>{
                satelliteHint[1]
            }
        </p>
    </section>

    <div class="tr-actions">
        <button
            type="button"
            class="tr-button tr-button--primary"
            aria-disabled={changed.length === 0}
            onclick={() => changed.length > 0 && save()}
        >
            {t('roles.save')}
        </button>
    </div>

    <section aria-labelledby="h-danger" class="tr-danger-zone">
        <div class="flex flex-1 flex-col gap-1">
            <h2 id="h-danger" class="tr-panel-title">
                {t('roles.danger.title')}
            </h2>
            <p class="tr-sub">{t('roles.danger.body')}</p>
        </div>
        <div class="tr-actions">
            {#each own as role (role.id)}
                <button
                    type="button"
                    class="tr-button tr-button--danger"
                    onclick={() => (deleting = role)}
                >
                    {t('roles.delete', { role: role.name })}
                </button>
            {/each}
        </div>
    </section>
</div>

<Dialog bind:open={creating} title={t('roles.create')}>
    <form
        class="flex flex-col gap-3"
        onsubmit={(e) => {
            e.preventDefault();
            create();
        }}
    >
        <Field
            purpose="name"
            label={t('roles.name_label')}
            bind:value={newName}
            error={errors.name ?? null}
            required
        />
    </form>
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (creating = false)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--primary"
            onclick={create}
        >
            {t('roles.create')}
        </button>
    {/snippet}
</Dialog>

<Dialog
    open={deleting !== null}
    title={t('roles.delete_confirm.title', { role: deleting?.name ?? '' })}
    onclose={() => (deleting = null)}
>
    <p>{t('roles.delete_confirm.body', { count: deleting?.members ?? 0 })}</p>
    {#if (deleting?.open_links ?? 0) > 0}
        <p>
            {t('users.links.role_change', { count: deleting?.open_links ?? 0 })}
        </p>
    {/if}
    {#snippet footer()}
        <button
            type="button"
            class="tr-button"
            onclick={() => (deleting = null)}
        >
            {t('common.cancel')}
        </button>
        <button
            type="button"
            class="tr-button tr-button--danger"
            onclick={remove}
        >
            {t('roles.delete', { role: deleting?.name ?? '' })}
        </button>
    {/snippet}
</Dialog>
