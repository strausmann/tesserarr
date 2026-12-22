<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\MediaShares\MediaShare;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Setup\ReturnPath;
use App\Setup\SetupState;
use App\Setup\SetupStep;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The setup card on the start page and the wizard behind it (task 22a,
| Setup.dc.html, Dashboard.dc.html): who sees them, where the wizard resumes,
| what skipping does and where a page of the setup sends the browser back to.
| The state itself is tested in SetupChecklistTest.
*/

/** The `setup` prop of the start page for $user. */
function cardOf(User $user): mixed
{
    return test()->actingAs($user)->get('/dashboard')->assertOk()->viewData('page')['props']['setup'];
}

it('hides the card for actors without settings.manage', function () {
    // An administrator of other things: the start page is theirs, the setup is not.
    $viewer = accountWithCustomRole(Permission::UsersView);
    $operator = User::factory()->operator()->create();

    expect(cardOf($operator))->not->toBeNull()
        ->and(cardOf($viewer))->toBeNull();

    $this->actingAs($viewer)->get('/first-run')->assertForbidden();
    $this->actingAs($viewer)->post('/first-run/steps/mail/skip')->assertForbidden();
    $this->actingAs($viewer)->put('/first-run/card')->assertForbidden();
});

it('shows the card with the progress and the next step while a required step is open', function () {
    $operator = withSecondFactor(User::factory()->operator()->create());
    testedConnection(ConnectionKind::Plex);

    $this->actingAs($operator)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        // Seven steps apply (the satellite one does not); the second factor and Plex are done.
        ->where('setup.done', 2)
        ->where('setup.total', 7)
        ->where('setup.next', 'mail')
        ->where('setup.href', '/first-run'));
});

it('counts a skipped optional step as handled and leads to the next one', function () {
    $operator = withSecondFactor(User::factory()->operator()->create());
    app(SetupState::class)->skip(SetupStep::Mail, Actor::user($operator));

    $this->actingAs($operator)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('setup.done', 2)
        ->where('setup.next', 'plex'));
});

it('hides the card once all required steps are done', function () {
    $operator = User::factory()->operator()->create();
    expect(cardOf($operator))->not->toBeNull();

    completeFirstRun($operator);

    // Mail and Plex are optional and still open: the card is gone all the same.
    expect(setupStates($operator)['mail'])->toBe('open')
        ->and(cardOf($operator))->toBeNull();

    // A required step that is open again brings it back.
    Connection::query()->where('kind', 'syncthing')->update(['last_status' => json_encode(probeAnswer('unreachable'))]);
    expect(cardOf($operator))->not->toBeNull();
});

it('hides the card for good when the operator hides it, and shows it again on request', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->put('/first-run/card')->assertRedirect();
    expect(cardOf($operator))->toBeNull();
    // The wizard stays reachable; it says the card is hidden.
    $this->actingAs($operator)->get('/first-run')->assertOk()->assertInertia(fn (Assert $page) => $page->where('dismissed', true));

    $this->actingAs($operator)->delete('/first-run/card')->assertRedirect();
    expect(cardOf($operator))->not->toBeNull();

    expect(AuditEntry::query()->whereIn('action', [AuditAction::SetupDismissed->value, AuditAction::SetupRestored->value])->orderBy('id')->pluck('action')->map(fn ($a) => $a instanceof BackedEnum ? $a->value : $a)->all())
        ->toBe(['setup.dismiss', 'setup.restore']);
});

it('resumes the wizard at the first open step', function () {
    $operator = User::factory()->operator()->create();
    $current = fn () => test()->actingAs($operator)->get('/first-run')->assertOk()->viewData('page')['props']['current'];

    expect($current())->toBe('second_factor');

    withSecondFactor($operator);
    expect($current())->toBe('mail');

    // Skipped, the optional step is out of the way; the one after it is next.
    $this->actingAs($operator)->post('/first-run/steps/mail/skip')->assertRedirect('/first-run');
    expect($current())->toBe('plex');

    testedConnection(ConnectionKind::Plex);
    expect($current())->toBe('media_share');

    // A step may be asked for by name; the way back is open.
    $this->actingAs($operator)->get('/first-run?step=second_factor')->assertInertia(fn (Assert $page) => $page->where('current', 'second_factor'));
    // A name that is no step, or a step that does not apply, is not followed.
    $this->actingAs($operator)->get('/first-run?step=nonsense')->assertInertia(fn (Assert $page) => $page->where('current', 'media_share'));
    $this->actingAs($operator)->get('/first-run?step=satellite')->assertInertia(fn (Assert $page) => $page->where('current', 'media_share'));
});

