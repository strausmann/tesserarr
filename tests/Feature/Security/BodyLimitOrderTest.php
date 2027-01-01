<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\IncomingRequest;
use App\Http\Middleware\AccessLog;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AddVersionHeader;
use App\Http\Middleware\LimitRequestAddress;
use App\Http\Middleware\LimitRequestBody;
use App\Http\Middleware\NormaliseInput;
use App\Http\Middleware\RejectInvalidUtf8;
use App\Http\Middleware\RequireConfirmation;
use App\Http\Throttle\AddressThrottle;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware\EnsureDeferredCallbacksRun;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\Support;

/*
 * Nothing reads or decodes a request body before its size is checked (ADR-0044).
 */

it('lets no middleware that reads the body run before the limit', function () {
    $global = app(Kernel::class)->getGlobalMiddleware();
    $limit = array_search(LimitRequestBody::class, $global, true);
    expect($limit)->toBeInt();

    // What may run before it reads headers, the address and the path only. A new entry is added here on purpose.
    $allowed = [
        AccessLog::class,
        AddSecurityHeaders::class,
        AddVersionHeader::class,
        ValidatePathEncoding::class,
        InvokeDeferredCallbacks::class,
        TrustHosts::class,
        TrustProxies::class,
        HandleCors::class,
        PreventRequestsDuringMaintenance::class,
        ValidatePostSize::class,
        EnsureDeferredCallbacksRun::class,
    ];
    expect(array_values(array_diff(array_slice($global, 0, $limit), $allowed)))->toBe([]);
    // The refusal carries the headers and is logged.
    foreach ([AccessLog::class, AddSecurityHeaders::class, AddVersionHeader::class] as $outer) {
        expect(array_search($outer, $global, true))->toBeLessThan($limit);
    }
    foreach ([NormaliseInput::class, RejectInvalidUtf8::class, LimitRequestAddress::class] as $later) {
        expect(array_search($later, $global, true))->toBeGreaterThan($limit);
    }
});

it('puts the sign-in, the throttle and the permission check of every route with a larger limit before the limit', function () {
    // Routes of the signed-in account's own data: there is no permission to check.
    $ownAccount = ['account.pgp-key'];
    $checked = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $own = LimitRequestBody::ownLimit($route);
        if ($own === null || $own[0] <= LimitRequestBody::DEFAULT_LIMIT) {
            continue;
        }
        $stack = array_map(fn ($m) => is_string($m) ? $m : '', app('router')->gatherRouteMiddleware($route));
        $first = function (string ...$classes) use ($stack): ?int {
            foreach ($stack as $position => $middleware) {
                foreach ($classes as $class) {
                    if ($middleware === $class || str_starts_with($middleware, $class.':')) {
                        return $position;
                    }
                }
            }

            return null;
        };
        $name = (string) $route->getName();
        $limit = $first(LimitRequestBody::class);
        $checks = [
            'sign-in' => $first(Authenticate::class),
            'throttle' => $first(AddressThrottle::class, ThrottleRequests::class),
            'permission' => $first(Authorize::class),
        ];
        if (in_array($name, $ownAccount, true)) {
            unset($checks['permission']);
        }
        foreach ($checks as $what => $position) {
            expect($position)->not->toBeNull("{$name} has no {$what} check")
                ->and($position)->toBeLessThan($limit, "{$name} decodes before the {$what} check");
        }
        // The confirmation admits a held body before it resolves the form request: it must come after the throttle.
        foreach ($stack as $position => $middleware) {
            if (str_starts_with($middleware, RequireConfirmation::class.':')) {
                expect($checks['throttle'])->toBeLessThan($position, "{$name} admits before the throttle");
            }
        }
        $checked++;
    }

    expect($checked)->toBe(count(Support\BODY_LIMIT_EXCEPTIONS));
});

it('uses the request class that holds large bodies back', function () {
    expect((string) file_get_contents(public_path('index.php')))->toContain('IncomingRequest::capture()');
});

