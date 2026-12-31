<?php

declare(strict_types=1);

use App\Http\Controllers\Account\AccountController;
use App\Http\Controllers\Account\ConfirmationController;
use App\Http\Controllers\Account\EmailConfirmationController;
use App\Http\Controllers\Account\LinkIdentityController;
use App\Http\Controllers\Account\PasskeyController;
use App\Http\Controllers\Account\PgpKeyController;
use App\Http\Controllers\Account\RecoveryCodeController;
use App\Http\Controllers\Account\SwitchedOffSignInController;
use App\Http\Controllers\Account\UnlinkIdentityController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ConnectionController;
use App\Http\Controllers\Admin\GeneralSettingsController;
use App\Http\Controllers\Admin\GrantController;
use App\Http\Controllers\Admin\HeaderSettingsController;
use App\Http\Controllers\Admin\MailSettingsController;
use App\Http\Controllers\Admin\MediaShareController;
use App\Http\Controllers\Admin\OidcProviderController;
use App\Http\Controllers\Admin\PlexSettingsController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SatelliteController;
use App\Http\Controllers\Admin\SelfTestController;
use App\Http\Controllers\Admin\SignInSettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FriendHomeController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Invitations\RedeemController;
use App\Http\Controllers\Invite\FirstFactorController;
use App\Http\Controllers\Invite\SetupController;
use App\Http\Controllers\Mfa\MfaController;
use App\Http\Controllers\SetupController as SetupWizardController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\Tokens\TokenPageController;
use App\Http\Middleware\LimitRequestBody;
use App\Identity\Header\HeaderAuthMiddleware;
use App\Identity\Header\HeaderLoginController;
use App\Identity\Oidc\OidcLoginController;
use App\Identity\Oidc\OidcProviderLogos;
use App\Identity\Plex\PlexLoginController;
use Dedoc\Scramble\Scramble;
use Illuminate\Support\Facades\Route;
use Scalar\Controllers\ScalarController;

// Every route is public, self-service (App\Http\SelfService) or names its
// permission with `can:`; tests/Feature/Security/AuthorizerCallersTest.php
// enforces it. A route that changes something carries
// ->defaults('audited', true) and writes an audit entry
// (tests/Feature/Security/RouteInventoryTest.php names the exceptions).

// Sends a guest to the sign-in and a signed-in account to its home.
Route::get('/', HomeController::class)->name('home');

// The link of the confirmation mail (task 8a): public, the token is the proof.
// It travels in the fragment (/email/confirm#<token>), which the browser never
// sends: no access log, no referer and no session (previous URL) sees it.
// Opening the link shows a button; only the POST, with the token in its
// body, uses it.
Route::get('email/confirm', [EmailConfirmationController::class, 'show'])->name('email.confirm.show');
Route::post('email/confirm', [EmailConfirmationController::class, 'confirm'])->middleware('throttle:10,1,email.confirm')->defaults('audited', true)->name('email.confirm');

// The link of an invitation (task 10): public, the token is the proof. Like
// the confirmation link it travels in the fragment (/invite#<token>); the page
// posts it in the body to show who invites. Nothing is used up by that POST:
// the sign-in method the person chooses redeems it (tasks 11, 13 to 15).
Route::get('invite', [RedeemController::class, 'show'])->name('invite.show');
Route::post('invite', [RedeemController::class, 'check'])->middleware('throttle:10,1,invite-redeem')->name('invite.check');

// Redeeming with a password or a passkey (task 11): the invitation is held for
// this session (reserve), then the first factor completes it and makes the
// account. Public: the token, then the reservation of the session, is the proof.
// Sign-in with an OIDC provider (task 13): public, the flow of the provider in
// the session (state, nonce, PKCE) is the proof. The button posts to start
// (CSRF token), the provider sends the browser back to the callback.
Route::post('auth/oidc/{provider}/start', [OidcLoginController::class, 'start'])
    ->where('provider', OidcProviderController::SLUG_PATTERN)->middleware('throttle:oidc-start')->name('oidc.start');
Route::get('auth/oidc/{provider}/callback', [OidcLoginController::class, 'callback'])
    ->where('provider', OidcProviderController::SLUG_PATTERN)->middleware('throttle:oidc-callback')->name('oidc.callback');

