<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionTestRun;
use App\Connections\ConnectionView;
use App\Connections\DraftConnectionTest;
use App\Connections\InvalidConnectionAddress;
use App\Connections\Plex\PlexConnectPin;
use App\Connections\Plex\PlexPinRefused;
use App\Connections\Plex\PlexServerNotInAccount;
use App\Connections\Plex\PlexServerNotOwned;
use App\Connections\Plex\PlexUnavailable;
use App\Connections\Syncthing\ConnectionFolders;
use App\Connections\TestNextConnection;
use App\Http\Controllers\Controller;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The session API of the connection pages (task 19): test a connection and
 * sign a Plex connection in with plex.tv. Both need `connections.manage`
 * (route `can:`) and answer with the fields of ConnectionView only: the key
 * and the Plex token are in no answer.
 *
 * The test of a stored connection is of what is stored; testDraft() is the
 * one of unsaved values. A Syncthing behind a satellite waits for the satellite (up to
 * ConnectionTester::SATELLITE_WAIT seconds).
 */
final class ConnectionController extends Controller
{
    public function __construct(
        private readonly ConnectionTester $tester,
        private readonly AuditLogger $audit,
        private readonly DraftConnectionTest $draft,
        private readonly ConfirmationProofs $proofs,
    ) {}

