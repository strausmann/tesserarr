<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Strausmann\JmapClient\Exceptions\DiscoveryFailed;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\ResponseRefused;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapSession;
use Strausmann\JmapClient\ResponseGuard;
use Strausmann\JmapClient\Url;

/**
 * Finds the JMAP session of an e-mail address or a domain, in this order:
 *
 * 1. the PACC document https://ua-auto-config.<domain>/.well-known/user-agent-configuration.json
 *    (draft-ietf-mailmaint-pacc, https://datatracker.ietf.org/doc/draft-ietf-mailmaint-pacc/),
 *    which may also name the OAuth issuer;
 * 2. the SRV record _jmap._tcp.<domain> and /.well-known/jmap on its target
 *    (RFC 8620 §2.2, https://www.rfc-editor.org/rfc/rfc8620#section-2.2);
 * 3. https://<domain>/.well-known/jmap.
 *
 * Redirects are followed, at most three, https only, and never to a host in a
 * private network unless that is allowed (HostGuard). A session is "found"
 * when it answers 200 with a session document or 401; without accounts it
 * means "sign in first". Mozilla autoconfig is not used: it describes no JMAP.
 * fromUrl() takes a session URL the operator typed in.
 */
final class SessionLocator
{
    public const PACC_PATH = '/.well-known/user-agent-configuration.json';

    /** How many targets of the SRV records are asked at most. */
    public const SRV_RECORDS = 10;

    /** One search, whatever it follows: no further request once this many seconds have passed. */
    public const SEARCH_SECONDS = 30;

    /** When the running search ends. */
    private ?Carbon $deadline = null;

    public function __construct(
        private readonly Factory $http,
        private readonly DnsResolver $dns,
        private readonly HostGuard $guard,
    ) {}

    /** @throws DiscoveryFailed|HostNotAllowed */
    public function locate(string $emailOrDomain): DiscoveredSession
    {
        $domain = self::domainOf($emailOrDomain);
        $this->deadline = Carbon::now()->addSeconds(self::SEARCH_SECONDS);
        $refusal = null;

        foreach ([fn () => $this->viaPacc($domain), fn () => $this->viaSrv($domain), fn () => $this->viaWellKnown($domain)] as $attempt) {
            try {
                $found = $attempt();
            } catch (HostNotAllowed $refused) {
                // Remembered: when nothing else is found, the refusal is the answer.
                $refusal = $refused;

                continue;
            }
            if ($found !== null) {
                return $found;
            }
        }

        throw $refusal ?? new DiscoveryFailed('not_found');
    }

    /** @throws DiscoveryFailed|HostNotAllowed */
    public function fromUrl(string $sessionUrl): DiscoveredSession
    {
        $this->deadline = Carbon::now()->addSeconds(self::SEARCH_SECONDS);

        return $this->probe($sessionUrl, DiscoveredSession::MANUAL)
            ?? throw new DiscoveryFailed('no_session_at_url');
    }

