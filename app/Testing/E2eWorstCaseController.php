<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Controllers\Controller;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexWriter;
use App\Invitations\Invitation;
use App\MediaShares\MediaShare;
use App\MediaShares\SiteType;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Fills the instance with the worst data a real installation holds, for the phone and desktop rules of the UI gate
 * (e2e/phone-worst.spec.ts, issue #282): many accounts with long, unbroken, empty and non-Latin names, roles with long
 * names, a long audit log with the longest actor, tokens, media shares with rules and a read folder index,
 * satellites and open invitations. A page built against one tidy row passes every rule; these rows are what breaks it.
 *
 * Part of the e2e image only (see App\Runtime\E2eImage). The marker is checked again here, so the route does nothing
 * even if it were registered by mistake. It seeds once: a second call answers that the data is there.
 */
final class E2eWorstCaseController extends Controller
{
    public const ACCOUNTS = 60;

    public const TOKENS = 25;

    public const SHARES = 8;

    public const SATELLITES = 6;

    public const INVITATIONS = 6;

    public const AUDIT_ENTRIES = 90;

    public const FOLDERS = 45;

    /** The names of the accounts: what a real list holds, the worst of it first. */
    private const NAMES = [
        'Aleksandra Wiśniewska-Kowalczyk',
        'UnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbrokenUnbroken',
        'Jo',
        'Bartholomew Fitzgerald-Northwind der Dritte von und zu Seevetal an der Elbe',
        '',
        '🎬 Kino-Abend mit der ganzen Familie',
        'Владислав Достоевский-Петрович',
        'Åse Ødegård-Søndergaard',
    ];

    public function __invoke(IndexWriter $index): JsonResponse
    {
        abort_unless(E2eImage::enabled(), 404);

        $headers = ['Cache-Control' => 'no-store, private'];
        if (User::query()->where('username', 'worst-01')->exists()) {
            return response()->json(['seeded' => false] + $this->ids(), 200, $headers);
        }

        // Sixty accounts are sixty password hashes: more than the 30 seconds PHP allows a request.
        set_time_limit(0);
        // The passwords are never used (nobody signs in as these accounts): the cheapest hash keeps the request short
        // on a small CI machine. This route exists in the end-to-end image only.
        $hasher = Hash::driver('bcrypt');
        if ($hasher instanceof BcryptHasher) {
            $hasher->setRounds(4);
        }

        // All or nothing: the marker account is the first thing written, so a request that fails halfway must not
        // leave a half-seeded instance that the next request takes for a finished one.
        // Workers of one run ask at the same moment: the lock lets the first seed and the others find it done.
        try {
            $seeded = DB::transaction(function () use ($index): bool {
                DB::select('select pg_advisory_xact_lock(?)', [2026122401]);
                if (User::query()->where('username', 'worst-01')->exists()) {
                    return false;
                }
                $roles = $this->roles();
                $users = $this->accounts($roles);
                $this->tokens($users);
                $shares = $this->shares($index, $users);
                $this->satellites();
                $this->audit($users, $shares);
                $this->invitations($users);

                return true;
            });
        } catch (\Throwable $e) {
            // The page of a server error says nothing; this route exists in the end-to-end image only, so it may say what failed.
            return response()->json(['error' => $e::class.': '.$e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()], 500, $headers);
        }

        return response()->json(['seeded' => $seeded] + $this->ids(), $seeded ? 201 : 200, $headers);
    }

    /**
     * The ids a test needs to open a detail page of the seeded data.
     *
     * @return array{user: int, longUser: int, share: int, longShare: int}
     */
    private function ids(): array
    {
        return [
            'user' => (int) User::query()->where('username', 'worst-01')->value('id'),
            'longUser' => (int) User::query()->where('username', 'worst-02')->value('id'),
            'share' => (int) DB::table('media_shares')->where('root_path', '/srv/e2e-worst/01')->value('id'),
            'longShare' => (int) DB::table('media_shares')->where('root_path', '/srv/e2e-worst/02')->value('id'),
        ];
    }

    /** @return list<string> the names of the custom roles */
    private function roles(): array
    {
        $names = [
            'Medienbetreuung für die Familie Wiśniewska-Kowalczyk',
            'UnbrokenRoleUnbrokenRoleUnbrokenRoleUnbrokenRoleUnbrokenRole',
            'Gast',
            'Betreuer der Außenstelle Seevetal-Maschen',
        ];
        foreach ($names as $name) {
            $role = Role::findOrCreate($name, Roles::GUARD);
            $role->syncPermissions(array_map(
                fn (Permission $p) => $p->value,
                [Permission::CatalogBrowse, Permission::TokensManageOwn],
            ));
        }

        return $names;
    }

    /**
     * @param  list<string>  $roles
     * @return list<User>
     */
    private function accounts(array $roles): array
    {
        $users = [];
        foreach (range(1, self::ACCOUNTS) as $n) {
            $user = new User([
                'username' => $n % 6 === 0
                    ? sprintf('ein-sehr-langer-benutzername-ohne-leerzeichen-%02d', $n)
                    : sprintf('worst-%02d', $n),
                'display_name' => self::NAMES[($n - 1) % count(self::NAMES)] ?: '',
                'password' => Str::password(32),
            ]);
            if ($n % 9 === 0) {
                $user->locked_at = Carbon::now();
            }
            $user->save();
            $user->syncRoles([match (true) {
                $n % 7 === 0 => Roles::OPERATOR,
                $n % 5 === 0 => $roles[$n % count($roles)],
                default => Roles::USER,
            }]);
            if ($n % 4 === 0) {
                $user->identities()->create([
                    'method' => 'oidc',
                    'provider_key' => 'ein-sehr-langer-anbieterschluessel-mit-bindestrichen-1',
                    'subject' => "worst-subject-{$n}",
                ]);
            }
            $users[] = $user;
        }

        return $users;
    }

    /** @param  list<User>  $users */
    private function tokens(array $users): void
    {
        foreach (range(1, self::TOKENS) as $n) {
            $owner = $users[$n % 3];
            $owner->createToken(
                Str::limit(sprintf('API-Token %02d für die Anbindung der Medienverwaltung %s', $n, str_repeat('Lang', 12)), 100, ''),
                [Permission::CatalogBrowse->value],
            );
        }
    }

    /**
     * @param  list<User>  $users
     * @return list<MediaShare>
     */
    private function shares(IndexWriter $index, array $users): array
    {
        $names = [
            // The short names carry a mark: other specs of the same instance make shares of the same plain names, and
            // a share name is unique without regard to case.
            'Serien (Worst-Case)',
            'Wohnzimmer Kino Sammlung der Familie Wiśniewska-Kowalczyk 4K Remux',
            'UnbrokenShareUnbrokenShareUnbrokenShareUnbrokenShareUnbrokenShareUnbro',
            'Musik (Worst-Case)',
            'Filme aus den Achtzigern und Neunzigern in der Originalfassung mit Untertiteln',
            'Hörbücher (Worst-Case)',
            'Dokumentationen (Worst-Case)',
            'Kinder (Worst-Case)',
        ];
        $shares = [];
        foreach (range(1, self::SHARES) as $n) {
            $share = new MediaShare([
                'name' => Str::limit($names[$n - 1], 80, ''),
                'site_type' => SiteType::Central,
                'root_path' => sprintf('/srv/e2e-worst/%02d', $n),
                'content_kind' => ['movies', 'series', 'music', 'other'][$n % 4],
            ]);
            $share->save();
            $shares[] = $share;
        }

        // The first share has a read index with many and long folder names, and rules on some of them.
        $first = $shares[0];
        $entries = [new FolderIndexEntry('', self::FOLDERS, self::FOLDERS, 0, time())];
        foreach (range(1, self::FOLDERS) as $f) {
            $folder = match (true) {
                $f % 11 === 0 => 'UnbrokenFolderUnbrokenFolderUnbrokenFolderUnbrokenFolder-'.$f,
                $f % 5 === 0 => sprintf('Die Abenteuer der Familie Wiśniewska-Kowalczyk, Staffel %d (2026)', $f),
                default => sprintf('Folder %02d', $f),
            };
            $entries[] = new FolderIndexEntry($folder, 12, 0, 1_000_000_000 + $f, time());
        }
        $index->apply($first, $entries, '', true);
        DB::table('media_shares')->where('id', $first->getKey())->update(['index_status' => 'ready', 'indexed_at' => now()]);

        foreach (array_slice($users, 0, 4) as $i => $user) {
            DB::table('grants')->insert([
                'media_share_id' => $first->getKey(),
                'user_id' => $user->getKey(),
                'relative_path' => $entries[$i + 1]->path,
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $shares;
    }

    private function satellites(): void
    {
        foreach (range(1, self::SATELLITES) as $n) {
            DB::table('satellites')->insert([
                'name' => Str::limit(sprintf('Satellit %02d im Keller hinter dem Regal %s', $n, str_repeat('Lang', 12)), 80, ''),
                'version' => '0.1.0',
                'protocol' => 1,
                'last_seen_at' => $n % 3 === 0 ? null : now()->subMinutes($n),
                'revoked_at' => $n % 5 === 0 ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @param  list<User>  $users
     * @param  list<MediaShare>  $shares
     */
    private function audit(array $users, array $shares): void
    {
        // Only the actions that have a text on this branch: a log that shows a raw key is a defect of the texts (the
        // gate reports it on a fixture page), and the gate of the real page must not be red for another package's texts.
        $texts = json_decode((string) file_get_contents(lang_path('en.json')), true, 512, JSON_THROW_ON_ERROR);
        $actions = array_values(array_filter(
            array_map(fn (AuditAction $case) => $case->value, AuditAction::cases()),
            fn (string $action) => is_array($texts) && array_key_exists('audit.action.'.$action, $texts),
        ));

        $rows = [];
        foreach (range(1, self::AUDIT_ENTRIES) as $n) {
            $actor = $users[$n % count($users)];
            $rows[] = [
                'occurred_at' => now()->subMinutes($n * 7),
                'action' => $actions[$n % count($actions)],
                'actor_type' => $n % 10 === 0 ? 'cli' : 'user',
                'actor_id' => $n % 10 === 0 ? null : $actor->getKey(),
                'actor_label' => $n % 10 === 0 ? 'root' : null,
                'subject_type' => $n % 3 === 0 ? 'media_share' : 'user',
                'subject_id' => $n % 3 === 0 ? $shares[$n % count($shares)]->getKey() : $users[($n + 1) % count($users)]->getKey(),
                'context' => json_encode($n % 3 === 0 ? ['share' => $shares[$n % count($shares)]->name] : []),
                'outcome' => $n % 8 === 0 ? 'denied' : 'done',
            ];
        }
        DB::table('audit_entries')->insert($rows);
    }

    /**
     * Open invitations with long notes. Written directly: issuing them through the service would log
     * `invitation.issue`, an action that has a text only once the audit texts of the other package are in.
     *
     * @param  list<User>  $users
     */
    private function invitations(array $users): void
    {
        foreach (range(1, self::INVITATIONS) as $n) {
            // The note is encrypted by the model, never written as plain text.
            Invitation::query()->forceCreate([
                'token_hash' => hash('sha256', 'e2e-worst-'.$n),
                'kind' => 'access',
                'note' => $this->invitationNote($n),
                'created_by_actor' => ['type' => 'user', 'id' => $users[0]->getKey(), 'label' => null],
                'expires_at' => now()->addDays($n),
            ]);
        }
    }

    private function invitationNote(int $n): string
    {
        return $n % 2 === 0
            ? Str::limit(str_repeat('Unbroken', 14), 100, '')
            : 'Für die Schwiegereltern der Familie Wiśniewska-Kowalczyk, die nur das Kinoprogramm sehen sollen';
    }
}
