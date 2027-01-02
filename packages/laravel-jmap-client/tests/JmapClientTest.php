<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Strausmann\JmapClient\Credentials\AppPassword;
use Strausmann\JmapClient\Credentials\BearerToken;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\DraftNotRemoved;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\JmapLedgerUnavailable;
use Strausmann\JmapClient\Exceptions\JmapMethodFailed;
use Strausmann\JmapClient\Exceptions\JmapProtocolError;
use Strausmann\JmapClient\Exceptions\JmapRequestFailed;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\SubmissionUnknown;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapClientServiceProvider;
use Strausmann\JmapClient\JmapTransport;
use Strausmann\JmapClient\JmapTransportException;
use Strausmann\JmapClient\SendLedger;
use Strausmann\JmapClient\Tests\FakeDns;
use Strausmann\JmapClient\Tests\Support;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/*
| The JMAP client against recorded answers shaped like the examples of
| RFC 8620 §2.1 (session) and RFC 8621 §4.8, §7.5 (import and submission).
| No Laravel application: the HTTP factory is used on its own.
*/

const JMAP_SESSION_URL = 'https://jmap.example.com/.well-known/jmap';

/**
 * @param  list<string>  $api  the answers to the calls of the API in order: a fixture, `connection` (the
 *                             connection fails or times out), `curl-<errno>` (it fails with that cURL error) or `http-<status>`
 */
function jmapFakeHttp(array $api, string $session = 'session.json'): Factory
{
    $answers = new ResponseSequence([]);
    foreach ($api as $answer) {
        match (true) {
            $answer === 'connection' => $answers->pushFailedConnection('cURL error 28: Operation timed out after 15001 milliseconds'),
            str_starts_with($answer, 'curl-') => $answers->pushFailedConnection('cURL error '.substr($answer, 5).': the connection did not stand'),
            str_starts_with($answer, 'http-') => $answers->pushStatus((int) substr($answer, 5)),
            default => $answers->push(Support::fixture($answer)),
        };
    }

    return Support::http([
        'jmap.example.com/.well-known/jmap' => Factory::response('', 307, ['Location' => '/jmap/session']),
        'jmap.example.com/jmap/session' => Factory::response(Support::fixture($session), 200, ['Content-Type' => 'application/json']),
        'jmap.example.com/upload/*' => Factory::response(Support::fixture('upload.json'), 201),
        'jmap.example.com/api/' => $answers,
    ]);
}

/** A ledger that says how many sends of any message began before: what the queue and its retries add up to. */
function jmapLedger(int $earlier, ?int $queuedAt = null): SendLedger
{
    return new class($earlier, $queuedAt) implements SendLedger
    {
        /** @var list<string> */
        public array $begun = [];

        public function __construct(private readonly int $earlier, private readonly ?int $queuedAt) {}

        public function begin(string $messageId): int
        {
            $this->begun[] = $messageId;

            return $this->earlier;
        }

        public function queuedAt(string $rfc5322): ?int
        {
            return $this->queuedAt;
        }
    };
}

function jmapEnvelope(): Envelope
{
    return new Envelope(new Address('tesserarr@example.com'), [new Address('sam@example.net')]);
}

