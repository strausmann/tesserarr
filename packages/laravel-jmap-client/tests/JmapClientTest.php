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
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\JmapException;
use Strausmann\JmapClient\Exceptions\JmapMethodFailed;
use Strausmann\JmapClient\Exceptions\JmapProtocolError;
use Strausmann\JmapClient\Exceptions\JmapRequestFailed;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapClientServiceProvider;
use Strausmann\JmapClient\JmapTransport;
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

function jmapFakeHttp(array $api, string $session = 'session.json'): Factory
{
    return Support::http([
        'jmap.example.com/.well-known/jmap' => Factory::response('', 307, ['Location' => '/jmap/session']),
        'jmap.example.com/jmap/session' => Factory::response(Support::fixture($session), 200, ['Content-Type' => 'application/json']),
        'jmap.example.com/upload/*' => Factory::response(Support::fixture('upload.json'), 201),
        'jmap.example.com/api/' => new ResponseSequence(array_map(fn (string $f) => Factory::response(Support::fixture($f)), $api)),
    ]);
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

it('maps a refused submission to its SetError type without the description', function () {
    $client = new JmapClient(jmapFakeHttp(['mailboxes.json', 'identities.json', 'submit-not-created.json']), JMAP_SESSION_URL, new BearerToken('EXAMPLE_token'));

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
    'unknownMethod for the submission' => ['session.json', ['mailboxes.json', 'identities.json', 'unknown-method.json']],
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
    $http = jmapFakeHttp(['mailboxes.json', 'identities.json', 'import-and-submit.json']);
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
