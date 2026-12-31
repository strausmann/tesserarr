<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\Permission;
use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionView;
use App\Connections\DraftConnectionTest;
use App\Connections\ExternalAddress;
use App\Connections\InvalidConnectionAddress;
use App\Connections\InvalidExternalAddress;
use App\Connections\ProbeResult;
use App\Connections\ProbeState;
use App\Http\Controllers\Controller;
use App\Identity\Rules\DisplayName;
use App\Mfa\ConfirmationProofs;
use App\Mfa\LiveSession;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\Satellite;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The connections pages (task 19, Connections.dc.html and
 * Connection-Edit.dc.html): the overview with one card per kind, and the
 * detail page of one connection. Seeing needs `connections.view`, every change
 * `connections.manage` (route `can:`); each change writes an audit entry in the
 * same transaction. Testing is the session API (Api\App\ConnectionController).
 *
 * - Any number of connections per kind. Name unique within the kind, slug
 *   unique everywhere; no default instance.
 * - The key is written, never read back. An update without a key keeps the
 *   stored one, but only while the address keeps scheme, host, port and path:
 *   otherwise a manager could point the stored key at a host of their own, or
 *   at another application of the same host, and read it off there. A new
 *   address needs the key again.
 * - Only Syncthing may be reached through a satellite; its key then stays with
 *   the satellite and none is stored here.
 * - A change of key, address or satellite clears the last test result: it
 *   belonged to what was there before.
 * - Saving tests first (the typed values, through DraftConnectionTest). A good answer is stored with the
 *   connection as its status. A bad one stops the save and says why; `save_anyway` stores the connection
 *   with that bad status. A Plex without a token yet has nothing to ask and is stored untested.
 * - The external address (task 22c) is where a person opens the service; it is
 *   stored in cleaned form, never asked, and a change of it is logged by name.
 *   A change of the address Tesserarr asks clears the identifier of a Plex
 *   server in the update that changes it.
 * - The audit entry names the connection, the kind and which fields changed;
 *   no address and no key.
 */
final class ConnectionController extends Controller
{
    public const NAME_MAX = 80;

    public const SLUG_MAX = 60;

    public const SLUG_PATTERN = '[a-z0-9]+(-[a-z0-9]+)*';