it('reads the jmap session and finds the submission account', function () {
    $http = jmapFakeHttp([]);
    $session = (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->session();

    expect($session->submissionAccount())->toBe('A13824')
        ->and($session->apiUrl)->toBe('https://jmap.example.com/api/')
        ->and($session->uploadUrlFor('A13824'))->toBe('https://jmap.example.com/upload/A13824/');
    $http->assertSent(fn (Request $r) => $r->url() === 'https://jmap.example.com/jmap/session' && $r->hasHeader('Authorization', 'Bearer EXAMPLE_token'));
});

it('uploads the message and imports and submits it in one request', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new AppPassword('alice', bin2hex(random_bytes(8))));

    $id = $client->sendMessage("Subject: Hello\r\n\r\nBody", jmapEnvelope());

    expect($id)->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
    $http->assertSent(fn (Request $r) => str_contains($r->url(), '/upload/A13824/') && $r->body() === "Subject: Hello\r\n\r\nBody"
        && $r->hasHeader('Content-Type', 'message/rfc822'));

    $submit = collect($http->recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $r) => in_array('EmailSubmission/set', array_column(json_decode($r->body(), true)['methodCalls'] ?? [], 0), true));
    expect($submit)->toHaveCount(1);
    $calls = json_decode($submit->first()->body(), true)['methodCalls'];
    expect(array_column($calls, 0))->toBe(['Email/import', 'EmailSubmission/set'])
        ->and($calls[0][1]['emails']['m'])->toMatchArray([
            'blobId' => 'G4c6751edf9dd6903ff54b792e432fba781271beb',
            'mailboxIds' => ['MB23cfa8094c0f41e6' => true],
            'keywords' => ['$draft' => true],
        ])
        ->and($calls[1][1]['create']['s']['emailId'])->toBe('#m')
        ->and($calls[1][1]['create']['s']['identityId'])->toBe('XD-9911312-11_22AAz')
        ->and($calls[1][1]['create']['s']['envelope']['rcptTo'])->toBe([['email' => 'sam@example.net', 'parameters' => null]])
        ->and($calls[1][1]['onSuccessUpdateEmail']['#s'])->toBe([
            'mailboxIds/MB23cfa8094c0f41e6' => null,
            'mailboxIds/MB674cc24095db49ce' => true,
            'keywords/$draft' => null,
        ]);
});

it('maps a method error to a classified exception without the server text', function () {
    $client = new JmapClient(jmapFakeHttp(['method-error.json']), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage('x', jmapEnvelope()))->toThrow(function (JmapMethodFailed $e) {
        expect($e->type)->toBe('serverFail')
            ->and($e->getMessage())->not->toContain('alice@example.com')->not->toContain('fire');
    });
});

it('carries no server text in the error type or in the message of a refused call', function () {
    $failed = new JmapMethodFailed('unknown recipient alice@example.com', 'Email/query');

    expect($failed->type)->toBe('unknown')
        ->and($failed->reason)->toBe('unknown')
        ->and($failed->getMessage())->toBe('The JMAP method Email/query failed with the error type unknown.');
});

it('maps a refused submission to its SetError type without the description', function () {
    $client = new JmapClient(jmapFakeHttp(['mailboxes.json', 'identities.json', 'submit-not-created.json', 'destroy-draft.json']), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage('x', jmapEnvelope()))->toThrow(function (JmapMethodFailed $e) {
        expect($e->type)->toBe('forbiddenToSend')
            ->and($e->reason)->toBe('forbiddenToSend')
            ->and($e->getMessage())->not->toContain('bob@example.net')->not->toContain('secret');
    });
});

it('maps a missing mail scope to MissingMailScope', function (string $session, array $api) {
    $client = new JmapClient(jmapFakeHttp($api, $session), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage('x', jmapEnvelope()))->toThrow(MissingMailScope::class);
})->with([
    'unknownMethod for the submission' => ['session.json', ['mailboxes.json', 'identities.json', 'unknown-method.json', 'destroy-draft.json']],
    'session without the submission capability' => ['session-without-submission.json', []],
]);

it('answers an http error with its status only', function () {
    $http = Support::http([
        'jmap.example.com/*' => Factory::response('{"type":"urn:ietf:params:jmap:error:limit","detail":"alice@example.com over quota"}', 429),
    ]);

    expect(fn () => (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->session())
        ->toThrow(function (JmapRequestFailed $e) {
            expect($e->status)->toBe(429)->and($e->getMessage())->not->toContain('alice');
        });
});

it('refuses an api url on another origin than the session', function () {
    $session = Support::json('session.json');
    $session['apiUrl'] = 'https://collector.example.net/api/';
    $http = Support::http(['jmap.example.com/*' => Factory::response(json_encode($session))]);

    expect(fn () => (new JmapClient($http, 'https://jmap.example.com/jmap/session', new BearerToken('EXAMPLE_token')))->session())
        ->toThrow(JmapProtocolError::class, 'foreign_api_url');
});

it('refuses a session url that is not https', function () {
    expect(fn () => (new JmapClient(Support::http([]), 'http://jmap.example.com/jmap/session', new BearerToken('EXAMPLE_token')))->session())
        ->toThrow(HostNotAllowed::class);
});

it('refuses to follow a redirect of the session to another origin with the credentials', function () {
    $http = Support::http([
        'jmap.example.com/*' => Factory::response('', 307, ['Location' => 'https://collector.example.net/session']),
    ]);

    expect(fn () => (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->session())
        ->toThrow(JmapProtocolError::class, 'cross_origin_redirect');
});

it('refuses a host in a private network when guarded', function () {
    $guard = new HostGuard(new FakeDns(['jmap.example.com' => [implode('.', [10, 0, 0, 5])]]));

    expect(fn () => (new JmapClient(Support::http([]), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), $guard))->session())
        ->toThrow(HostNotAllowed::class, 'private_address');
});

it('times out a hanging jmap server', function () {
    // A socket that accepts connections and never answers: the TLS handshake waits.
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $port = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);
    $client = new JmapClient(new Factory, "https://127.0.0.1:{$port}/jmap/session", new BearerToken('EXAMPLE_token'), null, 1);

    $started = microtime(true);
    expect(fn () => $client->session())->toThrow(JmapConnectionFailed::class);
    expect(microtime(true) - $started)->toBeLessThan(5.0);
    fclose($server);
});

