<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Mail\KeyFacts;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\MfaPolicy;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Privacy\BlindIndex;
use App\Privacy\PiiEncrypter;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;

/**
 * Everything in one database that decides who gets in. The same reading is
 * taken of the database in use and of the restored one, so that the two are
 * compared like with like. A table that is not there reads as empty.
 */
final readonly class AccessRecords
{
    /**
     * @param  array<int, string>  $tokens  id => hash
     * @param  array<int, array{created_at: string, locked: bool, username: string, password: ?string, totp: ?string, pgp: ?string, sealed: ?string, usable: bool, fingerprint: ?string, held: bool, address: ?string, addressSealed: ?string, confirmedAt: ?string, addressKnown: bool, passwordOff: bool, disabledAt: ?string, pending: array{way: string, identity: ?string}|null}>  $accounts  pgp to held: see key(); address to addressKnown: see address(); the rest: ADR-0037
     * @param  array<int, string>  $satellites  id => created_at of those not revoked
     * @param  array<int, array{permissions: list<string>, roles: list<string>}>  $rights
     * @param  array<string, array{user: int, name: string, id: int, off: bool}>  $passkeys  by id and credential
     * @param  array<string, array{user: int, name: string, id: int, off: bool}>  $identities  by account and subject
     * @param  array<int, list<string>>  $unusedCodes  account => hashes of unused recovery codes
     * @param  array<string, array{id: int, user: ?int, share: string, path: string, orphaned: bool}>  $grants
     * @param  array<int, array{created_at: string, issuer: string, name: string, enabled: bool, trust: string, autoLink: bool}>  $providers
     * @param  array<string, mixed>  $settings  the sign-in and second factor switches, by key
     * @param  array<int, int>  $lastSeen  account => unix time of its latest session or passkey use
     * @param  int  $highestEpoch  the highest sign-in epoch any account has
     * @param  bool  $withholds  whether mail without a PGP key is withheld (`mail.without_key`)
     */
    private function __construct(
        public ?string $instance,
        public array $tokens,
        public array $accounts,
        public array $satellites,
        public array $rights,
        public array $passkeys,
        public array $identities,
        public array $unusedCodes,
        public array $grants,
        public array $lastSeen,
        public array $providers,
        public array $settings,
        public int $highestEpoch,
        public bool $withholds,
    ) {}

    /** As MfaPolicy::hasSecondFactor, over what was read from one database. */
    public function hasFactor(int $id): bool
    {
        return ($this->accounts[$id]['totp'] ?? null) !== null || in_array($id, array_column($this->passkeys, 'user'), true);
    }

    public static function none(): self
    {
        return new self(null, [], [], [], [], [], [], [], [], [], [], [], 0, false);
    }

    public static function read(Connection $db): self
    {
        $has = static fn (string $table): bool => $db->getSchemaBuilder()->hasTable($table);

        $instance = $has('instance_identity') ? $db->table('instance_identity')->value('instance_uuid') : null;

        /** @var array<int, string> $tokens */
        $tokens = $has('personal_access_tokens') ? $db->table('personal_access_tokens')->pluck('token', 'id')->all() : [];

        $accounts = [];
        $noted = [];
        $highestEpoch = 0;
        if ($has('users')) {
            foreach ($db->table('users')->orderBy('id')->get() as $row) {
                $row = (array) $row;
                $highestEpoch = max($highestEpoch, (int) ($row['sign_in_epoch'] ?? 0));
                $accounts[(int) $row['id']] = [
                    'created_at' => (string) ($row['created_at'] ?? ''),
                    'locked' => ($row['locked_at'] ?? null) !== null,
                    'username' => (string) ($row['username'] ?? ''),
                    'password' => isset($row['password']) ? (string) $row['password'] : null,
                    'totp' => isset($row['two_factor_confirmed_at']) ? (string) ($row['two_factor_secret'] ?? '') : null,
                    'passwordOff' => ($row['password_disabled_at'] ?? null) !== null,
                    'disabledAt' => isset($row['sign_ins_disabled_at']) ? (string) $row['sign_ins_disabled_at'] : null,
                    'pending' => null,
                ] + self::key($row) + self::address($row);
                $note = json_decode((string) ($row['recovery_pending'] ?? ''), true);
                if (is_array($note) && is_string($note['way'] ?? null)) {
                    $noted[(int) $row['id']] = ['way' => $note['way'], 'id' => (int) ($note['id'] ?? 0)];
                }
            }
        }

        $satellites = [];
        if ($has('satellites')) {
            foreach ($db->table('satellites')->whereNull('revoked_at')->get(['id', 'created_at']) as $row) {
                $satellites[(int) $row->id] = (string) $row->created_at;
            }
        }

        $passkeys = [];
        $lastSeen = [];
        $seen = static function (int $user, int $time) use (&$lastSeen): void {
            $lastSeen[$user] = max($time, $lastSeen[$user] ?? 0);
        };
        if ($has('passkeys')) {
            // Columns a backup of an older version does not have read as not set, hence every column.
            foreach ($db->table('passkeys')->get() as $row) {
                $passkeys[$row->id.'|'.$row->credential_id] = ['user' => (int) $row->user_id, 'name' => (string) $row->name, 'id' => (int) $row->id, 'off' => ($row->disabled_at ?? null) !== null];
                if ($row->last_used_at !== null) {
                    $seen((int) $row->user_id, (int) strtotime((string) $row->last_used_at));
                }
            }
        }
        $sessions = (string) config('session.table', 'sessions');
        if ($has($sessions)) {
            foreach ($db->table($sessions)->whereNotNull('user_id')->get(['user_id', 'last_activity']) as $row) {
                $seen((int) $row->user_id, (int) $row->last_activity);
            }
        }

        $identities = [];
        $waiting = [];
        if ($has('identities')) {
            foreach ($db->table('identities')->get() as $row) {
                $key = $row->user_id.'|'.$row->method.'|'.$row->provider_key.'|'.$row->subject;
                $identities[$key] = ['user' => (int) $row->user_id, 'name' => $row->method.'/'.$row->provider_key, 'id' => (int) $row->id, 'off' => ($row->disabled_at ?? null) !== null];
                // The noted way by what it is: ids are given out again after a restore.
                $note = $noted[(int) $row->user_id] ?? null;
                if ($note !== null && $note['way'] === 'identity' && $note['id'] === (int) $row->id) {
                    $waiting[(int) $row->user_id] = ['way' => 'identity', 'identity' => $key];
                }
            }
        }
        foreach ($noted as $id => $note) {
            if ($note['way'] === 'password') {
                $waiting[$id] = ['way' => 'password', 'identity' => null];
            }
        }
        foreach ($accounts as $id => $account) {
            $accounts[$id]['pending'] = $waiting[$id] ?? null;
        }

        $unusedCodes = [];
        if ($has('recovery_codes')) {
            foreach ($db->table('recovery_codes')->whereNull('used_at')->get(['user_id', 'code_hash']) as $row) {
                $unusedCodes[(int) $row->user_id][] = (string) $row->code_hash;
            }
        }

        $grants = [];
        if ($has('grants') && $has('media_shares')) {
            $rows = $db->table('grants')->join('media_shares', 'media_shares.id', '=', 'grants.media_share_id')
                ->orderBy('grants.id')->get(['grants.*', 'media_shares.name']);
            foreach ($rows as $row) {
                $grants[$row->media_share_id.'|'.($row->user_id ?? '').'|'.$row->relative_path] = [
                    'id' => (int) $row->id,
                    'user' => $row->user_id === null ? null : (int) $row->user_id,
                    'share' => (string) $row->name,
                    'path' => (string) $row->relative_path,
                    // Its folder was gone: the rule does nothing (Grant::$orphaned_at).
                    'orphaned' => (((array) $row)['orphaned_at'] ?? null) !== null,
                ];
            }
        }

        // Columns a backup of an older version does not have read as the default.
        $providers = [];
        if ($has('oidc_providers')) {
            foreach ($db->table('oidc_providers')->orderBy('id')->get() as $row) {
                $row = (array) $row;
                $providers[(int) $row['id']] = [
                    'created_at' => (string) ($row['created_at'] ?? ''),
                    'issuer' => (string) ($row['issuer'] ?? ''),
                    'name' => (string) ($row['display_name'] ?? ''),
                    'enabled' => (bool) ($row['enabled'] ?? false),
                    'trust' => (string) ($row['mfa_trust'] ?? UpstreamMfaTrust::DEFAULT->value),
                    'autoLink' => (bool) ($row['auto_link_by_verified_email'] ?? false),
                ];
            }
        }

        $settings = [];
        if ($has('app_settings')) {
            $switches = $db->table('app_settings')->where('key', MfaPolicy::SETTING)->orWhere('key', 'like', 'login.%')->pluck('value', 'key');
            foreach ($switches as $key => $value) {
                $settings[(string) $key] = json_decode((string) $value, true);
            }
        }

        $withholds = $has('app_settings') && json_decode(
            (string) $db->table('app_settings')->where('key', WithoutKeyPolicy::SETTING)->value('value'),
            true,
        ) === WithoutKeyPolicy::Withhold->value;

        return new self(
            $instance === null ? null : (string) $instance,
            $tokens,
            $accounts,
            $satellites,
            self::rights($db, $has),
            $passkeys,
            $identities,
            $unusedCodes,
            $grants,
            $lastSeen,
            $providers,
            $settings,
            $highestEpoch,
            $withholds,
        );
    }

    /**
     * The confirmed account address of one account: `address` is what is compared (the address itself, hashed; one
     * that cannot be read differs from any other), null without a confirmed one. Without the column that says whether
     * an address is confirmed, nothing can be compared (`addressKnown` false), and `address` is then only set where
     * the database holds one at all.
     *
     * @param  array<array-key, mixed>  $row
     * @return array{address: ?string, addressSealed: ?string, confirmedAt: ?string, addressKnown: bool}
     */
    private static function address(array $row): array
    {
        $known = array_key_exists('email_confirmed_at', $row);
        $address = ['address' => null, 'addressSealed' => null, 'confirmedAt' => null, 'addressKnown' => $known];
        if (! isset($row['email']) || ($known && $row['email_confirmed_at'] === null)) {
            return $address;
        }
        $address['addressSealed'] = (string) $row['email'];
        if (! $known) {
            $address['address'] = 'unknown';

            return $address;
        }
        $address['confirmedAt'] = (string) $row['email_confirmed_at'];
        try {
            $address['address'] = BlindIndex::of(app(PiiEncrypter::class)->decrypt($address['addressSealed']));
        } catch (DecryptException) {
            $address['address'] = 'unreadable';
        }

        return $address;
    }

    /**
     * What is compared and taken over of the PGP key of one account. The column
     * holds a ciphertext, which differs each time the same key is written, so
     * the key itself is compared; one that cannot be read differs from any
     * other. A key is usable when it can be read and nothing noted of it says
     * it does not encrypt.
     *
     * @param  array<array-key, mixed>  $row
     * @return array{pgp: ?string, sealed: ?string, usable: bool, fingerprint: ?string, held: bool}
     */
    private static function key(array $row): array
    {
        $key = ['pgp' => null, 'sealed' => null, 'usable' => false, 'fingerprint' => null, 'held' => ($row['mail_held_at'] ?? null) !== null];
        if (! isset($row['pgp_public_key'])) {
            return $key;
        }
        $encrypter = app(PiiEncrypter::class);
        $key['sealed'] = (string) $row['pgp_public_key'];
        try {
            $key['pgp'] = hash('sha256', trim(str_replace("\r\n", "\n", $encrypter->decrypt($key['sealed']))));
            $key['usable'] = true;
        } catch (DecryptException) {
            $key['pgp'] = 'unreadable:'.hash('sha256', $key['sealed']);
        }
        if (! isset($row['pgp_key_facts'])) {
            return $key;
        }
        try {
            $facts = KeyFacts::fromArray(json_decode($encrypter->decrypt((string) $row['pgp_key_facts']), true));
        } catch (DecryptException) {
            return $key;
        }
        if ($facts !== null) {
            $key['usable'] = $key['usable'] && $facts->state() === 'usable';
            // Anything but hexadecimal digits is not printed.
            $key['fingerprint'] = preg_match('/^[0-9A-F]{16,64}$/', (string) $facts->fingerprint) === 1 ? $facts->fingerprint : null;
        }

        return $key;
    }

    /**
     * @param  callable(string): bool  $has
     * @return array<int, array{permissions: list<string>, roles: list<string>}>
     */
    private static function rights(Connection $db, callable $has): array
    {
        if (! $has('model_has_roles') || ! $has('roles')) {
            return [];
        }
        $rows = $db->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->leftJoin('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->leftJoin('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->orderBy('permissions.name')
            ->get(['model_has_roles.model_id as id', 'roles.name as role', 'permissions.name as permission']);

        $rights = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $rights[$id] ??= ['permissions' => [], 'roles' => []];
            if ($row->permission !== null) {
                $rights[$id]['permissions'][] = (string) $row->permission;
            }
            if (! in_array((string) $row->role, $rights[$id]['roles'], true)) {
                $rights[$id]['roles'][] = (string) $row->role;
            }
        }

        return $rights;
    }
}