    /**
     * "Alle testen" of the status page: starts one run that tests every connection in turn, one short job each
     * (TestNextConnection). At most one run exists, from this click until it ends: a second request while one waits
     * or runs gets 409 and starts nothing. The answer is 202 at once, and the run is already there for the page to
     * show ("waiting"); the progress then reaches the page through the live channel and the status page props.
     */
    public function testAll(#[CurrentUser] User $user): JsonResponse
    {
        $ids = array_values(Connection::query()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        if ($ids === []) {
            return response()->json(['started' => false, 'total' => 0]);
        }

        $run = ConnectionTestRun::begin($ids);
        if ($run === null) {
            return response()->json(['error' => 'test_running'], 409);
        }

        try {
            dispatch(new TestNextConnection($run, (int) $user->id, 0, (int) $user->getAttribute('sign_in_epoch')));
        } catch (Throwable $notQueued) {
            // Nothing would ever end this run: do not keep the button shut until it is given up.
            ConnectionTestRun::abandon($run);

            throw $notQueued;
        }
        $this->audit->record(AuditAction::ConnectionsTestedAll, Actor::user($user), null, ['connections' => count($ids)]);
        ConnectionTestRun::announce(0, count($ids));

        return response()->json(['started' => true, 'total' => count($ids)], 202);
    }

    public function test(string $connection, #[CurrentUser] User $user): JsonResponse
    {
        $found = $this->find($connection);

        $this->tester->test($found, Actor::user($user));

        return response()->json($this->state($found));
    }

    /**
     * Tests values that are not stored yet (the button "Test connection" of the form), with the same probe and the
     * same limits as a stored test; nothing is written. Without a typed key the stored key of the connection named by
     * `slug` is used, but only for the origin it belongs to (DraftConnectionTest). A satellite that is sent somewhere
     * new needs the same fresh confirmation as saving it. The answer carries the result fields only, never a key.
     */
    public function testDraft(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $valid = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', ConnectionKind::values())],
            'slug' => ['nullable', 'string', 'max:60'],
            'base_url' => ['required', 'string', 'max:2048'],
            'api_key' => ['nullable', 'string', 'max:512'],
            'via_satellite_id' => ['nullable', 'integer'],
        ]);
        $kind = ConnectionKind::from($valid['kind']);
        try {
            $address = ConnectionAddress::parse($valid['base_url']);
        } catch (InvalidConnectionAddress) {
            throw ValidationException::withMessages(['base_url' => __('connections.address.invalid')]);
        }
        $existing = isset($valid['slug']) && $valid['slug'] !== '' ? Connection::query()->where('slug', $valid['slug'])->where('kind', $kind->value)->first() : null;

        $satellite = $valid['via_satellite_id'] ?? null;
        if ($satellite !== null) {
            if (! $kind->viaSatellite() || ! Satellite::query()->whereKey($satellite)->whereNull('revoked_at')->exists()) {
                throw ValidationException::withMessages(['via_satellite_id' => __('connections.satellite.invalid')]);
            }
            $moved = $existing === null || (int) $satellite !== $existing->via_satellite_id || ! ConnectionAddress::sameAddress($existing->base_url, $address);
            // The satellite sends its own key to this address: where it goes is a security change, as when saving.
            if ($moved && $this->proofs->consume($request->session(), $user, SecurityAction::SatelliteConnection) === null) {
                throw ValidationException::withMessages(['confirmation' => __('confirmation.required')]);
            }
        }

        $key = is_string($valid['api_key'] ?? null) && trim($valid['api_key']) !== '' ? trim($valid['api_key']) : null;
        $result = $this->draft->run($existing, $kind, $address, $key, $satellite === null ? null : (int) $satellite);
        // The server asked a host on behalf of this person: that is logged, with the kind and the answer, never the address or the key.
        $this->audit->record(AuditAction::ConnectionTested, Actor::user($user), $existing, [
            'connection' => $existing?->name, 'kind' => $kind->value, 'state' => $result?->state->value ?? 'unchecked', 'unsaved' => true,
        ]);
        if ($result === null) {
            return response()->json(['state' => 'unchecked', 'version' => null, 'latency_ms' => null, 'error_class' => null, 'reauth_required' => false, 'checked_at' => null])
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json($result->toArray() + ['reauth_required' => false, 'checked_at' => now()->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The folders of a Syncthing connection, read-only (P14, "Ordner auf dieser Instanz"). Its own request, so the
     * page never waits for the instance; the bounds are in SyncthingFolderReader (5 s to connect, 10 per request, 15 s
     * for the status calls) and, behind a satellite, ConnectionFolders::SATELLITE_WAIT. A failure answers 200 with
     * `ok: false` and one class of the fixed vocabulary: the instance not answering is a finding, not an error of
     * this route. The key is in no answer. Nothing is stored and the status of the connection is not touched.
     */
    public function folders(string $connection, ConnectionFolders $folders): JsonResponse
    {
        $found = $this->find($connection);
        if ($found->kind !== ConnectionKind::Syncthing) {
            abort(404);
        }

        return response()->json($folders->of($found))->header('Cache-Control', 'no-store, private');
    }

    public function startPin(string $connection, PlexConnectPin $pin): JsonResponse
    {
        $found = $this->plex($connection);
        if (! str_starts_with(strtolower($found->base_url), 'https://')) {
            return response()->json(['error' => 'https_required'], 422);
        }

        try {
            return response()->json($pin->start($found))->header('Cache-Control', 'no-store, private');
        } catch (PlexUnavailable) {
            return response()->json(['error' => 'plex_unavailable'], 502);
        }
    }

    public function pollPin(string $connection, int $pinId, PlexConnectPin $pin, #[CurrentUser] User $user): JsonResponse
    {
        $found = $this->plex($connection);
        if (! str_starts_with(strtolower($found->base_url), 'https://')) {
            return response()->json(['error' => 'https_required'], 422);
        }

        try {
            $linked = $pin->poll($found, $pinId, function (Connection $locked, string $token) use ($user): void {
                $locked->forceFill(['api_key' => $token, 'api_key_set_at' => now(), 'last_status' => null, 'last_checked_at' => null])->save();
                $this->audit->record(AuditAction::ConnectionPlexLinked, Actor::user($user), $locked, [
                    'connection' => $locked->name, 'kind' => $locked->kind->value, 'slug' => $locked->slug,
                ]);
            });
        } catch (PlexPinRefused) {
            return response()->json(['error' => 'pin_refused'], 409);
        } catch (PlexServerNotOwned) {
            return response()->json(['error' => 'server_not_owned'], 422);
        } catch (PlexServerNotInAccount) {
            return response()->json(['error' => 'server_not_in_account'], 422);
        } catch (PlexUnavailable) {
            return response()->json(['error' => 'plex_unavailable'], 502);
        }
        if (! $linked) {
            return response()->json(['linked' => false]);
        }

        $this->tester->test($found->refresh());

        return response()->json(['linked' => true] + $this->state($found))->header('Cache-Control', 'no-store, private');
    }

    private function find(string $slug): Connection
    {
        return Connection::query()->where('slug', $slug)->firstOrFail();
    }

    private function plex(string $slug): Connection
    {
        $connection = $this->find($slug);

        return $connection->kind === ConnectionKind::Plex ? $connection : abort(404);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Connection $connection): array
    {
        $row = ConnectionView::row($connection->refresh());

        return [
            'state' => $row['state'], 'version' => $row['version'], 'latency_ms' => $row['latency_ms'],
            'error_class' => $row['error_class'], 'reauth_required' => $row['reauth_required'], 'checked_at' => $row['checked_at'],
        ];
    }
}