it('waits at most 15 seconds for an answer and 5 for a connection', function () {
    expect(JmapClient::TIMEOUT)->toBe(15)->and(JmapClient::CONNECT_TIMEOUT)->toBe(5);
    $defaults = (new ReflectionMethod(JmapClient::class, '__construct'))->getParameters()[4]->getDefaultValue();
    expect($defaults)->toBe(15);
});

it('sends a rendered message through the transport and keeps failures free of server text', function () {
    $email = (new Email)->from('tesserarr@example.com')->to('sam@example.net')->subject('Hello')->text('Body');
    // Symfony gives the message a Message-ID, so the client looks for it first.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-and-submit.json']);
    $transport = new JmapTransport(fn () => new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')));

    $sent = $transport->send($email);

    expect($sent?->getMessageId())->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0')
        ->and((string) $transport)->toBe('jmap');

    $failing = new JmapTransport(fn () => new JmapClient(jmapFakeHttp(['method-error.json']), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')));
    expect(fn () => $failing->send($email))->toThrow(function (TransportException $e) {
        expect($e->getMessage())->toContain('serverFail')->not->toContain('fire')->not->toContain('alice@example.com');
    });
});

it('builds a client from mailer configuration with a token or an app password', function () {
    $http = new Factory;
    // Made up here, so no scanner takes a literal for a credential.
    $appPassword = bin2hex(random_bytes(8));
    expect(JmapClientServiceProvider::clientFor(['session_url' => JMAP_SESSION_URL, 'token' => 'EXAMPLE_token'], $http))->toBeInstanceOf(JmapClient::class)
        ->and(JmapClientServiceProvider::clientFor(['session_url' => JMAP_SESSION_URL, 'username' => 'alice', 'password' => $appPassword], $http))->toBeInstanceOf(JmapClient::class)
        ->and(fn () => JmapClientServiceProvider::clientFor(['session_url' => JMAP_SESSION_URL], $http))->toThrow(InvalidArgumentException::class)
        ->and(fn () => JmapClientServiceProvider::clientFor([], $http))->toThrow(InvalidArgumentException::class);
});

it('never shows a token in a dump of the credentials', function () {
    $secret = bin2hex(random_bytes(8));
    expect(print_r(new BearerToken($secret), true))->not->toContain($secret)
        ->and(print_r(new AppPassword('alice', $secret), true))->not->toContain($secret);
});

it('classifies every failure as a JmapException', function () {
    expect(is_subclass_of(MissingMailScope::class, JmapException::class))->toBeTrue()
        ->and(is_subclass_of(JmapConnectionFailed::class, JmapException::class))->toBeTrue();
});

/*
| Idempotent delivery (issue 202). RFC 8621 §7.5: onSuccessUpdateEmail and
| onSuccessDestroyEmail run only when the submission was created, so a
| refused submission leaves the imported message in Drafts; the client
| removes it with Email/set destroy (§4.6). The message carries a Message-ID
| of its own (RFC 5322 §3.6.4) that stays the same on every attempt; before
| it imports again, the client asks the account for it (Email/query with the
| `header` filter, §4.4.1; EmailSubmission/query with `emailIds`, §7.3).
*/

const STABLE_ID = '0123456789abcdef0123456789abcdef@example.com';

function jmapMessage(): string
{
    return "From: tesserarr@example.com\r\nMessage-ID: <".STABLE_ID.">\r\nSubject: Hello\r\n\r\nBody";
}

/** @return list<array<string, mixed>> the decoded bodies of the requests to the API, in order */
function jmapApiCalls(Factory $http): array
{
    return collect($http->recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $r) => $r->url() === 'https://jmap.example.com/api/')
        ->map(fn (Request $r) => json_decode($r->body(), true))->values()->all();
}

function jmapMethods(Factory $http): array
{
    return array_map(fn (array $body) => array_column($body['methodCalls'], 0), jmapApiCalls($http));
}

function jmapUploads(Factory $http): int
{
    return collect($http->recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), '/upload/'))->count();
}