it('keeps a large JSON body undecoded and empty until it is admitted', function () {
    $large = '{"pad":"'.str_repeat('a', 70_000).'"}';
    $request = IncomingRequest::createFromBase(SymfonyRequest::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $large));

    expect($request->isHeld())->toBeTrue()
        ->and($request->all())->toBe([])
        ->and($request->json('pad'))->toBeNull();

    $request->admit();
    expect($request->isHeld())->toBeFalse()
        ->and(strlen((string) $request->input('pad')))->toBe(70_000);

    $small = IncomingRequest::createFromBase(SymfonyRequest::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"a":"b"}'));
    expect($small->isHeld())->toBeFalse()->and($small->input('a'))->toBe('b');
});

it('admits and trims a large body on a route with its own limit, behind the sign-in', function () {
    Route::middleware(['token-api', 'limit.body:1048576'])->post('/api/v1/_probe/batch', fn (Request $request) => response()->json([
        'length' => strlen((string) $request->input('pad')), 'empty' => $request->input('none'),
    ]));
    $body = json_encode(['pad' => '  '.str_repeat('a', 70_000).'  ', 'none' => '']);

    $refused = asTheServerBuildsIt('POST', '/api/v1/_probe/batch', (string) $body);
    expect($refused->getStatusCode())->toBe(401)
        ->and(app('request')->isHeld())->toBeTrue();

    Sanctum::actingAs(User::factory()->create(), ['status.view']);
    $accepted = asTheServerBuildsIt('POST', '/api/v1/_probe/batch', (string) $body);
    expect($accepted->getStatusCode())->toBe(200)
        ->and(json_decode((string) $accepted->getContent(), true))->toBe(['length' => 70_000, 'empty' => null]);
});

it('answers a large body without decoding it wherever it is not allowed', function (string $uri, int $status) {
    $body = '['.str_repeat('[0],', 500_000).'0]';

    $response = asTheServerBuildsIt('POST', $uri, $body);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->headers->get('X-Tesserarr-Version'))->not->toBeNull()
        ->and($response->headers->get('Content-Security-Policy'))->not->toBeNull()
        ->and(app('request')->isHeld())->toBeTrue();
})->with([
    'a path without a route' => ['/nothing/here', 413],
    'a sign-in form' => ['/login', 413],
    'a route with a larger limit, over it' => ['/api/v1/app/media-shares/plex', 413],
]);

it('refuses a request address above 8 KiB and drops a long Referer', function () {
    Route::get('/_probe/address', fn (Request $request) => response()->json(['referer' => $request->headers->get('Referer')]));

    $this->getJson('/_probe/address?x='.str_repeat('a', 9_000))->assertStatus(414)->assertJson(['error' => 'uri_too_long']);
    $this->get('/_probe/address?x='.str_repeat('a', 7_000))->assertOk();
    $this->get('/_probe/address', ['Referer' => url('/').'?x='.str_repeat('a', 3_000)])->assertOk()->assertExactJson(['referer' => null]);
    $this->get('/_probe/address', ['Referer' => url('/account')])->assertExactJson(['referer' => url('/account')]);
});

it('takes a large account key past the confirmation that validates the form', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::PgpKey));
    // Not a key, and long enough to be held back: the answer has to be about the key, not about a missing field.
    $body = (string) json_encode(['pgp_public_key' => str_repeat('a', 70_000)]);

    $response = asTheServerBuildsIt('PUT', '/account/pgp-key', $body);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('65536');
});

it('does not read a body whose declared length is above the limit', function () {
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, '{"pad":"'.str_repeat('a', 70_000).'"}');
    rewind($stream);

    $request = IncomingRequest::createFromBase(SymfonyRequest::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '70010'], content: $stream));

    expect($request->isHeld())->toBeTrue()->and($request->all())->toBe([])->and(ftell($stream))->toBe(0);
});
