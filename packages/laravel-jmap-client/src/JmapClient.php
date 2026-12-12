<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Strausmann\JmapClient\Credentials\Credentials;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\JmapMethodFailed;
use Strausmann\JmapClient\Exceptions\JmapProtocolError;
use Strausmann\JmapClient\Exceptions\JmapRequestFailed;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Symfony\Component\Mailer\Envelope;

/**
 * Sends one message over JMAP: read the session (RFC 8620 §2), upload the
 * message as a blob (§6.1), find the Drafts and Sent mailboxes and the
 * sending identity (RFC 8621 §2.3, §6), then import the message into Drafts
 * and submit it in one request, with a back reference from the submission to
 * the imported message and onSuccessUpdateEmail moving it to Sent
 * (RFC 8621 §4.8, §7.5).
 *
 * Every URL is https (RFC 8620 §1.7). The API and upload URLs of the session
 * must be on the origin of the session itself: the credentials are sent
 * there, and a session document must not be able to send them elsewhere.
 * Nothing is logged; failures are exceptions that name a class of failure and
 * never repeat the server's text.
 *
 * https://www.rfc-editor.org/rfc/rfc8620, https://www.rfc-editor.org/rfc/rfc8621
 */
final class JmapClient
{
    /** Seconds until a request without an answer fails, and until a connection must stand. */
    public const TIMEOUT = 15;

    public const CONNECT_TIMEOUT = 5;

    /** Redirects followed when reading the session (/.well-known/jmap redirects). */
    public const MAX_REDIRECTS = 3;

    private const USING = [JmapSession::CORE, JmapSession::MAIL, JmapSession::SUBMISSION];

    public function __construct(
        private readonly Factory $http,
        private readonly string $sessionUrl,
        private readonly Credentials $credentials,
        private readonly ?HostGuard $guard = null,
        private readonly int $timeout = self::TIMEOUT,
    ) {}

    /**
     * Reads the session and checks that it may submit mail.
     *
     * @throws MissingMailScope when the account may not send
     */
    public function session(): JmapSession
    {
        [$response, $url] = $this->getFollowingRedirects($this->sessionUrl, 'the session request');
        $session = JmapSession::fromArray($this->json($response));
        $session = new JmapSession(
            Url::resolve($url, $session->apiUrl),
            Url::resolve($url, $session->uploadUrl),
            $session->capabilities,
            $session->primaryAccounts,
            $session->accountIds,
        );

        foreach ([$session->apiUrl, $session->uploadUrl] as $endpoint) {
            if (Url::origin($endpoint) !== Url::origin($url)) {
                throw new JmapProtocolError('foreign_api_url');
            }
        }
        if ($session->submissionAccount() === null) {
            throw new MissingMailScope;
        }

        return $session;
    }

    /** Uploads an RFC 5322 message and returns its blob id. */
    public function uploadBlob(JmapSession $session, string $accountId, string $rfc5322): string
    {
        $response = $this->send(
            fn () => $this->request($session->uploadUrlFor($accountId))->withBody($rfc5322, 'message/rfc822')->post($session->uploadUrlFor($accountId)),
            'the upload',
        );
        $blobId = $this->json($response)['blobId'] ?? null;
        if (! is_string($blobId) || $blobId === '') {
            throw new JmapProtocolError('upload_without_blob');
        }

        return $blobId;
    }

    /**
     * The Drafts and Sent mailboxes, by their role.
     *
     * @return array{drafts: string, sent: string}
     */
    public function mailboxes(JmapSession $session, string $accountId): array
    {
        $responses = $this->call($session, [
            ['Mailbox/query', ['accountId' => $accountId, 'filter' => ['role' => 'drafts']], 'drafts'],
            ['Mailbox/query', ['accountId' => $accountId, 'filter' => ['role' => 'sent']], 'sent'],
        ]);

        $found = [];
        foreach (['drafts', 'sent'] as $role) {
            $id = $responses[$role]['ids'][0] ?? null;
            if (! is_string($id)) {
                throw new JmapProtocolError("no_{$role}_mailbox");
            }
            $found[$role] = $id;
        }

        return $found;
    }

    /** The identity that sends as $from (case-insensitive), or the first one. */
    public function identityId(JmapSession $session, string $accountId, string $from): string
    {
        $list = $this->call($session, [['Identity/get', ['accountId' => $accountId, 'ids' => null], 'identities']])['identities']['list'] ?? [];
        $first = null;
        foreach (is_array($list) ? $list : [] as $identity) {
            if (! is_array($identity) || ! is_string($identity['id'] ?? null)) {
                continue;
            }
            $first ??= $identity['id'];
            if (is_string($identity['email'] ?? null) && strcasecmp($identity['email'], $from) === 0) {
                return $identity['id'];
            }
        }

        return $first ?? throw new JmapMethodFailed('noIdentity', 'Identity/get');
    }