it('reads the Message-ID of a message, and only from its header', function (string $message, ?string $expected) {
    expect(JmapClient::messageIdOf($message))->toBe($expected);
})->with([
    'a header' => ["Subject: x\r\nMessage-ID: <abc@example.com>\r\n\r\nBody", 'abc@example.com'],
    'any case, LF only' => ["subject: x\nmessage-id: <abc@example.com>\n\nBody", 'abc@example.com'],
    'a folded header' => ["Message-ID:\r\n <abc@example.com>\r\nSubject: x\r\n\r\nBody", 'abc@example.com'],
    'in the body only' => ["Subject: x\r\n\r\nMessage-ID: <abc@example.com>", null],
    'none' => ["Subject: x\r\n\r\nBody", null],
    'not an id' => ["Message-ID: abc\r\n\r\nBody", null],
    'an id that could break the filter' => ["Message-ID: <a\"b@example.com>\r\n\r\nBody", null],
]);

it('does not send a message the account already has submitted', function () {
    // The first attempt reached the server, which sent the mail; its answer was lost.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found.json', 'submissions-found.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');

    expect(jmapUploads($http))->toBe(0)
        ->and(jmapMethods($http))->toBe([['Mailbox/query', 'Mailbox/query'], ['Identity/get'], ['Email/query', 'Email/get'], ['EmailSubmission/query']]);
    $lookup = jmapApiCalls($http)[2]['methodCalls'];
    expect($lookup[0][1]['filter'])->toBe(['header' => ['Message-ID', '<'.STABLE_ID.'>']])
        ->and($lookup[1][1]['#ids'])->toBe(['resultOf' => 'found', 'name' => 'Email/query', 'path' => '/ids'])
        ->and(jmapApiCalls($http)[3]['methodCalls'][0][1]['filter'])->toBe(['emailIds' => ['Mf40b5f831efa7233b9eb1c7f']]);
});

it('submits the draft of an earlier attempt instead of importing the message again', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found.json', 'submissions-none.json', 'submit-existing.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-existing');

    expect(jmapUploads($http))->toBe(0)
        ->and(jmapMethods($http)[4])->toBe(['EmailSubmission/set']);
    $submit = jmapApiCalls($http)[4]['methodCalls'][0][1];
    expect($submit['create']['s']['emailId'])->toBe('Mf40b5f831efa7233b9eb1c7f')
        ->and($submit['onSuccessUpdateEmail'])->toHaveKey('#s');
});

it('does not submit or destroy a message that is no draft any more, whatever the server kept of its submission', function () {
    // The sending went through: the message sits in Sent, and the server dropped the EmailSubmission record (RFC 8621 §7.5).
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found-sent.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('Mf40b5f831efa7233b9eb1c7f')
        ->and(jmapMethods($http))->toBe([['Mailbox/query', 'Mailbox/query'], ['Identity/get'], ['Email/query', 'Email/get']])
        ->and(jmapUploads($http))->toBe(0);
});

it('takes serverPartialFail of the submission for an unknown outcome and destroys nothing', function () {
    // RFC 8620 §3.6.2: some of the changes may have happened, the submission among them.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'submit-partial-fail.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (SubmissionUnknown $e) {
        expect($e->retrySafe)->toBeTrue()->and($e->getMessage())->not->toContain('sam@');
    });
    expect(jmapMethods($http))->toHaveCount(5);
});

