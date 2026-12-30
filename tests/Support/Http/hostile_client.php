<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| The client half of HostileAnswerTest: every outgoing client of this
| application against tests/Support/Http/hostile_tls_server.php, in a process
| of its own so that `php -d curl.cainfo=<certificate>` can make libcurl trust
| the self-signed certificate (verification stays on). Prints one JSON line:
| what each call ended with, and by how much the peak memory grew.
|   php hostile_client.php <port> <answer kind>
*/

use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\HostResolver;
use App\Identity\Oidc\OidcEndpointPolicy;
use App\Satellites\Agent\AgentSettings;
use App\Satellites\Agent\CentralClient;
use GuzzleHttp\Psr7\Request;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Strausmann\JmapClient\Auth\MetadataClient;
use Strausmann\JmapClient\Auth\TokenEndpoint;
use Strausmann\JmapClient\Credentials\BearerToken;
use Strausmann\JmapClient\Discovery\DnsResolver;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Discovery\SessionLocator;
use Strausmann\JmapClient\JmapClient;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $port, $kind] = $argv;
$host = 'hostile.invalid';
$url = "https://{$host}:{$port}/{$kind}";

config(['tesserarr.oidc.private_hosts' => [$host], 'tesserarr.oidc.connect_timeout' => 3, 'tesserarr.oidc.timeout' => 10]);
$dns = new class implements DnsResolver, HostResolver
{
    public function addresses(string $host): array
    {
        return ['127.0.0.1'];
    }

    public function srv(string $name): array
    {
        return [];
    }

    public function resolve(string $host): array
    {
        return ['127.0.0.1'];
    }
};
$guard = new HostGuard($dns, true);
$http = new Factory;

$calls = [
    'oidc' => static fn () => (string) (new GuardedOidcClient(new OidcEndpointPolicy($dns)))->sendRequest(new Request('GET', $url))->getStatusCode(),
    'jmap' => static fn () => (new JmapClient($http, $url, new BearerToken('t'), $guard))->session()->apiUrl,
    'discovery' => static fn () => (new SessionLocator($http, $dns, $guard))->fromUrl($url)->source,
    'token' => static fn () => (string) (new TokenEndpoint($http, $guard))->post($url, ['a' => 'b'], 'the test')[0],
    'metadata' => static fn () => (new MetadataClient($http, $guard))->authorizationServer($url)->issuer,
    'satellite' => static function () use ($http, $port, $kind): string {
        $settings = AgentSettings::fromConfig([
            'central_url' => "https://127.0.0.1:{$port}/{$kind}",
            'token' => 'token',
            'ca_file' => getenv('HOSTILE_CA'),
            'roots' => null,
        ]);

        return (string) (new CentralClient($http, $settings, '0.1.0'))->claim()->status;
    },
];

$answers = [];
foreach ($calls as $name => $call) {
    memory_reset_peak_usage();
    $before = memory_get_usage();
    try {
        $result = ['ok' => $call()];
    } catch (Throwable $e) {
        $result = ['failed' => $e::class, 'reason' => property_exists($e, 'reason') ? $e->reason : ($e->getPrevious()?->getMessage() ?? '')];
    }
    $answers[$name] = $result + ['grew' => memory_get_peak_usage() - $before];
}
echo json_encode($answers), "\n";