    /**
     * Imports the uploaded message into Drafts and submits it, in one request.
     *
     * @return string the id of the EmailSubmission
     */
    public function importAndSubmit(JmapSession $session, string $accountId, string $blobId, string $draftsId, string $sentId, string $identityId, Envelope $envelope): string
    {
        $responses = $this->call($session, [
            ['Email/import', [
                'accountId' => $accountId,
                'emails' => ['m' => [
                    'blobId' => $blobId,
                    'mailboxIds' => [$draftsId => true],
                    'keywords' => ['$draft' => true],
                ]],
            ], 'import'],
            ['EmailSubmission/set', [
                'accountId' => $accountId,
                'create' => ['s' => [
                    'emailId' => '#m',
                    'identityId' => $identityId,
                    'envelope' => [
                        'mailFrom' => ['email' => $envelope->getSender()->getAddress(), 'parameters' => null],
                        'rcptTo' => array_map(fn ($address) => ['email' => $address->getAddress(), 'parameters' => null], $envelope->getRecipients()),
                    ],
                ]],
                'onSuccessUpdateEmail' => ['#s' => [
                    "mailboxIds/{$draftsId}" => null,
                    "mailboxIds/{$sentId}" => true,
                    'keywords/$draft' => null,
                ]],
            ], 'submit'],
        ]);

        self::created($responses['import'] ?? [], 'm', 'Email/import');

        return self::created($responses['submit'] ?? [], 's', 'EmailSubmission/set');
    }

    /** All steps for one message; returns the submission id. */
    public function sendMessage(string $rfc5322, Envelope $envelope): string
    {
        $session = $this->session();
        $account = (string) $session->submissionAccount();
        $blobId = $this->uploadBlob($session, $account, $rfc5322);
        $mailboxes = $this->mailboxes($session, $account);
        $identity = $this->identityId($session, $account, $envelope->getSender()->getAddress());

        return $this->importAndSubmit($session, $account, $blobId, $mailboxes['drafts'], $mailboxes['sent'], $identity, $envelope);
    }

    /**
     * One API request; answers the arguments of each method response by its call id.
     *
     * @param  list<array{string, array<string, mixed>, string}>  $calls
     * @return array<string, array<mixed>>
     */
    private function call(JmapSession $session, array $calls): array
    {
        $body = ['using' => self::USING, 'methodCalls' => $calls];
        $response = $this->send(fn () => $this->request($session->apiUrl)->asJson()->post($session->apiUrl, $body), 'a method call');
        $json = $this->json($response);

        $byId = [];
        foreach (is_array($json['methodResponses'] ?? null) ? $json['methodResponses'] : [] as $answer) {
            if (! is_array($answer) || ! is_string($answer[0] ?? null) || ! is_array($answer[1] ?? null) || ! is_string($answer[2] ?? null)) {
                throw new JmapProtocolError('malformed_method_response');
            }
            if ($answer[0] === 'error') {
                $type = is_string($answer[1]['type'] ?? null) ? $answer[1]['type'] : 'unknown';
                $method = self::methodOf($calls, $answer[2]);
                if (in_array($type, ['unknownMethod', 'unknownCapability', 'accountNotSupportedByMethod'], true)) {
                    throw new MissingMailScope;
                }

                throw new JmapMethodFailed($type, $method);
            }
            // The first answer to a call is its own; onSuccessUpdateEmail adds an
            // implicit Email/set answer with the same call id (RFC 8621 §7.5).
            $byId[$answer[2]] ??= $answer[1];
        }

        foreach ($calls as [, , $id]) {
            if (! isset($byId[$id])) {
                throw new JmapProtocolError('missing_method_response');
            }
        }

        return $byId;
    }

    /** @param list<array{string, array<string, mixed>, string}> $calls */
    private static function methodOf(array $calls, string $id): string
    {
        foreach ($calls as [$method, , $callId]) {
            if ($callId === $id) {
                return $method;
            }
        }

        return 'unknown';
    }

    /** @param array<mixed> $arguments */
    private static function created(array $arguments, string $creationId, string $method): string
    {
        $id = $arguments['created'][$creationId]['id'] ?? null;
        if (is_string($id) && $id !== '') {
            return $id;
        }
        $type = $arguments['notCreated'][$creationId]['type'] ?? null;

        throw new JmapMethodFailed(is_string($type) ? $type : 'notCreated', $method);
    }

    /**
     * GET with manual redirects (at most three, https only, the credentials
     * only to the same origin).
     *
     * @return array{Response, string} the answer and the URL that gave it
     */
    private function getFollowingRedirects(string $url, string $step): array
    {
        $origin = Url::origin($url);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (Url::origin($url) !== $origin) {
                throw new JmapProtocolError('cross_origin_redirect');
            }
            $response = $this->send(fn () => $this->request($url)->get($url), $step);
            $location = $response->header('Location');
            if (! $response->redirect() || $location === '') {
                return [$response, $url];
            }
            $url = Url::resolve($url, $location);
        }

        throw new JmapProtocolError('too_many_redirects');
    }

    private function request(string $url): PendingRequest
    {
        if ($this->guard !== null) {
            $options = $this->guard->check($url);
        } elseif (! str_starts_with(strtolower($url), 'https://')) {
            throw new HostNotAllowed('not_https');
        }

        $request = $this->http->timeout($this->timeout)
            ->connectTimeout(min(self::CONNECT_TIMEOUT, $this->timeout))
            ->withoutRedirecting()
            ->acceptJson()
            ->withOptions($options ?? []);

        return $this->credentials->apply($request);
    }

    /** @param callable(): Response $request */
    private function send(callable $request, string $step): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new JmapConnectionFailed($step);
        }

        if ($response->failed()) {
            throw new JmapRequestFailed($response->status(), $step);
        }

        return $response;
    }

    /** @return array<mixed> */
    private function json(Response $response): array
    {
        $json = json_decode($response->body(), true);
        if (! is_array($json)) {
            throw new JmapProtocolError('not_json');
        }

        return $json;
    }
}