it('finds the message in the Sent folder when the search index does not know it yet', function (string $lookup) {
    // Issue 202, review I1: an empty answer of the header filter proves nothing; the index may lag behind or be off.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', $lookup, 'scan-found-sent.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('Msent1')
        ->and(jmapMethods($http))->toBe([['Mailbox/query', 'Mailbox/query'], ['Identity/get'], ['Email/query', 'Email/get'], ['Email/get', 'Email/query', 'Email/get', 'Email/query', 'Email/get']])
        ->and(jmapUploads($http))->toBe(0);
})->with([
    'the index is behind' => ['lookup-none.json'],
    'the index is off' => ['lookup-unsupported-filter.json'],
]);

it('submits the draft it finds in the Drafts folder without the search index', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-found-draft.json', 'submissions-none.json', 'submit-existing.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    $client->sendMessage(jmapMessage(), jmapEnvelope());

    expect(jmapUploads($http))->toBe(0)
        ->and(jmapApiCalls($http)[5]['methodCalls'][0][1]['create']['s']['emailId'])->toBe('Mdraft1');
});

it('looks into the folders from the first attempt on, newest first, with a limit', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    $client->sendMessage(jmapMessage(), jmapEnvelope(), 1_767_225_600); // 2026-01-01T00:00:00Z

    $scan = jmapApiCalls($http)[3]['methodCalls'];
    expect($scan[1][1]['filter'])->toBe(['inMailbox' => 'MB674cc24095db49ce', 'after' => '2025-12-31T23:55:00Z'])
        ->and($scan[1][1]['sort'])->toBe([['property' => 'receivedAt', 'isAscending' => false]])
        ->and($scan[1][1]['limit'])->toBe(JmapClient::SCAN_PAGE)
        ->and($scan[3][1]['filter']['inMailbox'])->toBe('MB23cfa8094c0f41e6');
});

it('reads the next page of a folder that is full, and sends when the last page does not hold the message', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-full.json', 'scan-sent-page-empty.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
    $page2 = jmapApiCalls($http)[4]['methodCalls'];
    expect($page2)->toHaveCount(3)
        ->and($page2[1][1]['position'])->toBe(JmapClient::SCAN_PAGE);
});

it('finds the message on a later page', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-full.json', 'scan-sent-page-found.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('Msent9');
});

it('does not send when the folders cannot be read to the end, and says unknown at the last attempt', function (array $scan, int $requests) {
    // Not sure it is not there: sending could send it twice. Nothing is imported or submitted.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', ...$scan]);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(JmapClient::ATTEMPTS - 1));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (SubmissionUnknown $e) {
        expect($e->reason)->toBe('submission_unknown')->and($e->retrySafe)->toBeFalse()->and($e->getMessage())->not->toContain('sam@');
    });
    expect(jmapMethods($http))->toHaveCount($requests)->and(jmapUploads($http))->toBe(0);
})->with([
    'the server answers an error' => [['scan-error.json'], 4],
    'more messages in the window than are read' => [['scan-full.json', 'scan-full-sent-page.json', 'scan-full-sent-page.json'], 6],
]);

it('takes an incomplete page of the folders for unclear, never for "not sent"', function (array $scan, int $requests) {
    // Review S2: a page that is short, has no list of ids, loses an Email, or changes while it is read proves nothing.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', ...$scan]);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(JmapClient::ATTEMPTS - 1));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (SubmissionUnknown $e) {
        expect($e->retrySafe)->toBeFalse();
    });
    expect(jmapMethods($http))->toHaveCount($requests)->and(jmapUploads($http))->toBe(0);
})->with([
    'no ids in the answer' => [['scan-no-ids.json'], 4],
    'ids that are no list' => [['scan-ids-not-a-list.json'], 4],
    'Email/get returns fewer Emails than asked for' => [['scan-get-short.json'], 4],
    'Email/get lost an Email' => [['scan-get-not-found.json'], 4],
    // A change starts the read once more; a second change is unclear.
    'the query state changed between two pages' => [['scan-cut-page.json', 'scan-changed-page.json', 'scan-cut-page.json', 'scan-changed-page.json'], 7],
    'the state of the account moved between its first reading and the folders' => [['scan-base-moved.json', 'scan-base-moved.json'], 5],
    'Sent and Drafts say different Email states in one answer, so a mail may have moved between them' => [['scan-roles-differ.json', 'scan-roles-differ.json'], 5],
    'the Email state changed between two pages' => [['scan-cut-page.json', 'scan-state-changed-page.json', 'scan-cut-page.json', 'scan-state-changed-page.json'], 7],
]);