it('lists every step with its state and what the account may do', function () {
    $operator = withSecondFactor(User::factory()->operator()->create());

    $this->actingAs($operator)->get('/first-run')->assertInertia(fn (Assert $page) => $page
        ->component('setup/Wizard')
        ->has('steps', 8)
        ->where('steps.0', fn ($step) => $step['step'] === 'second_factor' && $step['state'] === 'done' && $step['required'] === true && $step['allowed'] === true)
        ->where('steps.1.step', 'mail')->where('steps.1.required', false)
        ->where('steps.3.state', 'not_applicable')
        ->where('progress.done', 1)->where('progress.total', 7)
        ->where('complete', false));
});

it('shows the wizard as complete when every required step is done', function () {
    $operator = User::factory()->operator()->create();
    completeFirstRun($operator);

    $this->actingAs($operator)->get('/first-run')->assertInertia(fn (Assert $page) => $page
        ->where('complete', true)
        // Still-open optional steps are offered, not forced: the wizard rests on the first of them.
        ->where('current', 'mail'));
    expect(DB::table('setup_state')->value('completed_at'))->not->toBeNull();

    Connection::query()->where('kind', 'syncthing')->update(['last_status' => null]);
    $this->actingAs($operator)->get('/first-run')->assertInertia(fn (Assert $page) => $page->where('complete', false));
    expect(DB::table('setup_state')->value('completed_at'))->toBeNull();
});

it('embeds the connection of a step only for an account that may manage connections', function () {
    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'name' => 'Plex main']);
    $mayManage = setupAccountWith(Permission::ConnectionsView, Permission::ConnectionsManage);
    $mayNot = setupAccountWith();

    $this->actingAs($mayManage)->get('/first-run?step=plex')->assertInertia(fn (Assert $page) => $page
        ->where('steps.2.allowed', true)
        ->where('steps.2.connection.slug', 'plex-main')
        ->missing('steps.2.connection.base_url')->missing('steps.2.connection.api_key'));

    // Its permission is that of the page the step opens: without it the step is shown, not offered, and the
    // connection is not in the page. The test of the connection on the other side asks the same permission.
    $this->actingAs($mayNot)->get('/first-run?step=plex')->assertInertia(fn (Assert $page) => $page
        ->where('steps.2.allowed', false)
        ->where('steps.2.connection', null));
    $this->actingAs($mayNot)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/'.$plex->slug.'/test')->assertForbidden();
});

it('does not offer the connection page to an account that may manage but not view connections', function () {
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'name' => 'Plex main']);
    $manageOnly = setupAccountWith(Permission::ConnectionsManage);

    // The page behind the link asks for connections.view: a link to it would end in a 403.
    $this->actingAs($manageOnly)->get('/first-run?step=plex')->assertInertia(fn (Assert $page) => $page->where('steps.2.allowed', false));
    $this->actingAs($manageOnly)->get('/admin/connections/plex-main')->assertForbidden();
});

it('asks for the permission of the fallback page of the rules step', function () {
    $grantsOnly = setupAccountWith(Permission::GrantsManage);

    // No share yet: the link goes to the list of shares, which needs shares.manage.
    $this->actingAs($grantsOnly)->get('/first-run?step=grants')->assertInertia(fn (Assert $page) => $page->where('steps.6.allowed', false));
    $this->actingAs($grantsOnly)->get('/media-shares')->assertForbidden();

    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    $this->actingAs($grantsOnly)->get('/first-run?step=grants')->assertInertia(fn (Assert $page) => $page->where('steps.6.allowed', true));
});

it('keeps the way back through the background fetch of a confirmation', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/admin/connections/new/plex?return=/first-run')->assertOk();
    $this->get('/confirmation/satellite_connection')->assertOk();
    $this->post('/admin/connections', ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400'])->assertRedirect('/first-run');
});

it('refuses to skip a required step over the wire', function () {
    $operator = User::factory()->operator()->create();

    foreach (['second_factor', 'media_share', 'syncthing', 'grants', 'first_invite'] as $step) {
        $this->actingAs($operator)->post('/first-run/steps/'.$step.'/skip')->assertStatus(422);
    }
    $this->actingAs($operator)->post('/first-run/steps/nonsense/skip')->assertNotFound();

    expect(app(SetupState::class)->skipped())->toBe([]);
});

