<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Plex;

use App\Identity\Oidc\OidcHttpClient;
use App\Identity\Oidc\OidcTransportFailed;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A synthetic plex.tv for the tests (task 14), answered in process through
 * OidcHttpClient, in the shapes plex.tv really sends (checked against the
 * live API 08.12.2026): `POST /api/v2/pins`, `GET /api/v2/pins/<id>`,
 * `GET /api/v2/user`. Every id, code and token is made up here.
 */
final class FakePlex implements OidcHttpClient
{
    public const TOKEN = 'synthetic-plex-token-0000';

    /** What plex.tv hands out for one server of the account: not the account token. */
    public const SERVER_TOKEN = 'synthetic-server-token-1111';

    public const MACHINE = 'synthetic-machine';

    /** @var list<RequestInterface> */
    public array $requests = [];

    private int $nextId = 1000;

    /** @var array<int, array{code: string, token: string|null}> */
    private array $pins = [];

    /** What the next POST /pins reports as the lifetime. */
    public int $expiresIn = 1800;

    public ?string $expiresAt = null;

    /** @var array<string, mixed> the answer of GET /user */
    public array $account = ['id' => 4711, 'uuid' => 'synthetic-uuid', 'username' => 'plex-person', 'email' => 'plex-person@example.invalid', 'title' => 'Plex Person'];

    /** @var list<array<string, mixed>>|null the answer of GET /resources; null = the default account with one server */
    public ?array $resources = null;

    /**
     * @var list<array<string, mixed>> the addresses plex.tv holds for the default server (the shape of the live API:
     *                                 protocol, address, port, uri, local, relay)
     */
    public array $connections = [
        ['protocol' => 'https', 'address' => 'plex-a.example.invalid', 'port' => 32400, 'uri' => 'https://plex-a.example.invalid:32400', 'local' => false, 'relay' => false],
    ];

    public int $resourcesStatus = 200;

    public bool $resourcesUnreachable = false;

    public int $userStatus = 200;

    public ?string $userBody = null;

    public int $pinsStatus = 201;

    public bool $unreachable = false;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        if ($this->unreachable) {
            throw new OidcTransportFailed($request, 'plex.tv could not be reached.');
        }
        $path = $request->getUri()->getPath();

        if ($request->getMethod() === 'POST' && $path === '/api/v2/pins') {
            if ($this->pinsStatus !== 201) {
                return new Response($this->pinsStatus, [], '{"errors":[{"code":1000,"message":"x"}]}');
            }
            $id = $this->nextId++;
            $code = 'code'.bin2hex(random_bytes(8));
            $this->pins[$id] = ['code' => $code, 'token' => null];

            return $this->json(201, [
                'id' => $id, 'code' => $code, 'product' => 'Tesserarr', 'trusted' => false,
                'clientIdentifier' => $request->getHeaderLine('X-Plex-Client-Identifier'),
                'expiresIn' => $this->expiresIn,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'expiresAt' => $this->expiresAt ?? gmdate('Y-m-d\TH:i:s\Z', time() + $this->expiresIn),
                'authToken' => null,
            ]);
        }
        if ($request->getMethod() === 'GET' && preg_match('#^/api/v2/pins/(\d+)$#', $path, $m) === 1) {
            $pin = $this->pins[(int) $m[1]] ?? null;
            parse_str($request->getUri()->getQuery(), $query);
            if ($pin === null || ($query['code'] ?? null) !== $pin['code']) {
                return $this->json(404, ['errors' => [['code' => 1020, 'message' => 'Code not found or expired']]]);
            }

            return $this->json(200, ['id' => (int) $m[1], 'code' => $pin['code'], 'authToken' => $pin['token']]);
        }
        if ($request->getMethod() === 'GET' && $path === '/api/v2/resources') {
            if ($this->resourcesUnreachable) {
                throw new OidcTransportFailed($request, 'plex.tv could not be reached.');
            }
            if ($request->getHeaderLine('X-Plex-Token') !== self::TOKEN) {
                return $this->json(401, ['errors' => [['code' => 1001, 'message' => 'User could not be authenticated', 'status' => 401]]]);
            }
            if ($this->resourcesStatus !== 200) {
                return new Response($this->resourcesStatus, [], '{}');
            }

            return $this->json(200, $this->resources ?? [
                ['name' => 'Other Box', 'provides' => 'server', 'owned' => true, 'clientIdentifier' => 'other-machine', 'accessToken' => 'synthetic-other-token-2222'],
                ['name' => 'Plex A', 'provides' => 'server', 'owned' => true, 'clientIdentifier' => self::MACHINE, 'accessToken' => self::SERVER_TOKEN, 'connections' => $this->connections],
            ]);
        }
        if ($request->getMethod() === 'GET' && $path === '/api/v2/user') {
            if ($request->getHeaderLine('X-Plex-Token') !== self::TOKEN) {
                return $this->json(401, ['errors' => [['code' => 1001, 'message' => 'User could not be authenticated', 'status' => 401]]]);
            }

            return $this->userBody !== null ? new Response($this->userStatus, [], $this->userBody) : $this->json($this->userStatus, $this->account);
        }

        return new Response(404, [], '{}');
    }

    /** The person approves the most recent PIN (or $id) at plex.tv. */
    public function approve(?int $id = null): void
    {
        $id ??= array_key_last($this->pins);
        $this->pins[$id]['token'] = self::TOKEN;
    }

    /** The requests that went to a path, in order. */
    public function to(string $method, string $pathPattern): array
    {
        return array_values(array_filter($this->requests, fn (RequestInterface $r) => $r->getMethod() === $method && preg_match($pathPattern, $r->getUri()->getPath()) === 1));
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