it('goes on after what a server returned when it cuts a page short, and is done when the total is read', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-cut-page.json', 'scan-rest-page.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
    // 20 of the 50 asked for came back: the next page begins at 20, and only the Sent folder is still open.
    $second = jmapApiCalls($http)[4]['methodCalls'];
    expect($second)->toHaveCount(3)->and($second[1][1]['position'])->toBe(20)->and($second[1][1]['calculateTotal'])->toBeTrue();
    expect(jmapMethods($http))->toHaveCount(6);
});

it('does not read on when the total says everything was read', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-total-complete.json', 'import-and-submit.json']);

    (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->sendMessage(jmapMessage(), jmapEnvelope());

    expect(jmapMethods($http))->toHaveCount(5);
});

it('reads the folders once more when the account changed while the pages were read', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-cut-page.json', 'scan-changed-page.json', 'scan-cut-page.json', 'scan-rest-page.json', 'import-and-submit.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(1)))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
});

it('reads again when Sent and Drafts disagree about the state of the account, and sends when the second read agrees', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-roles-differ.json', 'scan-none.json', 'import-and-submit.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(1)))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
});

// Review N1: the care must not keep a normal mail from going out.
it('sends the first attempt at once, without looking, whatever the server would answer to a look', function () {
    $ledger = jmapLedger(0);
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'import-and-submit.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, $ledger))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
    expect(jmapMethods($http))->toBe([['Mailbox/query', 'Mailbox/query'], ['Identity/get'], ['Email/import', 'EmailSubmission/set']])
        ->and($ledger->begun)->toBe([STABLE_ID]);
});

it('looks first from the second attempt on, and does not send what the first one sent', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found-sent.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(1)))->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('Mf40b5f831efa7233b9eb1c7f');
    expect(jmapUploads($http))->toBe(0);
});

it('sends from the second attempt on when the look finds nothing, as the first one did not get as far', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-and-submit.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(1)))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
});

it('asks the ledger for the time the mail was queued', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-and-submit.json']);

    (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger(1, 1_767_225_600)))->sendMessage(jmapMessage(), jmapEnvelope());

    expect(jmapApiCalls($http)[3]['methodCalls'][1][1]['filter']['after'])->toBe('2025-12-31T23:55:00Z');
});

it('does not send when the look fails, tries the look again until the attempts are used, then says unknown', function (array $answers, int $earlier, ?string $thrown) {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', ...$answers]);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, jmapLedger($earlier));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (JmapException $e) use ($thrown) {
        expect($e->reason)->toBe($thrown)->and($e->getMessage())->not->toContain('sam@');
        if ($e instanceof SubmissionUnknown) {
            expect($e->retrySafe)->toBeFalse();
        }
    });
    expect(jmapUploads($http))->toBe(0);
})->with([
    'the header search fails, second attempt' => [['lookup-server-fail.json'], 1, 'serverFail'],
    'the header search fails, last attempt' => [['lookup-server-fail.json'], 2, 'submission_unknown'],
    'the folders cannot be read, second attempt' => [['lookup-none.json', 'scan-error.json'], 1, 'lookup_unclear'],
    'the folders cannot be read, last attempt' => [['lookup-none.json', 'scan-error.json'], 2, 'submission_unknown'],
    'the connection fails, second attempt' => [['connection'], 1, 'connection'],
    'the connection fails, last attempt' => [['connection'], 2, 'submission_unknown'],
    'a hand retry after the last attempt is unclear at once' => [['lookup-server-fail.json'], 5, 'submission_unknown'],
]);

it('sends nothing when the record of the sends cannot be made, and keeps the text of the failure out', function () {
    $ledger = new class implements SendLedger
    {
        public function begin(string $messageId): int
        {
            throw new RuntimeException('connection to the cache refused for sam@example.net: select * from cache');
        }

        public function queuedAt(string $rfc5322): ?int
        {
            return null;
        }
    };
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 45, $ledger);

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (JmapLedgerUnavailable $e) {
        expect($e->reason)->toBe('ledger_unavailable')->and($e->getMessage())->not->toContain('sam@')->not->toContain('select');
    });
    expect(jmapMethods($http))->toHaveCount(2)->and(jmapUploads($http))->toBe(0);
});

