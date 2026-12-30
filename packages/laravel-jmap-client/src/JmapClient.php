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
use Strausmann\JmapClient\Exceptions\DraftNotRemoved;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\JmapLedgerUnavailable;
use Strausmann\JmapClient\Exceptions\JmapLookupUnclear;
use Strausmann\JmapClient\Exceptions\JmapMethodFailed;
use Strausmann\JmapClient\Exceptions\JmapProtocolError;
use Strausmann\JmapClient\Exceptions\JmapRequestFailed;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\ResponseRefused;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Symfony\Component\Mailer\Envelope;
use Throwable;

/**
 * Sends one message over JMAP: read the session (RFC 8620 §2), upload the
 * message as a blob (§6.1), find the Drafts and Sent mailboxes and the
 * sending identity (RFC 8621 §2.3, §6), then import the message into Drafts
 * and submit it in one request, with a back reference from the submission to
 * the imported message and onSuccessUpdateEmail moving it to Sent
 * (RFC 8621 §4.8, §7.5).
 *
 * Sending is idempotent. A message that carries a Message-ID (RFC 5322
 * §3.6.4) is looked up by it first (Email/query with the `header` filter,
 * RFC 8621 §4.4.1, then EmailSubmission/query with `emailIds`, §7.3): a
 * message the account has submitted already is not sent again, a draft of an
 * earlier attempt is submitted instead of importing a second copy. RFC 8621
 * §7.5 runs onSuccessUpdateEmail only for a submission that was created; when
 * the submission is refused the client destroys the imported draft itself
 * (Email/set, §4.6). When the answer to the submission is lost the outcome is
 * SubmissionUnknown. One message takes at most SEND_BUDGET seconds in all.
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

    /**
     * Seconds all requests for one message may take together. A queue worker
     * stops a job after 60 s (queue:work --timeout) and hands it to a second
     * worker after retry_after (90 s by default); a send that is over before
     * either cannot be repeated while it is still running.
     */
    public const SEND_BUDGET = 45;

    /** Messages one page of the look into a folder holds, and the pages looked at: 150 messages of the window. */
    public const SCAN_PAGE = 50;

    public const SCAN_PAGES = 3;

    /** Seconds before the first attempt that the look into the folders still reaches (clocks of two machines differ). */
    public const SCAN_TOLERANCE = 300;

    /** The look into the folders reaches this far back when the caller does not know when the mail was queued. */
    public const SCAN_DEFAULT_WINDOW = 86400;

    /**
     * The attempts a queue makes for a mail (the worker runs with --tries=3). The last one turns a look that could not be
     * finished into SubmissionUnknown: the earlier attempts may have sent the message.
     */
    public const ATTEMPTS = 3;

    /** Redirects followed when reading the session (/.well-known/jmap redirects). */
    public const MAX_REDIRECTS = 3;

    private const USING = [JmapSession::CORE, JmapSession::MAIL, JmapSession::SUBMISSION];

    public function __construct(
        private readonly Factory $http,
        private readonly string $sessionUrl,
        private readonly Credentials $credentials,
        private readonly ?HostGuard $guard = null,
        private readonly int $timeout = self::TIMEOUT,
        private readonly float $budget = self::SEND_BUDGET,
        private readonly ?SendLedger $ledger = null,
    ) {}

    /** The limits of the request being sent. */
    private ?ResponseGuard $limits = null;

    /** The moment the budget of the message in hand is used up; null outside sendMessage(). */
    private ?float $deadline = null;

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
     * When the submission is not created the draft is destroyed again.
     *
     * @param  bool  $verifiable  whether a later attempt can ask the account for the message (see SubmissionUnknown)
     * @return string the id of the EmailSubmission
     *
     * @throws SubmissionUnknown when no definite answer came back
     * @throws DraftNotRemoved when the submission was refused and the draft stays
     */
    public function importAndSubmit(JmapSession $session, string $accountId, string $blobId, string $draftsId, string $sentId, string $identityId, Envelope $envelope, bool $verifiable = false): string
    {
        return $this->deliver($session, $accountId, $blobId, null, $draftsId, $sentId, $identityId, $envelope, $verifiable);
    }

    /**
     * All steps for one message; returns the submission id.
     *
     * The first attempt for a message sends at once: nothing can be there twice.
     * Every later one (the ledger says an attempt began before, or there is no
     * ledger to ask) first looks for the message: by its Message-ID with the
     * header filter, and when that finds nothing, in the Sent and Drafts folders
     * without the search index (the index may lag behind, or be off). Only when
     * both are empty is the message new. A look that cannot be finished sends
     * nothing: it is tried again with the next attempt, and the last attempt
     * turns it into an unknown outcome (SubmissionUnknown, not tried again).
     *
     * @param  int|null  $since  unix time the message was queued; null asks the ledger, then takes the last 24 hours
     */
    public function sendMessage(string $rfc5322, Envelope $envelope, ?int $since = null): string
    {
        $this->deadline = microtime(true) + $this->budget;
        try {
            $session = $this->session();
            $account = (string) $session->submissionAccount();
            $mailboxes = $this->mailboxes($session, $account);
            $identity = $this->identityId($session, $account, $envelope->getSender()->getAddress());

            $messageId = self::messageIdOf($rfc5322);
            $verifiable = $messageId !== null;
            try {
                $attempt = $messageId !== null && $this->ledger !== null ? $this->ledger->begin($messageId) + 1 : null;
                $since ??= $this->ledger?->queuedAt($rfc5322);
            } catch (Throwable) {
                // The note could not be made or read (a database, a cache server): nothing is sent, and the text of the failure
                // (it may hold a statement) is dropped. Another attempt tries again.
                throw new JmapLedgerUnavailable;
            }
            $found = null;
            $isDraft = false;
            if ($messageId !== null && $attempt !== 1) {
                [$found, $isDraft] = $this->lookup($session, $account, $messageId, $mailboxes, $since ?? time() - self::SCAN_DEFAULT_WINDOW, $attempt);
            }
            // A message that is no draft any more was submitted: onSuccessUpdateEmail took the $draft keyword off it
            // (the server may have dropped the EmailSubmission record since, RFC 8621 §7.5).
            if ($found !== null && ! $isDraft) {
                return $found;
            }
            $draftId = $found;
            if ($draftId !== null) {
                $submitted = $this->findSubmission($session, $account, $draftId);
                if ($submitted !== null) {
                    return $submitted;
                }

                return $this->deliver($session, $account, null, $draftId, $mailboxes['drafts'], $mailboxes['sent'], $identity, $envelope, $verifiable);
            }

            $blobId = $this->uploadBlob($session, $account, $rfc5322);

            return $this->deliver($session, $account, $blobId, null, $mailboxes['drafts'], $mailboxes['sent'], $identity, $envelope, $verifiable);
        } finally {
            $this->deadline = null;
        }
    }

    /**
     * The look for a message an earlier attempt may have sent. Whatever goes wrong in it sent nothing in this attempt:
     * it is tried again, and the last attempt (ATTEMPTS) says "unknown" and stops.
     *
     * @param  array{drafts: string, sent: string}  $mailboxes
     * @return array{?string, bool} the id of the Email, and whether it is a draft
     */
    private function lookup(JmapSession $session, string $account, string $messageId, array $mailboxes, int $since, ?int $attempt): array
    {
        try {
            [$found, $isDraft] = $this->findEmail($session, $account, $messageId);

            return $found !== null ? [$found, $isDraft] : $this->findInFolders($session, $account, $messageId, ['sent' => $mailboxes['sent'], 'drafts' => $mailboxes['drafts']], $since);
        } catch (JmapException $failed) {
            if ($attempt !== null && $attempt >= self::ATTEMPTS) {
                throw new SubmissionUnknown(false, 'the look for the message');
            }

            throw $failed instanceof SubmissionUnknown ? new JmapLookupUnclear('the look into the folders') : $failed;
        }
    }

    /**
     * The Message-ID of an RFC 5322 message, without the angle brackets; null
     * when the header is absent or is not a single msg-id (RFC 5322 §3.6.4)
     * of a form that is safe to put into a filter.
     */
    public static function messageIdOf(string $rfc5322): ?string
    {
        $head = (preg_split('/\r?\n\r?\n/', $rfc5322, 2) ?: [''])[0];
        // Unfold (RFC 5322 §2.2.3), then take the first Message-ID field.
        $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', $head);
        if (preg_match('/^Message-ID:[ \t]*<([A-Za-z0-9!#$%&\'*+\/=?^_`{|}~.-]{1,200}@[A-Za-z0-9.\[\]:-]{1,255})>[ \t]*\r?$/im', $head, $found) !== 1) {
            return null;
        }

        return $found[1];
    }

    /**
     * Asks the account for the message with this Message-ID, with the header
     * filter. An empty answer proves nothing: the filter runs on a search
     * index that may lag behind or be off (findInFolders() looks next).
     *
     * @return array{?string, bool} the id of the Email it holds, and whether that is still a draft
     */
    private function findEmail(JmapSession $session, string $accountId, string $messageId): array
    {
        [$answers, $errors] = $this->callRaw($session, [
            ['Email/query', ['accountId' => $accountId, 'filter' => ['header' => ['Message-ID', "<{$messageId}>"]], 'limit' => 5], 'found'],
            ['Email/get', ['accountId' => $accountId, '#ids' => ['resultOf' => 'found', 'name' => 'Email/query', 'path' => '/ids'], 'properties' => ['messageId', 'keywords']], 'fetched'],
        ]);
        if (isset($errors['found'])) {
            // The filter is optional to support in practice (RFC 8620 §5.5 names the error): the folders are looked at.
            if ($errors['found'] === 'unsupportedFilter') {
                return [null, false];
            }

            throw new JmapMethodFailed($errors['found'], 'Email/query');
        }
        if (isset($errors['fetched'])) {
            throw new JmapMethodFailed($errors['fetched'], 'Email/get');
        }

        return self::matching($answers['fetched'] ?? [], $messageId);
    }

    /**
     * The newest messages of the Sent and Drafts folders since the first attempt, read without the search index
     * (Email/query with inMailbox and after, RFC 8621 §4.4.1), compared by their Message-ID. Paged, with a limit.
     *
     * @param  array<string, string>  $folders  role => mailbox id
     * @return array{?string, bool} the id of the Email, and whether it is a draft
     *
     * @throws SubmissionUnknown when the folders could not be read to the end: the message may be there
     */
    private function findInFolders(JmapSession $session, string $accountId, string $messageId, array $folders, int $since): array
    {
        // A change of the account while the pages are read (mail comes in, another sender sends) starts the read once more.
        for ($round = 0; $round < 2; $round++) {
            $result = $this->readFolders($session, $accountId, $messageId, $folders, $since);
            if ($result !== null) {
                return $result;
            }
        }

        throw new SubmissionUnknown(false, 'the look into the folders');
    }

    /**
     * One read of the folders from their first page on.
     *
     * @param  array<string, string>  $folders  role => mailbox id
     * @return array{?string, bool}|null null when the account changed while the pages were read
     */
    private function readFolders(JmapSession $session, string $accountId, string $messageId, array $folders, int $since): ?array
    {
        $after = gmdate('Y-m-d\TH:i:s\Z', $since - self::SCAN_TOLERANCE);
        // The folders still being read, where the next page of each begins, and the states of its first page
        // (a change while reading is unclear).
        $open = $folders;
        $position = array_fill_keys(array_keys($folders), 0);
        $seen = [];
        for ($page = 0; $page < self::SCAN_PAGES && $open !== []; $page++) {
            // The state of the account before any folder is asked: a mail that moves between the two folders while
            // they are read changes it, and a read that began before the move and ended after it is not trusted.
            $calls = [['Email/get', ['accountId' => $accountId, 'ids' => [], 'properties' => ['messageId']], 'base']];
            foreach ($open as $role => $mailbox) {
                $calls[] = ['Email/query', [
                    'accountId' => $accountId,
                    'filter' => ['inMailbox' => $mailbox, 'after' => $after],
                    'sort' => [['property' => 'receivedAt', 'isAscending' => false]],
                    'position' => $position[$role],
                    'limit' => self::SCAN_PAGE,
                    'calculateTotal' => true,
                ], "q-{$role}"];
                $calls[] = ['Email/get', ['accountId' => $accountId, '#ids' => ['resultOf' => "q-{$role}", 'name' => 'Email/query', 'path' => '/ids'], 'properties' => ['messageId', 'keywords']], "g-{$role}"];
            }
            try {
                [$answers, $errors] = $this->callRaw($session, $calls);
            } catch (JmapProtocolError) {
                throw new SubmissionUnknown(false, 'the look into the folders');
            }
            if ($errors !== []) {
                throw new SubmissionUnknown(false, 'the look into the folders');
            }
            $base = $answers['base']['state'] ?? null;
            if (! is_string($base)) {
                throw new SubmissionUnknown(false, 'the look into the folders');
            }
            $seen['account'] ??= $base;
            if ($seen['account'] !== $base) {
                return null;
            }
            foreach (array_keys($open) as $role) {
                $query = $answers["q-{$role}"] ?? [];
                $fetched = $answers["g-{$role}"] ?? [];
                $ids = $query['ids'] ?? null;
                // Whatever is not plainly complete is unclear, and unclear never means "not sent": the page must be a list of
                // ids, Email/get must have returned every one of them (an id in notFound is missing from the list), and nothing may have changed while reading.
                if (! is_array($ids) || ! array_is_list($ids) || array_filter($ids, fn ($id) => ! is_string($id)) !== []
                    || ! is_array($fetched['list'] ?? null)
                    || ! self::sameIds($ids, $fetched['list'])
                    || ! is_string($query['queryState'] ?? null) || ! is_string($fetched['state'] ?? null)) {
                    throw new SubmissionUnknown(false, 'the look into the folders');
                }
                if (! self::unchanged($seen, $role, $query['queryState'], $fetched['state'])) {
                    return null;
                }
                [$id, $isDraft] = self::matching($fetched, $messageId);
                if ($id !== null) {
                    return [$id, $isDraft];
                }
                $count = count($ids);
                $total = $query['total'] ?? null;
                // Done with a folder at an empty page, or when the total says everything was read.
                if ($count === 0 || (is_int($total) && $total <= $position[$role] + $count)) {
                    unset($open[$role]);

                    continue;
                }
                // The next page begins after what was received, not after what was asked for: a server may cut a page short.
                $position[$role] += $count;
            }
        }
        if ($open !== []) {
            throw new SubmissionUnknown(false, 'the look into the folders');
        }

        return [null, false];
    }

    /**
     * Whether Email/get returned exactly the Emails of the page.
     *
     * @param  list<string>  $ids
     * @param  array<mixed>  $list
     */
    private static function sameIds(array $ids, array $list): bool
    {
        $got = [];
        foreach ($list as $email) {
            if (! is_array($email) || ! is_string($email['id'] ?? null)) {
                return false;
            }
            $got[] = $email['id'];
        }
        sort($got);
        $wanted = $ids;
        sort($wanted);

        return $got === $wanted;
    }

    /**
     * Compares what a page says about the account with what the first page said. The Email state belongs to the whole
     * account, so it must be the same in every answer of the read, the Sent and the Drafts alike: a mail that moves
     * from Drafts to Sent between the two queries of one request would otherwise be in neither answer. The query state
     * belongs to a folder.
     *
     * @param  array<string, string>  $seen  what the first answers said: `account` the Email state, a role its query state
     */
    private static function unchanged(array &$seen, string $role, string $queryState, string $state): bool
    {
        $seen['account'] ??= $state;
        $seen[$role] ??= $queryState;

        return $seen['account'] === $state && $seen[$role] === $queryState;
    }

    /**
     * The Email of an Email/get answer whose Message-ID is exactly this one: the filter matches text inside the
     * header, a search index may match loosely.
     *
     * @param  array<mixed>  $answer
     * @return array{?string, bool}
     */
    private static function matching(array $answer, string $messageId): array
    {
        foreach (is_array($answer['list'] ?? null) ? $answer['list'] : [] as $email) {
            if (is_array($email) && is_string($email['id'] ?? null) && is_array($email['messageId'] ?? null) && in_array($messageId, $email['messageId'], true)) {
                return [$email['id'], is_array($email['keywords'] ?? null) && ($email['keywords']['$draft'] ?? false) === true];
            }
        }

        return [null, false];
    }

    /** The id of the EmailSubmission of this Email, or null when it was never submitted. */
    private function findSubmission(JmapSession $session, string $accountId, string $emailId): ?string
    {
        $answers = $this->call($session, [['EmailSubmission/query', ['accountId' => $accountId, 'filter' => ['emailIds' => [$emailId]], 'limit' => 1], 'submissions']]);
        $id = $answers['submissions']['ids'][0] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Creates the submission, of a draft imported in the same request ($blobId)
     * or of one that exists ($emailId), and removes the draft when it is
     * refused.
     */
    private function deliver(JmapSession $session, string $accountId, ?string $blobId, ?string $emailId, string $draftsId, string $sentId, string $identityId, Envelope $envelope, bool $verifiable): string
    {
        $calls = [];
        if ($blobId !== null) {
            $calls[] = ['Email/import', [
                'accountId' => $accountId,
                'emails' => ['m' => [
                    'blobId' => $blobId,
                    'mailboxIds' => [$draftsId => true],
                    'keywords' => ['$draft' => true],
                ]],
            ], 'import'];
        }
        $calls[] = ['EmailSubmission/set', [
            'accountId' => $accountId,
            'create' => ['s' => [
                'emailId' => $blobId !== null ? '#m' : $emailId,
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
        ], 'submit'];

        try {
            [$answers, $errors] = $this->callRaw($session, $calls, $verifiable);
        } catch (JmapProtocolError) {
            // The request went out; what came back is not an answer to it.
            throw new SubmissionUnknown($verifiable, 'the submission');
        }

        $submission = $answers['submit']['created']['s']['id'] ?? null;
        if (is_string($submission) && $submission !== '') {
            return $submission;
        }

        // RFC 8620 §3.6.2: serverPartialFail means some of the changes happened. The submission may exist, and the
        // message is the only thing the next attempt can find it by: nothing is destroyed.
        if (($errors['submit'] ?? null) === 'serverPartialFail') {
            throw new SubmissionUnknown($verifiable, 'the submission');
        }

        // Refused. The import is the first step: when it failed, nothing exists that could stay behind.
        [$type, $method] = match (true) {
            isset($errors['import']) => [$errors['import'], 'Email/import'],
            $blobId !== null && ! is_string($answers['import']['created']['m']['id'] ?? null) => [self::setErrorType($answers['import'] ?? [], 'm'), 'Email/import'],
            isset($errors['submit']) => [$errors['submit'], 'EmailSubmission/set'],
            default => [self::setErrorType($answers['submit'] ?? [], 's'), 'EmailSubmission/set'],
        };
        $draft = $blobId !== null ? ($answers['import']['created']['m']['id'] ?? null) : $emailId;
        if (is_string($draft) && $draft !== '') {
            $this->destroyDraft($session, $accountId, $draft, $verifiable, $type);
        }

        throw self::refusal($type, $method);
    }

    /** Email/set destroy of the draft of a refused submission (RFC 8621 §4.6). */
    private function destroyDraft(JmapSession $session, string $accountId, string $draftId, bool $verifiable, string $refusal): void
    {
        try {
            $answer = $this->call($session, [['Email/set', ['accountId' => $accountId, 'destroy' => [$draftId]], 'destroy']])['destroy'];
        } catch (JmapException) {
            throw new DraftNotRemoved($verifiable, $refusal);
        }

        $destroyed = is_array($answer['destroyed'] ?? null) && in_array($draftId, $answer['destroyed'], true);
        $gone = ($answer['notDestroyed'][$draftId]['type'] ?? null) === 'notFound';
        if (! $destroyed && ! $gone) {
            throw new DraftNotRemoved($verifiable, $refusal);
        }
    }

    /** @param array<mixed> $arguments */
    private static function setErrorType(array $arguments, string $creationId): string
    {
        $type = $arguments['notCreated'][$creationId]['type'] ?? null;

        return is_string($type) ? $type : 'notCreated';
    }

    private static function refusal(string $type, string $method): JmapException
    {
        return in_array($type, ['unknownMethod', 'unknownCapability', 'accountNotSupportedByMethod'], true)
            ? new MissingMailScope
            : new JmapMethodFailed($type, $method);
    }

    /**
     * One API request; answers the arguments of each method response by its
     * call id. A method that failed is an exception (see callRaw() for the
     * other way).
     *
     * @param  list<array{string, array<string, mixed>, string}>  $calls
     * @return array<string, array<mixed>>
     */
    private function call(JmapSession $session, array $calls): array
    {
        [$answers, $errors] = $this->callRaw($session, $calls);
        foreach ($calls as [$method, , $id]) {
            if (isset($errors[$id])) {
                throw self::refusal($errors[$id], $method);
            }
        }

        return $answers;
    }

    /**
     * One API request; answers the arguments of each method response by its
     * call id, and the error type of each method that failed by its call id
     * (RFC 8620 §3.6.2), so that the caller can clean up after a part of the
     * request that did succeed.
     *
     * @param  list<array{string, array<string, mixed>, string}>  $calls
     * @param  bool|null  $verifiable  null for a request that changes nothing; for one that does, whether a later
     *                                 attempt can ask the account for the outcome (see SubmissionUnknown)
     * @return array{array<string, array<mixed>>, array<string, string>}
     */
    private function callRaw(JmapSession $session, array $calls, ?bool $verifiable = null): array
    {
        $body = ['using' => self::USING, 'methodCalls' => $calls];
        $response = $this->send(fn () => $this->request($session->apiUrl)->asJson()->post($session->apiUrl, $body), 'a method call', $verifiable);
        $json = $this->json($response);

        $byId = [];
        $errors = [];
        foreach (is_array($json['methodResponses'] ?? null) ? $json['methodResponses'] : [] as $answer) {
            if (! is_array($answer) || ! is_string($answer[0] ?? null) || ! is_array($answer[1] ?? null) || ! is_string($answer[2] ?? null)) {
                throw new JmapProtocolError('malformed_method_response');
            }
            if ($answer[0] === 'error') {
                $errors[$answer[2]] ??= is_string($answer[1]['type'] ?? null) ? $answer[1]['type'] : 'unknown';

                continue;
            }
            // The first answer to a call is its own; onSuccessUpdateEmail adds an
            // implicit Email/set answer with the same call id (RFC 8621 §7.5).
            $byId[$answer[2]] ??= $answer[1];
        }

        // A method that failed may leave the calls after it without an answer of their own.
        if ($errors === []) {
            foreach ($calls as [, , $id]) {
                if (! isset($byId[$id])) {
                    throw new JmapProtocolError('missing_method_response');
                }
            }
        }

        return [$byId, $errors];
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

        $timeout = $this->timeout;
        if ($this->deadline !== null) {
            // Nothing is sent when less than a second is left: a request that cannot finish is worse than none.
            $left = $this->deadline - microtime(true);
            if ($left < 1.0) {
                throw new JmapConnectionFailed('the time allowed for one message');
            }
            $timeout = min($timeout, $left);
        }

        // The limits of this one request; send() asks them why it was stopped.
        $this->limits = new ResponseGuard;
        $request = $this->http->timeout($timeout)
            ->connectTimeout(min(self::CONNECT_TIMEOUT, $timeout))
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions($options ?? [])
            ->withOptions($this->limits->options());

        return $this->credentials->apply($request);
    }

    /** Why the limits of the running request stopped it, or null. */
    private function limitRefusal(): ?string
    {
        return $this->limits?->refusal();
    }

    /**
     * @param  callable(): Response  $request
     * @param  bool|null  $verifiable  null for a request that changes nothing. For the one that submits a message:
     *                                 a connection that fails, or a 5xx (it may come from a gateway in front of a
     *                                 server that did the work), leaves the outcome unknown; a 4xx does not.
     */
    private function send(callable $request, string $step, ?bool $verifiable = null): Response
    {
        $this->limits = null;
        try {
            $response = $request();
        } catch (Throwable $failed) {
            // Read through a method: the callable above set the property.
            $refusal = $this->limitRefusal();
            if ($refusal !== null) {
                // The server answered, so a message handed over may have been taken.
                throw $verifiable === null ? new ResponseRefused($refusal) : new SubmissionUnknown($verifiable, 'the submission');
            }
            if (! $failed instanceof ConnectionException) {
                throw $failed;
            }
            // A connection that never stood sent nothing: it is tried again like any other, whatever the request was.
            throw $verifiable === null || self::neverConnected($failed) ? new JmapConnectionFailed($step) : new SubmissionUnknown($verifiable, 'the submission');
        }

        if ($response->failed()) {
            throw $verifiable !== null && $response->status() >= 500
                ? new SubmissionUnknown($verifiable, 'the submission')
                : new JmapRequestFailed($response->status(), $step);
        }

        return $response;
    }

    /**
     * Whether the connection was refused before a byte of the request went out: the host did not resolve, nothing
     * listened, the TLS handshake failed (cURL errors 6, 7, 35, 51, 58, 60, 77). A timeout is not one of them: the
     * server may have read the request.
     */
    private static function neverConnected(ConnectionException $failed): bool
    {
        return preg_match('/cURL error (\d+)/', $failed->getMessage(), $found) === 1
            && in_array((int) $found[1], [6, 7, 35, 51, 58, 60, 77], true);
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
