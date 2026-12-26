<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names the account of a WebSocket connection to Reverb: an accepted channel
 * authorisation (/broadcasting/auth) is signed again with `channel_data`
 * holding the account id and its sign-in epoch, which the client passes on with its subscription and
 * Reverb keeps with the connection. That is what lets the connections of one
 * account be closed (App\Broadcasting\LiveConnections): Reverb matches the
 * `user_id`, which private channels do not carry on their own. A refusal is
 * left as it is.
 */
final class NameLiveConnection
{
    public function __construct(private readonly Factory $broadcasting) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        $channel = $request->input('channel_name');
        $socket = $request->input('socket_id');

        if ($user instanceof User && is_string($channel) && is_string($socket)
            && $response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            $broadcaster = $this->broadcasting->connection();
            if (is_array($data) && isset($data['auth']) && str_starts_with($channel, 'private-') && $broadcaster instanceof PusherBroadcaster) {
                $signed = json_decode($broadcaster->getPusher()->authorizeChannel($channel, $socket, (string) json_encode(['user_id' => (string) $user->getKey(), 'epoch' => (int) $user->sign_in_epoch])), true);
                $response->setData([...$data, ...(array) $signed]);
            }
        }

        return $response;
    }
}