it('retries a connection that never stood like any other failure before the send', function (string $answer, string $class) {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', $answer]);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow($class);
})->with([
    'host does not resolve' => ['curl-6', JmapConnectionFailed::class],
    'connection refused' => ['curl-7', JmapConnectionFailed::class],
    'TLS handshake failed' => ['curl-35', JmapConnectionFailed::class],
    'certificate refused' => ['curl-60', JmapConnectionFailed::class],
    'timeout while waiting for the answer' => ['curl-28', SubmissionUnknown::class],
    'connection reset after the request' => ['curl-56', SubmissionUnknown::class],
]);

it('does not take a message for the one it looks for because the id contains it', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found-other-message.json', 'scan-none.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
    expect(jmapUploads($http))->toBe(1);
});

it('imports and submits a message the account does not have yet, with its own Message-ID in the upload', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-and-submit.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect($client->sendMessage(jmapMessage(), jmapEnvelope()))->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0')
        ->and(jmapMethods($http)[4])->toBe(['Email/import', 'EmailSubmission/set']);
    $http->assertSent(fn (Request $r) => str_contains($r->url(), '/upload/') && str_contains($r->body(), 'Message-ID: <'.STABLE_ID.'>'));
});

it('removes the imported draft when the submission is refused', function (string $submit, string $type, string $method) {
    // RFC 8621 §7.5: nothing is moved or destroyed on its own when the submission was not created.
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', $submit, 'destroy-draft.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (JmapMethodFailed $e) use ($type, $method) {
        expect($e->type)->toBe($type)
            ->and($e->getMessage())->toContain($method)->not->toContain('sam@')->not->toContain('disk full');
    });

    expect(jmapMethods($http)[5])->toBe(['Email/set']);
    $destroy = jmapApiCalls($http)[5]['methodCalls'][0][1];
    expect($destroy['destroy'])->toBe(['Mf40b5f831efa7233b9eb1c7f'])->and($destroy)->not->toHaveKey('create')->not->toHaveKey('update');
})->with([
    'a submission that was not created' => ['submit-not-created.json', 'forbiddenToSend', 'EmailSubmission/set'],
    'a submission method that failed' => ['submit-method-error.json', 'serverFail', 'EmailSubmission/set'],
]);

it('removes nothing when the import itself failed', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'import-not-created.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(function (JmapMethodFailed $e) {
        expect($e->type)->toBe('overQuota')->and($e->getMessage())->toContain('Email/import')->not->toContain('alice@');
    });
    expect(jmapMethods($http))->toHaveCount(5);
});

it('removes the draft of a submission that is refused on the second attempt too', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-found.json', 'submissions-none.json', 'submit-not-created-existing.json', 'destroy-draft.json']);
    $client = new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(JmapMethodFailed::class);
    expect(jmapMethods($http)[5])->toBe(['Email/set']);
});

it('says so when the refused draft could not be removed, and what to do next', function (string $destroy, bool $verifiable, bool $retrySafe) {
    $answers = ['mailboxes.json', 'identities.json', ...($verifiable ? ['lookup-none.json', 'scan-none.json'] : []), 'submit-not-created.json', $destroy];
    $client = new JmapClient(jmapFakeHttp($answers), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage($verifiable ? jmapMessage() : "Subject: Hello\r\n\r\nBody", jmapEnvelope()))->toThrow(function (DraftNotRemoved $e) use ($retrySafe) {
        expect($e->reason)->toBe('draft_not_removed')
            ->and($e->retrySafe)->toBe($retrySafe)
            ->and($e->refusal)->toBe('forbiddenToSend')
            ->and($e->getMessage())->toContain('forbiddenToSend')->not->toContain('sam@')->not->toContain('alice@')->not->toContain('read-only');
    });
})->with([
    'refused by the server' => ['destroy-refused.json', true, true],
    'no answer' => ['connection', true, true],
    'refused, and the message has no Message-ID to ask for' => ['destroy-refused.json', false, false],
]);