it('skips an optional step over the wire, and logs it', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post('/first-run/steps/plex/skip')->assertRedirect('/first-run');

    expect(app(SetupState::class)->skipped())->toBe([SetupStep::Plex]);
    $entry = AuditEntry::query()->where('action', AuditAction::SetupStepSkipped->value)->sole();
    expect($entry->context)->toBe(['step' => 'plex']);
});

it('refuses to skip a step the account may not do', function () {
    // Mail is a page of settings.manage; the account holds it. Plex is a page of connections.manage; it does not
    // hold it, and skipping must not be a way around that.
    $account = setupAccountWith();
    $this->actingAs($account)->post('/first-run/steps/mail/skip')->assertRedirect('/first-run');
    $this->actingAs($account)->post('/first-run/steps/plex/skip')->assertForbidden();

    expect(app(SetupState::class)->skipped())->toBe([SetupStep::Mail]);
});

it('returns to the wizard after saving on the linked page', function () {
    $operator = User::factory()->operator()->create();
    $form = ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400', 'api_key' => null];

    // The wizard sends the browser to the page with the way back.
    $this->actingAs($operator)->get('/admin/connections/new/plex?return=/first-run')->assertOk();
    $this->post('/admin/connections', $form)->assertRedirect('/first-run');
    expect(Connection::query()->where('slug', 'plex-main')->exists())->toBeTrue();

    // Once: the next save goes where it normally goes.
    $this->put('/admin/connections/plex-main', [...$form, 'name' => 'Plex renamed'])->assertRedirect('/admin/connections/plex-main');
});

it('returns to the wizard after a save that ends on the same page', function () {
    $operator = User::factory()->operator()->create();
    $form = ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400', 'api_key' => null];
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'name' => 'Plex main']);

    $this->actingAs($operator)->withSession(confirmedFor($operator, ...SecurityAction::cases()))->get('/admin/connections/plex-main?return=/first-run')->assertOk();
    $this->put('/admin/connections/plex-main', [...$form, 'name' => 'Plex one'])->assertRedirect('/first-run');
});

it('keeps the way back through a step inside a form', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/settings/mail?return=/first-run')->assertOk();
    // Discovery, a device sign-in or a test mail answer with a redirect back to the form: not the end of the task.
    Route::middleware('web')->post('/settings/t22a-inside', fn () => redirect('/settings/mail'))->defaults('setup_inside', true);
    $this->post('/settings/t22a-inside')->assertRedirect('/settings/mail');
    expect(session('setup.return'))->not->toBeNull();
});

it('keeps the way back through the page the provider returns to', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/settings/mail?return=/first-run')->assertOk();
    $this->get('/admin/mail/oauth/callback')->assertRedirect();
    expect(session('setup.return'))->not->toBeNull();
    $this->get('/dashboard');
    expect(session('setup.return'))->toBeNull();
});

it('keeps the way back through a redirect to a page beneath the noted one', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/account?return=/first-run')->assertOk();
    // A redirect from /account to /account/recovery-codes shows one-time codes: it must not be replaced.
    Route::middleware('web')->post('/account/t22a-probe', fn () => redirect('/account/recovery-codes'))->defaults('setup_inside', true);
    $this->post('/account/t22a-probe')->assertRedirect('/account/recovery-codes');
    // The browser follows it: the page beneath keeps the way back, any other page ends it.
    $this->get('/account/recovery-codes');
    expect(session('setup.return'))->not->toBeNull();
    $this->get('/dashboard');
    expect(session('setup.return'))->toBeNull();
});

it('does not return after a save that failed', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/admin/connections/new/plex?return=/first-run')->assertOk();
    // No address: the form comes back with its error, the way back stays for the save that works.
    $this->post('/admin/connections', ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => ''])->assertSessionHasErrors('base_url');
    expect(Connection::query()->count())->toBe(0);

    $this->post('/admin/connections', ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400'])->assertRedirect('/first-run');
});

