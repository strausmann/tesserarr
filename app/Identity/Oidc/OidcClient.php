<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use Facile\JoseVerifier\JWK\JwksProviderBuilder;
use Facile\OpenIDClient\AuthMethod\AuthMethodFactory;
use Facile\OpenIDClient\AuthMethod\ClientSecretBasic;
use Facile\OpenIDClient\AuthMethod\ClientSecretPost;
use Facile\OpenIDClient\Client\ClientBuilder;
use Facile\OpenIDClient\Client\ClientInterface;
use Facile\OpenIDClient\Client\Metadata\ClientMetadata;
use Facile\OpenIDClient\Issuer\Issuer;
use Facile\OpenIDClient\Issuer\Metadata\IssuerMetadata;
use Facile\OpenIDClient\Service\AuthorizationService;
use Facile\OpenIDClient\Service\Builder\AuthorizationServiceBuilder;
use Facile\OpenIDClient\Token\IdTokenVerifierBuilder;
use GuzzleHttp\Psr7\HttpFactory;
use Throwable;

/**
 * The authorization code flow with an OIDC provider (task 13), on top of
 * facile-it/php-openid-client (https://github.com/facile-it/php-openid-client):
 * discovery, PKCE (S256), nonce, the token request and the verification of
 * the ID token (signature against the provider's keys, issuer, audience,
 * expiry, issued-at with 60 s of clock leeway, nonce).
 *
 * What Tesserarr adds on top, because the library leaves it open:
 * - the discovery document must name exactly the configured issuer
 *   (OpenID Connect Discovery 1.0, section 4.3), and its token and key
 *   endpoints must be https;
 * - the ID token must be signed with an asymmetric algorithm the provider
 *   announces: never `none` and never an HMAC with the client secret;
 * - only `code` comes from the callback: an ID token or access token in the
 *   callback parameters is ignored, the ID token comes from the token
 *   endpoint over TLS;
 * - every request goes through OidcHttpClient (no private addresses, no
 *   redirects, timeouts, size limit).
 *
 * max_age is sent in the authorization request; `auth_time` and `amr` are
 * judged by App\Mfa\AmrEvaluator, not here: a stale sign-in is still a
 * sign-in, only not a proven second factor.
 */