// Sign-in with Plex (task 14): public, the PIN in the session is the proof.
Route::post('auth/plex/start', [PlexLoginController::class, 'start'])->middleware('throttle:plex-start')->name('plex.start');
Route::get('auth/plex/callback', [PlexLoginController::class, 'callback'])->middleware('throttle:plex-callback')->name('plex.callback');

// Sign-in behind a forward-auth proxy (task 15): public, the request must come
// from a proxy of TESSERARR_HEADER_AUTH_PROXIES and carry the shared secret
// (HeaderAuthMiddleware). The redeem page hands its token over by POST (body,
// never the URL); the entry uses it once.
Route::get('auth/header', [HeaderLoginController::class, 'enter'])->middleware(['throttle:header-entry', HeaderAuthMiddleware::class])->name('header.enter');
// From a signed-in account to the one the portal names, after the person confirmed it.
Route::post('auth/header/switch', [HeaderLoginController::class, 'switchAccount'])->middleware(['auth', 'throttle:header-entry', HeaderAuthMiddleware::class])->name('header.switch');
Route::post('auth/header/invitation', [HeaderLoginController::class, 'invitation'])->middleware('throttle:header-invitation')->name('header.invitation');

Route::middleware('guest')->group(function () {
    Route::post('invite/reserve', [RedeemController::class, 'reserve'])->middleware('throttle:invite-reserve')->name('invite.reserve');
    Route::get('invite/{invitation}', [RedeemController::class, 'reserved'])->whereNumber('invitation')->name('invite.reserved');
    Route::post('invite/{invitation}/password', [FirstFactorController::class, 'password'])->whereNumber('invitation')->middleware('throttle:10,1,invite-redeem')->defaults('audited', true)->name('invite.password');
    Route::get('invite/{invitation}/passkey/options', [FirstFactorController::class, 'passkeyOptions'])->whereNumber('invitation')->middleware('throttle:10,1,invite-redeem')->name('invite.passkey-options');
    Route::post('invite/{invitation}/passkey', [FirstFactorController::class, 'passkey'])->whereNumber('invitation')->middleware('throttle:10,1,invite-redeem')->defaults('audited', true)->name('invite.passkey');

    // The first run (task 11): gone (404) once an operator exists.
    Route::get('setup', [SetupController::class, 'show'])->name('setup.show');
    Route::post('setup', [SetupController::class, 'store'])->middleware('throttle:setup')->name('setup.store');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // The operator's start page; a friend is sent on to /shared.
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    // The friend's home: what is shared with them (Friend-Home.dc.html). The
    // shares in it arrive with task 21a; the own tokens are listed by name.
    Route::get('shared', FriendHomeController::class)->middleware('can:catalog.browse')->name('friend.home');

    // My account (Account.dc.html, task 8a): self-service, no permission.
    Route::get('account', [AccountController::class, 'show'])->name('account');
    Route::get('account/activity', [AccountController::class, 'activity'])->name('account.activity');
    Route::put('account/email', [AccountController::class, 'updateEmail'])->defaults('audited', true)->name('account.email');
    Route::post('account/email/resend', [AccountController::class, 'resendEmail'])->defaults('audited', true)->name('account.email.resend');
    // The key decides whether mail to the account is encrypted: a security
    // change, confirmed with a fresh second factor (task 11).
    Route::put('account/pgp-key', [PgpKeyController::class, 'update'])->middleware(['confirmed:pgp_key', 'throttle:10,1,account.pgp-key'])->defaults('audited', true)->name('account.pgp-key');
    Route::delete('account/pgp-key', [PgpKeyController::class, 'destroy'])->middleware('confirmed:pgp_key')->defaults('audited', true)->name('account.pgp-key.destroy');
    // Lifts the hold a restore put on mail without a key (ADR-0034); it lets mail go out unencrypted, so it counts as a key change.
    Route::delete('account/pgp-key/hold', [PgpKeyController::class, 'release'])->middleware('confirmed:pgp_key')->defaults('audited', true)->name('account.pgp-key.hold.destroy');

    // More ways to sign in (task 16; Account.dc.html, "Verbundene Anmeldewege"). Linking uses up a
    // fresh second factor itself (`link_identity`, ConfirmationProof) and sends the browser to the
    // provider; the callbacks bind. Letting one go needs the same proof and never removes the last way in.
    // Ways to sign in a recovery switched off (ADR-0037).
    Route::post('account/recovery/accept', [SwitchedOffSignInController::class, 'accept'])->middleware('confirmed:answer_recovery')->defaults('audited', true)->name('account.recovery.accept');
    Route::post('account/recovery/reject', [SwitchedOffSignInController::class, 'reject'])->middleware('confirmed:answer_recovery')->defaults('audited', true)->name('account.recovery.reject');
    Route::post('account/switched-off/{way}/{id?}', [SwitchedOffSignInController::class, 'allow'])->whereIn('way', ['password', 'passkey', 'identity'])->where('id', '[0-9]{1,18}')->middleware('confirmed:allow_sign_in')->defaults('audited', true)->name('account.switched-off.allow');
    Route::delete('account/switched-off/{way}/{id?}', [SwitchedOffSignInController::class, 'destroy'])->whereIn('way', ['password', 'identity'])->where('id', '[0-9]{1,18}')->middleware('confirmed:allow_sign_in')->defaults('audited', true)->name('account.switched-off.destroy');
    Route::post('account/recovery-reviewed', [SwitchedOffSignInController::class, 'reviewed'])->defaults('audited', true)->name('account.recovery-reviewed');
    Route::post('account/identities/link', [LinkIdentityController::class, 'store'])->middleware('throttle:10,1,account.identities.link')->name('account.identities.link');
    Route::delete('account/identities/{identity}', [UnlinkIdentityController::class, 'destroy'])->whereNumber('identity')->defaults('audited', true)->name('account.identities.destroy');

    // Rename an own passkey (task 11); adding is Fortify's route, removing is ours (routes/fortify.php, task 16).
    Route::patch('user/passkeys/{passkey}', [PasskeyController::class, 'rename'])->middleware('confirmed:rename_passkey')->defaults('audited', true)->name('passkey.rename');

    // The own recovery codes (task 12): a new set needs a fresh second factor
    // and is shown once on the next visit of the page. Replaces Fortify's
    // routes, which read the codes again at any time (routes/fortify.php).
    Route::get('account/recovery-codes', [RecoveryCodeController::class, 'show'])->name('account.recovery-codes');
    Route::get('account/recovery-codes/fresh', [RecoveryCodeController::class, 'fresh'])->name('account.recovery-codes.fresh');
    Route::post('account/recovery-codes', [RecoveryCodeController::class, 'regenerate'])->middleware('confirmed:regenerate_recovery_codes')->defaults('audited', true)->defaults('setup_inside', true)->name('account.recovery-codes.regenerate');

    // The doors of EnsureMfaSatisfied (task 12): set up a first second factor,
    // or prove the one the account has in this session.
    Route::get('mfa/enroll', [MfaController::class, 'enroll'])->name('mfa.enroll');
    Route::get('mfa/challenge', [MfaController::class, 'challenge'])->name('mfa.challenge');
    Route::get('mfa/challenge/passkey/options', [MfaController::class, 'passkeyOptions'])->middleware('throttle:10,1,mfa-passkey')->name('mfa.challenge.passkey-options');
    Route::post('mfa/challenge/passkey', [MfaController::class, 'passkey'])->middleware('throttle:10,1,mfa-passkey')->name('mfa.challenge.passkey');
    Route::post('mfa/challenge/totp', [MfaController::class, 'totp'])->middleware('throttle:mfa-challenge')->name('mfa.challenge.totp');
    Route::post('mfa/challenge/recovery', [MfaController::class, 'recovery'])->middleware('throttle:mfa-challenge')->defaults('audited', true)->name('mfa.challenge.recovery');

    // A fresh second factor for one security change (task 11; Account.dc.html,
    // the dialog "Bestätigen"). Proves who one is, changes nothing.
    Route::get('confirmation/{action}', [ConfirmationController::class, 'show'])->name('confirmation.show');
    Route::get('confirmation/{action}/passkey/options', [ConfirmationController::class, 'passkeyOptions'])->middleware('throttle:10,1,confirmation-proof')->name('confirmation.passkey-options');
    Route::post('confirmation/{action}/passkey', [ConfirmationController::class, 'passkey'])->middleware('throttle:10,1,confirmation-proof')->name('confirmation.passkey');
    Route::post('confirmation/{action}/totp', [ConfirmationController::class, 'totp'])->middleware('throttle:confirmation-guess')->name('confirmation.totp');
    Route::post('confirmation/{action}/password', [ConfirmationController::class, 'password'])->middleware('throttle:confirmation-guess')->name('confirmation.password');
    // Task 13: a fresh OIDC sign-in of an account without a password, once, for its first second factor.
    Route::post('confirmation/{action}/upstream', [ConfirmationController::class, 'upstream'])->middleware('throttle:10,1,confirmation-proof')->name('confirmation.upstream');

    // Administration (Users.dc.html, User-Detail.dc.html, Roles.dc.html, Audit.dc.html).
    Route::get('users', [UserController::class, 'index'])->middleware('can:users.view')->name('users.index');
    Route::get('users/{user}', [UserController::class, 'show'])->middleware('can:users.view')->name('users.show');
    Route::put('users/{user}/email', [UserController::class, 'updateEmail'])->middleware(['can:users.manage', 'confirmed:account_email'])->defaults('audited', true)->name('users.email');
    Route::delete('users/{user}/email/pending', [UserController::class, 'releaseEmail'])->middleware('can:users.manage')->defaults('audited', true)->name('users.email.release');
    Route::put('users/{user}/role', [UserController::class, 'updateRole'])->middleware(['can:users.manage', 'confirmed:change_role'])->defaults('audited', true)->name('users.role');
    Route::post('users/{user}/lock', [UserController::class, 'lock'])->middleware('can:users.manage')->defaults('audited', true)->name('users.lock');
    Route::delete('users/{user}/lock', [UserController::class, 'unlock'])->middleware('can:users.manage')->defaults('audited', true)->name('users.unlock');
    // Removing an account for good (issue #284, ADR-0025): a fresh confirmation, its own counter.
    Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware(['can:users.manage', 'confirmed:remove_account', 'throttle:10,1,users.destroy'])->defaults('audited', true)->name('users.destroy');

    Route::get('roles', [RoleController::class, 'index'])->middleware('can:roles.manage')->name('roles.index');
    Route::post('roles', [RoleController::class, 'store'])->middleware('can:roles.manage')->defaults('audited', true)->name('roles.store');
    Route::put('roles/{role}', [RoleController::class, 'update'])->middleware(['can:roles.manage', 'confirmed:change_role'])->defaults('audited', true)->name('roles.update');
    Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware(['can:roles.manage', 'confirmed:change_role'])->defaults('audited', true)->name('roles.destroy');

    // API tokens (Tokens.dc.html, task 9): self-service for the own tokens
    // (seeing and revoking them); the form with tokens.manage_own, every
    // token with tokens.manage_all. Issuing and revoking go through /api/v1/app;
    // issuing needs a fresh second factor (ConfirmationProof, task 11). The page
    // itself shows no secret (a token is shown once, when it is issued), so it
    // has no password gate: an account without a password could not open it.
    Route::get('tokens', TokenPageController::class)->name('tokens.index');

    // Media shares (Shares.dc.html, task 17): a root folder at a place of execution. Not the grants
    // on them (task 20) nor the folder browser (task 21).
    Route::get('media-shares', [MediaShareController::class, 'index'])->middleware('can:shares.manage')->name('media-shares.index');
    // The page for a new share (task 22b): from Plex or by hand; the old dialog is its second tab.
    Route::get('media-shares/new', [MediaShareController::class, 'create'])->middleware('can:shares.manage')->name('media-shares.create');
    Route::post('media-shares', [MediaShareController::class, 'store'])->middleware('can:shares.manage')->defaults('audited', true)->name('media-shares.store');
    Route::put('media-shares/{share}', [MediaShareController::class, 'update'])->whereNumber('share')->middleware('can:shares.manage')->defaults('audited', true)->name('media-shares.update');
    Route::delete('media-shares/{share}', [MediaShareController::class, 'destroy'])->whereNumber('share')->middleware('can:shares.manage')->defaults('audited', true)->name('media-shares.destroy');
    // The rules of one share (task 21): the level browser with bulk actions, the rule list, the folder search.
    Route::get('media-shares/{share}/grants', [GrantController::class, 'index'])->whereNumber('share')->middleware('can:grants.manage')->name('media-shares.grants');

    // The catalogue (Catalog.dc.html, task 21): the media shares the account sees; the folders of a share come from
    // /api/v1/app/catalog, one level at a time, through the grant gate.
    Route::get('catalog', [CatalogController::class, 'index'])->middleware('can:catalog.browse')->name('catalog.index');

    // Satellites (Satellites.dc.html, task 18): the page; registering, probing and revoking go through /api/v1/app.
    Route::get('satellites', [SatelliteController::class, 'index'])->middleware('can:satellites.manage')->name('satellites.index');

    // Connections to Sonarr, Radarr, Prowlarr, Syncthing and Plex (Connections.dc.html, Connection-Edit.dc.html,
    // task 19): the overview, and a page for one connection under its slug. Testing and the Plex sign-in go through /api/v1/app.
    Route::get('connections', [ConnectionController::class, 'index'])->middleware('can:connections.view')->name('connections.index');
    Route::get('admin/connections/new/{kind}', [ConnectionController::class, 'create'])->middleware('can:connections.manage')->name('connections.create');
    Route::post('admin/connections', [ConnectionController::class, 'store'])->middleware(['can:connections.manage', 'throttle:30,1,connection-test'])->defaults('audited', true)->name('connections.store');
    Route::get('admin/connections/{connection}', [ConnectionController::class, 'show'])->where('connection', ConnectionController::SLUG_PATTERN)->middleware('can:connections.view')->name('connections.show');
    Route::put('admin/connections/{connection}', [ConnectionController::class, 'update'])->where('connection', ConnectionController::SLUG_PATTERN)->middleware(['can:connections.manage', 'throttle:30,1,connection-test'])->defaults('audited', true)->name('connections.update');
    Route::delete('admin/connections/{connection}', [ConnectionController::class, 'destroy'])->where('connection', ConnectionController::SLUG_PATTERN)->middleware('can:connections.manage')->defaults('audited', true)->name('connections.destroy');

    // The status page (Status.dc.html, task 19: connections and migration backups; the self-test has its own page, task 23).
    Route::get('status', StatusController::class)->middleware('can:status.view')->name('status');

    // The self-test (task 23): the checks of `artisan tesserarr:selftest`, read-only, behind the same permission.
    Route::get('admin/selftest', SelfTestController::class)->middleware(['can:status.view', 'throttle:20,1,selftest'])->name('selftest');

    // The guided setup (task 22a, Setup.dc.html): what the first run still lacks, one step at a time. Each step opens a
    // page that exists anyway and asks for its permissions; the routes here need the operator's `settings.manage`.
    Route::middleware('can:settings.manage')->group(function () {
        Route::get('first-run', [SetupWizardController::class, 'show'])->name('setup.wizard');
        Route::post('first-run/steps/{step}/skip', [SetupWizardController::class, 'skip'])->defaults('audited', true)->name('setup.skip');
        Route::put('first-run/card', [SetupWizardController::class, 'dismiss'])->defaults('audited', true)->name('setup.dismiss');
        Route::delete('first-run/card', [SetupWizardController::class, 'restore'])->defaults('audited', true)->name('setup.restore');
    });

    Route::get('audit', AuditLogController::class)->middleware('can:audit.view')->name('audit.index');

    // Sign-in settings (Settings-Auth.dc.html; task 12 builds the part
    // "Zweiter Faktor": a second factor for everybody).
    Route::get('settings/sign-in', [SignInSettingsController::class, 'edit'])->middleware('can:login_methods.manage')->name('settings.sign-in.edit');
    Route::put('settings/sign-in', [SignInSettingsController::class, 'update'])->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.sign-in.update');
    // The OIDC providers of the sign-in settings (task 13).
    Route::post('settings/sign-in/oidc', [OidcProviderController::class, 'store'])->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.oidc.store');
    Route::put('settings/sign-in/oidc/{provider}', [OidcProviderController::class, 'update'])->whereNumber('provider')->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.oidc.update');
    Route::delete('settings/sign-in/oidc/{provider}', [OidcProviderController::class, 'destroy'])->whereNumber('provider')->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.oidc.destroy');
    // The logo of a provider: uploaded on its own (multipart, a body limit just above the largest logo).
    Route::post('settings/sign-in/oidc/{provider}/logo', [OidcProviderController::class, 'uploadLogo'])->whereNumber('provider')
        ->middleware(['can:login_methods.manage', 'throttle:10,1,settings.oidc.logo.store', LimitRequestBody::ALIAS.':'.OidcProviderLogos::BODY_LIMIT.','.LimitRequestBody::ALLOW_MULTIPART])->defaults('audited', true)->name('settings.oidc.logo.store');
    // Plex sign-in (task 14): the switch and the trust of the method.
    Route::put('settings/sign-in/plex', [PlexSettingsController::class, 'update'])->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.plex.update');
    // Header sign-in (task 15): the switch and the trust of the method.
    Route::put('settings/sign-in/header', [HeaderSettingsController::class, 'update'])->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.header.update');
    Route::delete('settings/sign-in/oidc/{provider}/logo', [OidcProviderController::class, 'removeLogo'])->whereNumber('provider')->middleware('can:login_methods.manage')->defaults('audited', true)->name('settings.oidc.logo.destroy');

    // General settings (Settings-General.dc.html).
    Route::get('settings/general', [GeneralSettingsController::class, 'edit'])->middleware('can:settings.manage')->name('settings.general.edit');
    Route::put('settings/general', [GeneralSettingsController::class, 'update'])->middleware('can:settings.manage')->defaults('audited', true)->name('settings.general.update');

    // Mail (task 10a, Settings-SignIn.dc.html): the sending account and the rule for recipients without a key.
    // Every change of the sending account, its credentials or the rule needs a fresh second factor
    // (`confirmed:mail_settings`, task 11). Not the page itself, the server lookup, the poll of a device
    // sign-in and the return of a code sign-in (both continue a sign-in that a confirmed request started)
    // and the test mail: they change nothing.
    Route::middleware(['can:settings.manage'])->group(function () {
        Route::get('settings/mail', [MailSettingsController::class, 'edit'])->name('settings.mail.edit');
        Route::put('settings/mail/smtp', [MailSettingsController::class, 'saveSmtp'])->middleware('confirmed:mail_settings')->defaults('audited', true)->name('settings.mail.smtp');
        Route::post('settings/mail/discover', [MailSettingsController::class, 'discover'])->middleware('throttle:10,1,mail-connect')->defaults('audited', true)->defaults('setup_inside', true)->name('settings.mail.discover');
        Route::post('settings/mail/device', [MailSettingsController::class, 'startDevice'])->middleware(['throttle:10,1,mail-connect', 'confirmed:mail_settings'])->defaults('audited', true)->defaults('setup_inside', true)->name('settings.mail.device');
        Route::post('settings/mail/device/poll', [MailSettingsController::class, 'pollDevice'])->middleware('throttle:30,1,settings.mail.device.poll')->defaults('setup_inside', true)->name('settings.mail.device.poll');
        Route::post('settings/mail/code', [MailSettingsController::class, 'startCode'])->middleware(['throttle:10,1,mail-connect', 'confirmed:mail_settings'])->defaults('audited', true)->defaults('setup_inside', true)->name('settings.mail.code');
        Route::get(MailSettingsController::CALLBACK, [MailSettingsController::class, 'callback'])->defaults('setup_inside', true)->name('settings.mail.callback');
        Route::post('settings/mail/secret', [MailSettingsController::class, 'connectSecret'])->middleware(['throttle:10,1,mail-connect', 'confirmed:mail_settings'])->defaults('audited', true)->name('settings.mail.secret');
        Route::put('settings/mail/policy', [MailSettingsController::class, 'savePolicy'])->middleware('confirmed:mail_settings')->defaults('audited', true)->name('settings.mail.policy');
        Route::post('settings/mail/test', [MailSettingsController::class, 'test'])->middleware('throttle:6,1,settings.mail.test')->defaults('audited', true)->defaults('setup_inside', true)->name('settings.mail.test');
        Route::delete('settings/mail', [MailSettingsController::class, 'destroy'])->middleware('confirmed:mail_settings')->defaults('audited', true)->name('settings.mail.destroy');
    });
});

// The interactive API reference (Scalar) and the OpenAPI document it reads,
// generated from the running code. For accounts that may hold API tokens;
// config/scramble.php puts the document route behind the same check.
Route::get('docs/api', ScalarController::class)->middleware(['auth', 'can:tokens.manage_own'])->name('api-reference');
Scramble::registerJsonSpecificationRoute('docs/api/openapi.json')->name('api-reference.document')->middleware('throttle:20,1,api-reference.document');

require __DIR__.'/settings.php';
