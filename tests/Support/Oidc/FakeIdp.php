<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Oidc;

use App\Identity\Oidc\OidcHttpClient;
use GuzzleHttp\Psr7\Response;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\JWKSet;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A synthetic OIDC provider for the tests (task 13): discovery document,
 * key set and token endpoint of several issuers, answered in process
 * through OidcHttpClient. Every key is made here, nothing comes from a real
 * provider. The next token answer of an issuer is set with willIssue().
 */
final class FakeIdp implements OidcHttpClient
{
    /** As the value of a claim or header field of willIssue(): leave it out of the token. */
    public const ABSENT = "\0absent";

    /** @var array<string, JWK> one key per kind and process: generating RSA keys is slow */
    private static array $keys = [];

    /** @var array<string, array{alg: string, key: JWK, discovery: array<string, mixed>, next: array<string, mixed>|null, signWith: JWK|null, header: array<string, mixed>, raw?: string}> */
    private array $issuers = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    public static function key(string $kind = 'RS256', string $kid = 'test-key-1'): JWK
    {
        return self::$keys[$kind.'|'.$kid] ??= match ($kind) {
            'ES256' => JWKFactory::createECKey('P-256', ['alg' => 'ES256', 'use' => 'sig', 'kid' => $kid]),
            default => JWKFactory::createRSAKey(2048, ['alg' => $kind, 'use' => 'sig', 'kid' => $kid]),
        };
    }

    /** @param  array<string, mixed>  $discovery  overrides of the discovery document */
    public function addIssuer(string $issuer, string $alg = 'RS256', array $discovery = [], string $kid = 'test-key-1'): self
    {
        $base = rtrim($issuer, '/');
        $this->issuers[$issuer] = [
            'alg' => $alg,
            'key' => self::key($alg, $kid),
            'discovery' => array_merge([
                'issuer' => $issuer,
                'authorization_endpoint' => $base.'/authorize',
                'token_endpoint' => $base.'/token',
                'jwks_uri' => $base.'/jwks',
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => [$alg],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
                'code_challenge_methods_supported' => ['S256'],
            ], $discovery),
            'next' => null,
            'signWith' => null,
            'header' => [],
        ];

        return $this;
    }

    /**
     * The claims of the next ID token of $issuer (iss, aud, iat and exp are
     * filled in unless given). $signWith signs it with another key;
     * $header overrides the protected header (alg, kid).
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    public function willIssue(string $issuer, array $claims, ?JWK $signWith = null, array $header = []): void
    {
        $this->issuers[$issuer]['next'] = $claims;
        $this->issuers[$issuer]['signWith'] = $signWith;
        $this->issuers[$issuer]['header'] = $header;
    }

    /** The next token answer of $issuer carries $idToken as it is written. */
    public function willAnswerWithToken(string $issuer, string $idToken): void
    {
        $this->issuers[$issuer]['next'] = [];
        $this->issuers[$issuer]['raw'] = $idToken;
    }

    /** The last request whose URL ends with $suffix. */
    public function lastRequestTo(string $suffix): ?RequestInterface
    {
        foreach (array_reverse($this->requests) as $request) {
            if (str_ends_with($request->getUri()->getPath(), $suffix)) {
                return $request;
            }
        }

        return null;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $url = (string) $request->getUri()->withQuery('');
        foreach ($this->issuers as $issuer => $config) {
            $base = rtrim($issuer, '/');
            if ($url === $base.'/.well-known/openid-configuration') {
                return self::json($config['discovery']);
            }
            if ($url === $config['discovery']['jwks_uri']) {
                $public = (new JWKSet([$config['key']->toPublic()]))->all();

                return self::json(['keys' => array_map(fn (JWK $k) => $k->all(), $public)]);
            }
            if ($url === $config['discovery']['token_endpoint']) {
                return $this->token($issuer, $request);
            }
        }

        return new Response(404);
    }

    private function token(string $issuer, RequestInterface $request): ResponseInterface
    {
        $config = $this->issuers[$issuer];
        if ($config['next'] === null) {
            return self::json(['error' => 'invalid_grant'], 400);
        }
        parse_str((string) $request->getBody(), $form);
        $now = time();
        $claims = array_merge([
            'iss' => $issuer,
            'aud' => 'tesserarr-client',
            'iat' => $now,
            'exp' => $now + 300,
            'auth_time' => $now - 5,
        ], $config['next']);
        $this->issuers[$issuer]['next'] = null;
        $key = $config['signWith'] ?? $config['key'];
        $header = array_merge(['alg' => $config['alg'], 'kid' => $key->has('kid') ? $key->get('kid') : 'x', 'typ' => 'JWT'], $config['header']);
        $present = fn (mixed $value): bool => $value !== self::ABSENT;

        return self::json([
            'access_token' => 'synthetic-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 300,
            'id_token' => $config['raw'] ?? self::sign(array_filter($claims, $present), $key, array_filter($header, $present)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    public static function sign(array $claims, JWK $key, array $header): string
    {
        $manager = new AlgorithmManager([new RS256, new ES256, new HS256]);
        $jws = (new JWSBuilder($manager))->create()
            ->withPayload((string) json_encode($claims))
            ->addSignature($key, $header)
            ->build();

        return (new CompactSerializer)->serialize($jws, 0);
    }

    /** @param  array<string, mixed>  $body */
    private static function json(array $body, int $status = 200): ResponseInterface
    {
        $json = json_encode($body);
        if ($json === false) {
            throw new RuntimeException('json');
        }

        return new Response($status, ['Content-Type' => 'application/json'], $json);
    }
}