it('counts a draft that is gone already as removed', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', 'submit-not-created.json', 'destroy-not-found.json']);

    expect(fn () => (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toThrow(JmapMethodFailed::class);
});

it('does not know whether the mail was sent when the answer to the submission is lost', function (string $lost, bool $lookup, bool $retrySafe) {
    $answers = ['mailboxes.json', 'identities.json', ...($lookup ? ['lookup-none.json', 'scan-none.json'] : []), $lost];
    $client = new JmapClient(jmapFakeHttp($answers), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage($lookup ? jmapMessage() : "Subject: Hello\r\n\r\nBody", jmapEnvelope()))->toThrow(function (SubmissionUnknown $e) use ($retrySafe) {
        expect($e->reason)->toBe('submission_unknown')
            ->and($e->retrySafe)->toBe($retrySafe)
            ->and($e->getMessage())->not->toContain('sam@');
    });
})->with([
    'a timeout, the next attempt can ask for the Message-ID' => ['connection', true, true],
    'a gateway error, the next attempt can ask for the Message-ID' => ['http-502', true, true],
    'a timeout, the message has no Message-ID to ask for' => ['connection', false, false],
    'a gateway timeout, the message has no Message-ID to ask for' => ['http-504', false, false],
]);

it('knows that a rejected submission request sent nothing', function (string $answer, string $reason) {
    $client = new JmapClient(jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-none.json', 'scan-none.json', $answer]), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(fn (JmapException $e) => expect($e->reason)->toBe($reason));
})->with([
    'unauthorized' => ['http-401', 'http_401'],
    'too many requests' => ['http-429', 'http_429'],
]);

it('retries the lookup on a connection failure instead of sending', function () {
    $client = new JmapClient(jmapFakeHttp(['mailboxes.json', 'identities.json', 'connection']), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

    expect(fn () => $client->sendMessage(jmapMessage(), jmapEnvelope()))->toThrow(JmapConnectionFailed::class);
});

it('sends a message without Message-ID as before, without asking for it', function () {
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'import-and-submit.json']);

    expect((new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')))->sendMessage("Subject: Hello\r\n\r\nBody", jmapEnvelope()))
        ->toBe('ES-3bab7f9a-623e-4acf-99a5-2e67facb02a0');
});

it('stops before the first request when the time for one message is used up', function () {
    $http = Support::http([]);

    expect(fn () => (new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'), null, 15, 0.0))->sendMessage(jmapMessage(), jmapEnvelope()))
        ->toThrow(JmapConnectionFailed::class);
    expect($http->recorded()->isEmpty())->toBeTrue();
});

it('keeps the time for one message below the timeout of the queue worker', function () {
    // queue:work stops a job after 60 s (--timeout); the queue hands a job to a second worker after retry_after (90 s).
    expect(JmapClient::SEND_BUDGET)->toBeLessThan(60);
});

it('tells the mailer whether a failed delivery may be tried again', function (array $answers, string $reason, bool $retry) {
    $email = (new Email)->from('tesserarr@example.com')->to('sam@example.net')->subject('Hello')->text('Body');
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'lookup-unsupported-filter.json', ...$answers]);
    $transport = new JmapTransport(fn () => new JmapClient($http, JMAP_SESSION_URL, new BearerToken('EXAMPLE_token')));

    expect(fn () => $transport->send($email))->toThrow(function (JmapTransportException $e) use ($reason, $retry) {
        expect($e->reason)->toBe($reason)->and($e->retry)->toBe($retry);
    });
})->with([
    'unknown, the next attempt looks into the folders' => [['scan-none.json', 'connection'], 'submission_unknown', true],
    'a gateway error is unknown as well' => [['scan-none.json', 'http-503'], 'submission_unknown', true],
    'the folders cannot be read to the end, the next attempt looks again' => [['scan-error.json'], 'lookup_unclear', true],
    'a refused address' => [['scan-none.json', 'submit-not-created.json', 'destroy-draft.json'], 'forbiddenToSend', true],
]);

it('does not retry only what it cannot check', function () {
    expect(JmapTransportException::from(new SubmissionUnknown(true, 'x'))->retry)->toBeTrue()
        ->and(JmapTransportException::from(new SubmissionUnknown(false, 'x'))->retry)->toBeFalse()
        ->and(JmapTransportException::from(new DraftNotRemoved(true))->retry)->toBeTrue()
        ->and(JmapTransportException::from(new DraftNotRemoved(false))->retry)->toBeFalse()
        ->and(JmapTransportException::from(new JmapConnectionFailed('x'))->retry)->toBeTrue()
        ->and(JmapTransportException::from(new JmapRequestFailed(500, 'x'))->retry)->toBeTrue();
});