    public static function domainOf(string $emailOrDomain): string
    {
        $domain = strtolower(trim($emailOrDomain));
        if (str_contains($domain, '@')) {
            $domain = substr($domain, (int) strrpos($domain, '@') + 1);
        }
        $domain = rtrim($domain, '.');
        if (preg_match('/\A(?=.{1,253}\z)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $domain) !== 1) {
            throw new DiscoveryFailed('invalid_domain');
        }

        return $domain;
    }

    private function viaPacc(string $domain): ?DiscoveredSession
    {
        $url = "https://ua-auto-config.{$domain}".self::PACC_PATH;
        $response = $this->get($url, 0);
        if ($response === null || $response[0]->status() !== 200) {
            return null;
        }

        $json = json_decode($response[0]->body(), true);
        if (! is_array($json)) {
            return null;
        }
        // The draft nests the protocols under "protocols" and the OAuth
        // issuer under "authentication"; both places are read.
        $jmap = $json['protocols']['jmap']['url'] ?? $json['jmap']['url'] ?? null;
        $issuer = $json['authentication']['oauth-public']['issuer'] ?? $json['oauth-public']['issuer'] ?? null;
        if (! is_string($jmap) || $jmap === '') {
            return null;
        }

        return $this->probe($jmap, DiscoveredSession::PACC, is_string($issuer) && $issuer !== '' ? $issuer : null);
    }

    private function viaSrv(string $domain): ?DiscoveredSession
    {
        $records = array_values(array_filter($this->dns->srv("_jmap._tcp.{$domain}"), fn (array $r) => $r['target'] !== '' && $r['target'] !== '.'));
        usort($records, fn (array $a, array $b) => [$a['priority'], -$a['weight']] <=> [$b['priority'], -$b['weight']]);

        // Whoever answers for the domain chooses the records: not all of them are asked, and not for ever.
        foreach (array_slice($records, 0, self::SRV_RECORDS) as $record) {
            $host = rtrim(strtolower($record['target']), '.');
            $port = $record['port'] === 443 ? '' : ':'.$record['port'];
            $found = $this->probe("https://{$host}{$port}/.well-known/jmap", DiscoveredSession::SRV);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function viaWellKnown(string $domain): ?DiscoveredSession
    {
        return $this->probe("https://{$domain}/.well-known/jmap", DiscoveredSession::WELL_KNOWN);
    }

    /** The session at $url (after redirects), or null when nothing answers like one. */
    private function probe(string $url, string $source, ?string $issuer = null): ?DiscoveredSession
    {
        $answer = $this->get($url, JmapClient::MAX_REDIRECTS);
        if ($answer === null) {
            return null;
        }
        [$response, $final] = $answer;
        $challenge = Challenge::parse($response->header('WWW-Authenticate'));

        if ($response->status() === 401) {
            return new DiscoveredSession($final, $source, true, null, $challenge, $issuer);
        }
        if ($response->status() !== 200) {
            return null;
        }

        $json = json_decode($response->body(), true);
        if (! is_array($json)) {
            return null;
        }
        try {
            $session = JmapSession::fromArray($json);
        } catch (JmapException) {
            return null;
        }
        $session = new JmapSession(
            Url::resolve($final, $session->apiUrl),
            Url::resolve($final, $session->uploadUrl),
            $session->capabilities,
            $session->primaryAccounts,
            $session->accountIds,
        );

        return new DiscoveredSession($final, $source, $session->signInRequired(), $session, $challenge, $issuer);
    }

    /**
     * GET without credentials, following up to $redirects redirects. Null
     * when the host does not answer; HostNotAllowed when a hop leaves https
     * or points into a private network.
     *
     * @return array{Response, string}|null
     */
    private function get(string $url, int $redirects): ?array
    {
        for ($hop = 0; $hop <= $redirects; $hop++) {
            // Looked at twice: the name lookup of the check takes its own time out of the same budget.
            if ($this->secondsLeft() <= 0) {
                return null;
            }
            try {
                $options = $this->guard->check($url);
            } catch (HostNotAllowed $refused) {
                if ($refused->reason === 'unresolvable') {
                    return null;
                }

                throw $refused;
            }
            $left = $this->secondsLeft();
            if ($left <= 0) {
                return null;
            }
            try {
                $response = ResponseGuard::send(
                    $this->http->timeout(min(JmapClient::TIMEOUT, $left))
                        ->connectTimeout(min(JmapClient::CONNECT_TIMEOUT, $left))
                        ->withoutRedirecting()
                        ->acceptJson()
                        ->withOptions($options),
                    static fn (PendingRequest $request) => $request->get($url),
                );
            } catch (ConnectionException|ResponseRefused) {
                // An answer that is not read is like none: nothing answers like a session there.
                return null;
            }

            $location = $response->header('Location');
            if (! $response->redirect() || $location === '') {
                return [$response, $url];
            }
            $url = Url::resolve($url, $location);
        }

        throw new DiscoveryFailed('too_many_redirects');
    }

    /** @phpstan-impure the clock moves between two looks */
    private function secondsLeft(): int
    {
        return $this->deadline === null ? self::SEARCH_SECONDS : (int) ceil(Carbon::now()->diffInSeconds($this->deadline));
    }
}