    private const KEY_MAX = 512;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConfirmationProofs $proofs,
        private readonly DraftConnectionTest $draft,
        private readonly ConnectionTester $tester,
    ) {}

    public function index(Request $request, #[CurrentUser] User $viewer): Response
    {
        return Inertia::render('admin/Connections', [
            'groups' => ConnectionView::groups($viewer),
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function create(string $kind): Response
    {
        $parsed = ConnectionKind::tryFrom($kind) ?? abort(404);

        return $this->form(null, $parsed, true, null);
    }

    public function show(Request $request, string $connection, #[CurrentUser] User $viewer): Response
    {
        $found = $this->find($connection);

        return $this->form($found, $found->kind, $this->canManage($request), $viewer);
    }

    public function store(Request $request, #[CurrentUser] User $actor): RedirectResponse
    {
        // Read before the validation, to pick the rules: a list is no kind (the rule below refuses it).
        $requested = $request->input('kind');
        $kind = is_string($requested) ? ConnectionKind::tryFrom($requested) : null;
        $valid = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', ConnectionKind::values())],
            ...$this->rules(null, $kind),
        ]);
        $kind = ConnectionKind::from($valid['kind']);
        $viaSatellite = $this->satelliteOf($valid, $kind);
        $key = $viaSatellite === null ? $this->keyOf($valid) : null;
        if ($viaSatellite !== null && $this->proofs->consume($request->session(), $actor, SecurityAction::SatelliteConnection) === null) {
            throw ValidationException::withMessages(['confirmation' => __('confirmation.required')]);
        }
        if ($viaSatellite === null && $key === null && ! $kind->keyMayBeMissing()) {
            throw ValidationException::withMessages(['api_key' => __('connections.key.required')]);
        }

        $address = ConnectionAddress::parse($valid['base_url']);
        $external = $this->externalOf($valid);
        $tested = $this->testedFirst($request, null, $kind, $address, $key, $viaSatellite);

        try {
            $connection = DB::transaction(function () use ($valid, $kind, $viaSatellite, $key, $actor, $external): Connection {
                LiveSession::lockActor();
                $connection = Connection::query()->create([
                    'kind' => $kind,
                    'slug' => (string) $valid['slug'],
                    'name' => (string) $valid['name'],
                    'base_url' => ConnectionAddress::parse($valid['base_url']),
                    'api_key' => $key,
                    'api_key_set_at' => $key === null ? null : now(),
                    'via_satellite_id' => $viaSatellite,
                    'external_url' => $external,
                ]);
                $this->audit->record(AuditAction::ConnectionCreated, Actor::user($actor), $connection, [
                    'connection' => $connection->name, 'kind' => $kind->value, 'slug' => $connection->slug,
                ]);

                return $connection;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Two of the same name or slug at once: the indexes keep one.
            throw ValidationException::withMessages(['slug' => __('connections.slug.taken')]);
        }

        if ($tested !== null) {
            $this->tester->record($connection, $tested);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('connections.created', ['name' => $connection->name])]);

        return to_route('connections.show', ['connection' => $connection->slug]);
    }

    public function update(Request $request, string $connection, #[CurrentUser] User $actor): RedirectResponse
    {
        $model = $this->find($connection);
        $valid = $request->validate($this->rules($model, $model->kind));
        $address = ConnectionAddress::parse($valid['base_url']);
        $viaSatellite = $this->satelliteOf($valid, $model->kind);
        $given = $this->keyOf($valid);

        $moved = $viaSatellite !== $model->via_satellite_id || ! ConnectionAddress::sameAddress($model->base_url, $address);
        // The satellite sends its own key to this address: where it goes is a security change.
        if ($viaSatellite !== null && $moved && $this->proofs->consume($request->session(), $actor, SecurityAction::SatelliteConnection) === null) {
            throw ValidationException::withMessages(['confirmation' => __('confirmation.required')]);
        }
        if ($viaSatellite !== null) {
            // The satellite's own key is used: none is stored here, whatever was typed.
            $key = null;
        } elseif ($given !== null) {
            $key = $given;
        } elseif ($model->kind === ConnectionKind::Plex && $moved) {
            // No key to type for Plex: the account token stored for the old place is dropped, never sent on.
            $key = null;
        } elseif ($moved || ($model->getRawOriginal('api_key') === null && ! $model->kind->keyMayBeMissing())) {
            // A key is stored for this place only; for another one, or for none, it has to be typed.
            throw ValidationException::withMessages(['api_key' => __($moved ? 'connections.key.required_for_new_address' : 'connections.key.required')]);
        } else {
            // Nothing typed and nothing to ask for: the stored key stays untouched (it is not even read).
            $key = null;
        }

        // A stored key or token is sent to this address: another address, the path included, is a security change (review I1, ADR-0031).
        $hadKey = $model->getRawOriginal('api_key') !== null;
        if ($viaSatellite === null && $hadKey && ! ConnectionAddress::sameAddress($model->base_url, $address)
            && $this->proofs->consume($request->session(), $actor, SecurityAction::ConnectionAddress) === null) {
            throw ValidationException::withMessages(['confirmation' => __('confirmation.required')]);
        }

        $tested = $this->testedFirst($request, $model, $model->kind, $address, $given, $viaSatellite);

        $changed = [];
        if ($model->name !== $valid['name']) {
            $changed[] = 'name';
        }
        if ($model->slug !== $valid['slug']) {
            $changed[] = 'slug';
        }
        if ($model->base_url !== $address) {
            $changed[] = 'address';
        }
        if ($viaSatellite !== $model->via_satellite_id) {
            $changed[] = 'satellite';
        }
        // Only a request that carries the field changes it: a client that never knew the field leaves it alone.
        $externalGiven = $request->has('external_url');
        $external = $externalGiven ? $this->externalOf($valid) : $model->external_url;
        if ($external !== $model->external_url) {
            $changed[] = 'external_url';
        }
        $keyChanged = $given !== null || (($viaSatellite !== null || ($model->kind === ConnectionKind::Plex && $moved)) && $hadKey);
        if ($keyChanged) {
            $changed[] = 'key';
        }

        try {
            DB::transaction(function () use ($model, $valid, $address, $viaSatellite, $key, $keyChanged, $changed, $actor, $external): void {
                LiveSession::lockActor();
                $attributes = ['slug' => (string) $valid['slug'], 'name' => (string) $valid['name'], 'base_url' => $address, 'via_satellite_id' => $viaSatellite, 'external_url' => $external];
                if (in_array('address', $changed, true)) {
                    // The identifier read from the server at the old address is not this server's (task 22c). It goes in the
                    // update that moves the address, before record() stores the result of the test of the new one.
                    $model->forceFill(['machine_identifier' => null]);
                }
                if ($keyChanged) {
                    $attributes += ['api_key' => $key, 'api_key_set_at' => $key === null ? null : now()];
                }
                if (array_intersect($changed, ['address', 'satellite', 'key']) !== []) {
                    $attributes += ['last_status' => null, 'last_checked_at' => null];
                }
                $model->update($attributes);
                if ($changed !== []) {
                    $this->audit->record(AuditAction::ConnectionChanged, Actor::user($actor), $model, [
                        'connection' => $model->name, 'kind' => $model->kind->value, 'slug' => $model->slug, 'changed' => $changed,
                    ]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('connections.slug.taken')]);
        }

        if ($tested !== null) {
            // Not refreshed: the result belongs to the key and address that were tested, and record() only
            // writes it while the stored row still carries the same ones.
            $this->tester->record($model, $tested);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('connections.saved')]);

        return to_route('connections.show', ['connection' => $model->slug]);
    }

    /**
     * Asks the service with the typed values before anything is stored. A bad answer stops the save with the reason
     * (`connection_test`: the class of the failure) unless the person asked to save anyway; then the connection is
     * stored and the bad answer becomes its status, never "not tested yet".
     *
     * @return ProbeResult|null null: nothing to ask (a Plex that has no token yet)
     */
    private function testedFirst(Request $request, ?Connection $existing, ConnectionKind $kind, string $address, ?string $typedKey, ?int $viaSatellite): ?ProbeResult
    {
        $result = $this->draft->run($existing, $kind, $address, $typedKey, $viaSatellite);
        if ($result !== null && $result->state !== ProbeState::Ok && ! $request->boolean('save_anyway')) {
            throw ValidationException::withMessages(['connection_test' => $result->errorClass ?? $result->state->value]);
        }

        return $result;
    }

    public function destroy(string $connection, #[CurrentUser] User $actor): RedirectResponse
    {
        $model = $this->find($connection);

        DB::transaction(function () use ($model, $actor): void {
            LiveSession::lockActor();
            $model->delete();
            $this->audit->record(AuditAction::ConnectionDeleted, Actor::user($actor), $model, [
                'connection' => $model->name, 'kind' => $model->kind->value, 'slug' => $model->slug,
            ]);
        }, 3);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('connections.deleted', ['name' => $model->name])]);

        return to_route('connections.index');
    }

    private function find(string $slug): Connection
    {
        return Connection::query()->where('slug', $slug)->firstOrFail();
    }

    private function canManage(Request $request): bool
    {
        return $request->user()?->can(Permission::ConnectionsManage->value) === true;
    }

    private function form(?Connection $connection, ConnectionKind $kind, bool $canManage, ?User $viewer): Response
    {
        return Inertia::render('admin/ConnectionEdit', [
            'connection' => $connection === null || $viewer === null ? null : ConnectionView::detail($connection, $viewer),
            'kind' => $kind->value,
            'satellites' => $kind->viaSatellite()
                ? Satellite::query()->whereNull('revoked_at')->orderByRaw('lower(name)')->get(['id', 'name'])->map(fn (Satellite $s) => ['id' => $s->id, 'name' => $s->name])->all()
                : [],
            'can_manage' => $canManage,
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(?Connection $own, ?ConnectionKind $kind): array
    {
        return [
            'name' => [
                'required', 'string', 'min:1', 'max:'.self::NAME_MAX, new DisplayName,
                function (string $attribute, mixed $value, Closure $fail) use ($own, $kind): void {
                    $kind ??= $own?->kind;
                    $taken = $kind !== null && Connection::query()->where('kind', $kind->value)->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                        ->when($own !== null, fn ($q) => $q->whereKeyNot($own?->getKey()))->exists();
                    if ($taken) {
                        $fail('connections.name.taken')->translate();
                    }
                },
            ],
            'slug' => [
                'required', 'string', 'max:'.self::SLUG_MAX, 'regex:/\A'.self::SLUG_PATTERN.'\z/',
                function (string $attribute, mixed $value, Closure $fail) use ($own): void {
                    $taken = Connection::query()->where('slug', (string) $value)->when($own !== null, fn ($q) => $q->whereKeyNot($own?->getKey()))->exists();
                    if ($taken) {
                        $fail('connections.slug.taken')->translate();
                    }
                },
            ],
            'base_url' => [
                'required', 'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        ConnectionAddress::parse($value);
                    } catch (InvalidConnectionAddress) {
                        $fail('connections.address.invalid')->translate();
                    }
                },
            ],
            // Where a person opens the service (task 22c): a link target, never asked.
            'external_url' => [
                'nullable', 'string', 'max:'.ExternalAddress::MAX_LENGTH,
                function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        ExternalAddress::parse($value);
                    } catch (InvalidExternalAddress) {
                        $fail('connections.external.invalid')->translate();
                    }
                },
            ],
            'api_key' => ['nullable', 'string', 'max:'.self::KEY_MAX],
            'save_anyway' => ['nullable', 'boolean'],
            'via_satellite_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * The satellite of the request: only a Syncthing may have one, and only one that is registered and not revoked.
     *
     * @param  array<string, mixed>  $valid
     */
    private function satelliteOf(array $valid, ConnectionKind $kind): ?int
    {
        $id = $valid['via_satellite_id'] ?? null;
        if ($id === null) {
            return null;
        }
        if (! $kind->viaSatellite() || ! Satellite::query()->whereKey($id)->whereNull('revoked_at')->exists()) {
            throw ValidationException::withMessages(['via_satellite_id' => __('connections.satellite.invalid')]);
        }

        return (int) $id;
    }

    /** @param  array<string, mixed>  $valid */
    private function externalOf(array $valid): ?string
    {
        $given = $valid['external_url'] ?? null;

        return is_string($given) && trim($given) !== '' ? ExternalAddress::parse($given) : null;
    }

    /** @param  array<string, mixed>  $valid */
    private function keyOf(array $valid): ?string
    {
        $key = $valid['api_key'] ?? null;

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }
}
