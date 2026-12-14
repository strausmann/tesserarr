<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionView;
use App\Connections\Plex\PlexConnectPin;
use App\Connections\Plex\PlexPinRefused;
use App\Connections\Plex\PlexServerNotInAccount;
use App\Connections\Plex\PlexServerNotOwned;
use App\Connections\Plex\PlexUnavailable;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * The session API of the connection pages (task 19): test a connection and
 * sign a Plex connection in with plex.tv. Both need `connections.manage`
 * (route `can:`) and answer with the fields of ConnectionView only: the key
 * and the Plex token are in no answer.
 *
 * The test is of what is stored; the page says so when its form has unsaved
 * changes. A Syncthing behind a satellite waits for the satellite (up to
 * ConnectionTester::SATELLITE_WAIT seconds).
 */
final class ConnectionController extends Controller
{
    public function __construct(
        private readonly ConnectionTester $tester,
        private readonly AuditLogger $audit,
    ) {}

    public function test(string $connection, #[CurrentUser] User $user): JsonResponse
    {
        $found = $this->find($connection);

        $this->tester->test($found, Actor::user($user));

        return response()->json($this->state($found));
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
