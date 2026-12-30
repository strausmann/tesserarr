<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script module lang="ts">
    export type SharesView = {
        sees: 'nothing' | 'everything' | 'rules';
        truncated: boolean;
        rules: {
            share_id: number;
            share: string;
            path: string;
            default: boolean;
            folders: number;
        }[];
    };
</script>

<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import { t } from '@/lib/i18n';

    /**
     * The media shares one account sees (User-Detail.dc.html): the rules that
     * apply to it, each with the way to the rules of its share. For who keeps
     * the rules (`grants.manage`, App\Accounts\VisibleGrants); the list of
     * shares needs `shares.manage`.
     */
    let {
        name,
        shares,
        canManageShares,
    }: { name: string; shares: SharesView; canManageShares: boolean } =
        $props();

    const empty = $derived(
        shares.sees === 'everything'
            ? t('users.detail.shares_all', { name })
            : shares.sees === 'nothing'
              ? t('users.detail.shares_none', { name })
              : shares.rules.length === 0
                ? t('users.detail.shares_empty', { name })
                : null,
    );
</script>

<section aria-labelledby="h-shares" class="tr-panel wrap-anywhere">
    <div class="tr-panel-head">
        <h2 id="h-shares" class="tr-panel-title">
            {t('users.detail.shares', { name })}
        </h2>
        {#if canManageShares}
            <Link href="/media-shares" class="tr-button">
                {t('users.detail.shares_manage')}
            </Link>
        {/if}
    </div>
    {#if empty !== null}
        <p class="tr-sub">{empty}</p>
    {:else}
        <p class="tr-sub">{t('users.detail.shares_lead', { name })}</p>
        <ul class="tr-activity" aria-labelledby="h-shares">
            {#each
                shares.rules as rule (`${rule.share_id}/${rule.path}/${rule.default}`)
            }
                <li class="tr-activity-row">
                    <span class="tr-activity-what">
                        <Link
                            href="/media-shares/{rule.share_id}/grants"
                            class="inline-flex min-h-11 items-center"
                        >
                            <code class="tr-code">
                                {rule.share}/{rule.path}
                            </code>
                        </Link>
                        <span class="tr-tag">
                            {t(
                                rule.default
                                    ? 'users.detail.shares_default'
                                    : 'users.detail.shares_individual',
                            )}
                        </span>
                    </span>
                    <span class="tr-sub">
                        {t('users.detail.shares_folders', {
                            count: rule.folders,
                        })}
                    </span>
                </li>
            {/each}
        </ul>
        {#if shares.truncated}
            <p class="tr-sub">{t('users.detail.shares_truncated')}</p>
        {/if}
    {/if}
</section>
