<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| The client half of the Plex transport test (task 14): the real
| PlexPinFlow with the real GuardedOidcClient, run in a process of its own
| so that `php -d curl.cainfo=<certificate>` can make libcurl trust the
| self-signed certificate of tests/Support/Plex/tls_server.php (libcurl
| ignores SSL_CERT_FILE, and the client keeps certificate verification on).
| Prints one JSON line: what start() and poll() returned, or the failure.
*/

use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\HostResolver;
use App\Identity\Oidc\OidcEndpointPolicy;
use App\Identity\Plex\PlexPinFlow;
use App\Identity\Plex\PlexSignInFailed;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'app.url' => 'https://tesserarr.example.org',
    // plex.tv resolves to the local server, which the policy accepts for this one name.
    'tesserarr.oidc.private_hosts' => ['plex.tv'],
    'tesserarr.plex.api_base' => 'https://plex.tv:'.(int) getenv('PLEX_TRANSPORT_PORT').'/api/v2',
    'tesserarr.oidc.connect_timeout' => 3,
    'tesserarr.oidc.timeout' => 5,
]);
$resolver = new class implements HostResolver
{
    public function resolve(string $host): array
    {
        return $host === 'plex.tv' ? ['127.0.0.1'] : [];
    }
};
$request = Request::create('/auth/plex/start', 'POST');
$request->setLaravelSession(app('session')->driver('array'));
app()->instance('request', $request);
$flow = new PlexPinFlow(new GuardedOidcClient(new OidcEndpointPolicy($resolver)));

try {
    $pin = $flow->start();
    $claim = $flow->poll($pin->id);
    echo json_encode(['pin' => ['id' => $pin->id, 'code' => $pin->code, 'authUrl' => $pin->authUrl], 'claim' => ['subject' => $claim?->subject, 'username' => $claim?->username]]), "\n";
} catch (PlexSignInFailed $e) {
    echo json_encode(['failed' => $e->reason, 'previous' => $e->getPrevious() === null ? null : get_class($e->getPrevious()).': '.($e->getPrevious()->getPrevious()?->getMessage() ?? $e->getPrevious()->getMessage())]), "\n";
}