final class OidcClient
{
    /** Asymmetric signature algorithms accepted for an ID token (RFC 7518, RFC 8037). */
    public const ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'ES256', 'ES384', 'ES512', 'EdDSA'];

    public const CLOCK_LEEWAY_SECONDS = 60;

    public function __construct(private readonly OidcHttpClient $http) {}

    /** Where to send the browser to sign in at $provider. */
    public function authorizationUrl(OidcProvider $provider, OidcFlow $flow, string $redirectUri): string
    {
        $client = $this->client($provider, $this->discover($provider), $redirectUri);

        return $this->service()->getAuthorizationUri($client, [
            'response_type' => 'code',
            'scope' => $provider->scopeList(),
            'state' => $flow->state,
            'nonce' => $flow->nonce,
            'code_challenge' => $flow->codeChallenge(),
            'code_challenge_method' => 'S256',
            'max_age' => (string) $provider->max_age,
        ]);
    }

    /**
     * Exchanges $code for tokens and returns the claims of the verified ID
     * token. Throws OidcSignInFailed (DISCOVERY, TOKEN).
     *
     * @return array<string, mixed>
     */
    public function claims(OidcProvider $provider, OidcFlow $flow, #[\SensitiveParameter] string $code, string $redirectUri): array
    {
        $metadata = $this->discover($provider);
        $client = $this->client($provider, $metadata, $redirectUri);

        try {
            $tokens = $this->service()->grant($client, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'code_verifier' => $flow->codeVerifier,
            ]);
        } catch (Throwable $e) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN, $e);
        }

        $idToken = $tokens->getIdToken();
        if ($idToken === null) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN);
        }
        $alg = self::algorithmOf($idToken);
        $announced = $metadata['id_token_signing_alg_values_supported'] ?? null;
        if ($alg === null || ! in_array($alg, self::ALGORITHMS, true)
            || (is_array($announced) && ! in_array($alg, $announced, true))) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN);
        }

        try {
            $claims = (new IdTokenVerifierBuilder)
                ->setClockTolerance(self::CLOCK_LEEWAY_SECONDS)
                ->build($this->client($provider, $metadata, $redirectUri, $alg))
                ->withNonce($flow->nonce)
                ->verify($idToken);
        } catch (Throwable $e) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN, $e);
        }
        // Every flow sends a nonce, so the token has to carry it (Core 1.0, 3.1.3.7 item 11). The library
        // compares a nonce that is there and accepts a token that has none.
        $nonce = $claims['nonce'] ?? null;
        if (! is_string($nonce) || ! hash_equals($flow->nonce, $nonce)) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN);
        }
        if (! self::forThisParty($claims, $provider->client_id)) {
            throw new OidcSignInFailed(OidcSignInFailed::TOKEN);
        }

        return $claims;
    }

    /**
     * OpenID Connect Core 1.0, 3.1.3.7 items 4 and 5 (task review M5): a
     * token for several audiences names this client as its authorised party
     * (`azp`), and an `azp` that is present is this client. The library
     * checks only that the client is one of the audiences.
     *
     * @param  array<string, mixed>  $claims
     */
    private static function forThisParty(array $claims, string $clientId): bool
    {
        $azp = $claims['azp'] ?? null;
        if ($azp !== null && $azp !== $clientId) {
            return false;
        }
        $aud = $claims['aud'] ?? null;

        return ! (is_array($aud) && count($aud) > 1 && $azp !== $clientId);
    }

    /**
     * The discovery document of $provider, checked.
     *
     * @return array<string, mixed>
     */
    private function discover(OidcProvider $provider): array
    {
        $url = rtrim($provider->issuer, '/').'/.well-known/openid-configuration';
        try {
            $response = $this->http->sendRequest((new HttpFactory)->createRequest('GET', $url)->withHeader('Accept', 'application/json'));
            $data = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable $e) {
            throw new OidcSignInFailed(OidcSignInFailed::DISCOVERY, $e);
        }

        if (! is_array($data) || ($data['issuer'] ?? null) !== $provider->issuer) {
            throw new OidcSignInFailed(OidcSignInFailed::DISCOVERY);
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $endpoint) {
            if (! is_string($data[$endpoint] ?? null) || ! str_starts_with(strtolower($data[$endpoint]), 'https://')) {
                throw new OidcSignInFailed(OidcSignInFailed::DISCOVERY);
            }
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @param  array<string, mixed>  $metadata */
    private function client(OidcProvider $provider, array $metadata, string $redirectUri, ?string $alg = null): ClientInterface
    {
        $factory = new HttpFactory;
        /** @var non-empty-string $jwksUri */
        $jwksUri = $metadata['jwks_uri'];
        $jwks = (new JwksProviderBuilder)->withJwksUri($jwksUri)->withHttpClient($this->http)->withRequestFactory($factory)->build();
        $methods = $metadata['token_endpoint_auth_methods_supported'] ?? null;
        // client_secret_basic is the default of RFC 8414 / OIDC Discovery when nothing is announced.
        $method = is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true)
            ? 'client_secret_post'
            : 'client_secret_basic';

        return (new ClientBuilder)
            // @phpstan-ignore argument.type (discover() checked issuer and the endpoints; the library reads the rest as given)
            ->setIssuer(new Issuer(IssuerMetadata::fromArray($metadata), $jwks))
            // @phpstan-ignore argument.type (client_id is required and validated non-empty by OidcProviderController)
            ->setClientMetadata(ClientMetadata::fromArray(array_filter([
                'client_id' => $provider->client_id,
                'client_secret' => $provider->client_secret,
                'redirect_uris' => [$redirectUri],
                'token_endpoint_auth_method' => $method,
                'id_token_signed_response_alg' => $alg,
            ], fn ($value) => $value !== null)))
            ->setAuthMethodFactory(new AuthMethodFactory([new ClientSecretBasic, new ClientSecretPost]))
            ->setHttpClient($this->http)
            ->build();
    }

    private function service(): AuthorizationService
    {
        $builder = new AuthorizationServiceBuilder;
        $builder->setHttpClient($this->http);
        $builder->setRequestFactory(new HttpFactory);

        return $builder->build();
    }

    private static function algorithmOf(string $jwt): ?string
    {
        $header = explode('.', $jwt)[0];
        $decoded = base64_decode(strtr($header, '-_', '+/'), true);
        $json = $decoded === false ? null : json_decode($decoded, true);

        return is_array($json) && is_string($json['alg'] ?? null) ? $json['alg'] : null;
    }
}