it('follows only a return path of this application', function (string $return) {
    $operator = User::factory()->operator()->create();
    $form = ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400', 'api_key' => null];

    $this->actingAs($operator)->get('/admin/connections/new/plex?'.http_build_query(['return' => $return]))->assertOk();
    $response = $this->post('/admin/connections', $form);

    // The normal destination, not the address that was asked for.
    $response->assertRedirect('/admin/connections/plex-main');
    expect((string) $response->headers->get('Location'))->not->toContain('evil.example');
})->with([
    'protocol-relative' => '//evil.example',
    'protocol-relative with a path' => '//evil.example/first-run',
    'absolute' => 'https://evil.example/first-run',
    'backslash' => '/\\evil.example',
    'scheme in the path' => '/javascript:alert(1)//',
    'encoded slash' => '/%2Fevil.example',
    'header injection' => "/first-run\r\nSet-Cookie: a=b",
    'no slash at all' => 'first-run',
    'empty' => '',
]);

it('does not carry a return path to a later page', function () {
    $operator = User::factory()->operator()->create();
    $form = ['kind' => 'plex', 'name' => 'Plex main', 'slug' => 'plex-main', 'base_url' => 'http://plex.example.invalid:32400', 'api_key' => null];

    $this->actingAs($operator)->get('/admin/connections/new/plex?return=/first-run')->assertOk();
    // The person went elsewhere first: the way back from the old page is not theirs any more.
    $this->get('/audit')->assertOk();
    $this->post('/admin/connections', $form)->assertRedirect('/admin/connections/plex-main');
});

it('parses a return path', function (?string $value, ?string $expected) {
    expect(ReturnPath::parse($value))->toBe($expected);
})->with([
    'the wizard' => ['/first-run', '/first-run'],
    'with a step' => ['/first-run?step=plex', '/first-run?step=plex'],
    'a page' => ['/media-shares/3/grants', '/media-shares/3/grants'],
    'null' => [null, null],
    'protocol-relative' => ['//evil.example', null],
    'backslash' => ['/\\evil.example', null],
    'a tab' => ["/first\trun", null],
    'a percent sign' => ['/first%2Frun', null],
    'a colon in the first segment' => ['/a:b', '/a:b'],
    'too long' => ['/'.str_repeat('a', 300), null],
]);

it('reports the same state in tesserarr:setup:status --json', function () {
    $operator = withSecondFactor(User::factory()->operator()->create(['username' => 'alice']));
    testedConnection(ConnectionKind::Plex);
    app(SetupState::class)->skip(SetupStep::Mail, Actor::user($operator));

    $this->actingAs($operator)->get('/first-run')->assertOk();
    $web = collect($this->actingAs($operator)->get('/first-run')->viewData('page')['props']['steps'])
        ->map(fn (array $s) => ['step' => $s['step'], 'state' => $s['state'], 'required' => $s['required'], 'href' => $s['href']])->all();

    expect(Artisan::call('tesserarr:setup:status', ['--json' => true, '--user' => 'alice']))->toBe(0);
    $json = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($json['steps'])->toBe($web)
        ->and($json['progress'])->toBe(['done' => 3, 'total' => 7])
        ->and($json['complete'])->toBeFalse();
});

it('prints the checklist for people, and exits 0 either way', function () {
    $this->artisan('tesserarr:setup:status')->assertExitCode(0);

    $out = (function () {
        Artisan::call('tesserarr:setup:status');

        return Artisan::output();
    })();
    expect($out)->toContain('second_factor')->toContain('open')->toContain('not applicable');
});

it('says so when the account for the status is unknown', function () {
    $this->artisan('tesserarr:setup:status', ['--user' => 'nobody'])->assertExitCode(1);
});

it('offers the plex servers that answer to the media share step, and only to an account that manages shares', function () {
    testedConnection(ConnectionKind::Plex);
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-down', 'name' => 'Plex down', 'last_status' => probeAnswer('unreachable'), 'last_checked_at' => now()]);
    $mayShare = setupAccountWith(Permission::SharesManage);
    $mayNot = setupAccountWith(Permission::ConnectionsView);

    $this->actingAs($mayShare)->get('/first-run?step=media_share')->assertInertia(fn (Assert $page) => $page
        ->has('plex_connections', 1)
        ->where('plex_connections.0.name', fn ($name) => is_string($name))
        ->missing('plex_connections.0.api_key')->missing('plex_connections.0.base_url'));
    $this->actingAs($mayNot)->get('/first-run?step=media_share')->assertInertia(fn (Assert $page) => $page->where('plex_connections', []));
});
