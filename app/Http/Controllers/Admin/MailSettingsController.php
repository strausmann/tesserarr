<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Mail\MailAccount;
use App\Mail\MailSetup;
use App\Mail\MailSetupFailed;
use App\Mail\WithoutKeyPolicy;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Strausmann\JmapClient\Url;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The mail settings page (task 10a, mail part of Settings-SignIn.dc.html):
 * the sending account as a short flow (address → find the server → sign in
 * with the mail account → test mail), SMTP as the alternative, and the rule
 * for recipients without a PGP key. Behind settings.manage and a recent
 * password confirmation (until the confirmation with a second factor of
 * task 11 replaces it). The page props carry no secret: passwords and tokens
 * are named as set or not set, never sent to the browser.
 */
final class MailSettingsController extends Controller
{
    /** The redirect URI to register at the mail server for the authorization code sign-in. */
    public const CALLBACK = 'admin/mail/oauth/callback';

    public function __construct(
        private readonly MailSetup $setup,
        private readonly Settings $settings,
    ) {}

    public function edit(#[CurrentUser] User $user): Response
    {
        $account = MailAccount::current();
        $pending = $this->setup->pending($account);

        return Inertia::render('admin/settings/Mail', [
            'account' => [
                'transport' => $account->transport,
                'state' => $account->state,
                'from_address' => $account->from_address,
                'from_name' => $account->from_name,
                'smtp' => [
                    'host' => $account->smtp_host,
                    'port' => $account->smtp_port,
                    'encryption' => $account->smtp_encryption,
                    'username' => $account->smtp_username,
                    'password_set' => $account->smtp_password !== null,
                ],
                'jmap' => [
                    'session_url' => $account->jmap_session_url,
                    'auth' => $account->jmap_auth,
                    'issuer' => $account->oauth_issuer,
                    'expires_at' => $account->oauth_expires_at?->toIso8601String(),
                ],
            ],
            'pending' => $pending === [] ? null : [
                'step' => $pending['step'] ?? null,
                'address' => $pending['address'] ?? null,
                'name' => $pending['name'] ?? null,
                'session_url' => $pending['session_url'] ?? null,
                'discovery' => $pending['discovery'] ?? null,
                'source' => $pending['source'] ?? null,
                'methods' => $pending['methods'] ?? [],
                'issuer' => $pending['metadata']['issuer'] ?? null,
                'registers' => is_string($pending['metadata']['registration_endpoint'] ?? null),
                'device' => is_array($pending['device'] ?? null) ? [
                    'user_code' => $pending['device']['user_code'] ?? null,
                    // Shown as links: only absolute https URLs reach the page.
                    'verification_uri' => self::https($pending['device']['verification_uri'] ?? null),
                    'verification_uri_complete' => self::https($pending['device']['verification_uri_complete'] ?? null),
                    'expires_at' => $pending['device']['expires_at'] ?? null,
                    'interval' => $pending['device']['interval'] ?? null,
                ] : null,
            ],
            'policy' => [
                'without_key' => WithoutKeyPolicy::current($this->settings)->value,
                'allow_private_hosts' => $this->settings->get(MailSetup::ALLOW_PRIVATE_HOSTS, false) === true,
            ],
            'callback_url' => url(self::CALLBACK),
            'own_address' => $user->confirmedEmail() !== null,
            // MAIL_MAILER chose another mailer (config/mail.php): mail goes out
            // over it, not over this account, and the test mail here proves nothing about it.
            'mailer_override' => self::override(),
        ]);
    }

    public function saveSmtp(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'host' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z0-9.\-:\[\]]+\z/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(['tls', 'starttls', 'auto'])],
            // Not `username`: that name is flashed after a failed validation
            // (the sign-in forms show it again), and this one may be an address.
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'from_address' => ['required', 'string', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->step('password', fn () => $this->setup->saveSmtp([
            'host' => (string) $input['host'],
            'port' => (int) $input['port'],
            'encryption' => (string) $input['encryption'],
            'username' => isset($input['smtp_username']) ? (string) $input['smtp_username'] : null,
            'password' => isset($input['password']) ? (string) $input['password'] : null,
            'from_address' => (string) $input['from_address'],
            'from_name' => isset($input['from_name']) ? (string) $input['from_name'] : null,
        ], Actor::user($user)));
    }

    public function discover(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'from_address' => ['required', 'string', 'email:rfc', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:100'],
            'session_url' => ['nullable', 'string', 'url:https', 'max:2048'],
        ]);

        return $this->step('discover', fn () => $this->setup->discover(
            (string) $input['from_address'],
            isset($input['from_name']) ? (string) $input['from_name'] : null,
            isset($input['session_url']) ? (string) $input['session_url'] : null,
            Actor::user($user),
        ));
    }

    public function startDevice(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate(['client_id' => ['nullable', 'string', 'max:512'], 'discovery' => ['nullable', 'string', 'max:64']]);

        try {
            $this->setup->startDeviceSignIn(isset($input['client_id']) ? (string) $input['client_id'] : null, self::discovery($input), Actor::user($user));
        } catch (MailSetupFailed $failed) {
            // A server that refuses to register a client is answered at the field for the client id its
            // administrator made: that is where the page asks for the next step.
            $field = in_array($failed->reason, MailSetup::REGISTRATION_REFUSED, true) ? 'client_id' : 'device';

            throw ValidationException::withMessages([$field => self::message($failed)]);
        }

        return back();
    }

    public function pollDevice(#[CurrentUser] User $user): RedirectResponse
    {
        return $this->step('device', fn () => $this->setup->pollDeviceSignIn(Actor::user($user)));
    }

    public function startCode(Request $request, #[CurrentUser] User $user): HttpResponse
    {
        $input = $request->validate(['client_id' => ['required', 'string', 'max:512'], 'discovery' => ['nullable', 'string', 'max:64']]);
        try {
            $url = $this->setup->startCodeSignIn((string) $input['client_id'], url(self::CALLBACK), self::discovery($input), Actor::user($user));
        } catch (MailSetupFailed $failed) {
            throw ValidationException::withMessages(['code' => self::message($failed)]);
        }
        // The browser is sent there: never anything but an absolute https URL.
        if (self::https($url) === null) {
            throw ValidationException::withMessages(['code' => self::message(new MailSetupFailed('invalid_metadata'))]);
        }

        return Inertia::location($url);
    }

    public function callback(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        try {
            $this->setup->completeCodeSignIn($request->query(), Actor::user($user));
        } catch (MailSetupFailed $failed) {
            return redirect()->route('settings.mail.edit')->withErrors(['code' => self::message($failed)]);
        }

        return redirect()->route('settings.mail.edit');
    }

    public function connectSecret(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'method' => ['required', Rule::in(['token', 'password'])],
            'jmap_username' => ['nullable', 'required_if:method,password', 'string', 'max:255'],
            'secret' => ['required', 'string', 'max:4096'],
            'discovery' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->step('secret', fn () => $this->setup->connectWithSecret(
            (string) $input['method'],
            isset($input['jmap_username']) ? (string) $input['jmap_username'] : null,
            (string) $input['secret'],
            self::discovery($input),
            Actor::user($user),
        ));
    }

    public function savePolicy(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'without_key' => ['required', Rule::enum(WithoutKeyPolicy::class)],
            'allow_private_hosts' => ['required', 'boolean'],
        ]);
        $this->setup->savePolicy(['without_key' => (string) $input['without_key'], 'allow_private_hosts' => (bool) $input['allow_private_hosts']], Actor::user($user));

        return back();
    }

    public function test(#[CurrentUser] User $user): RedirectResponse
    {
        return $this->step('test', fn () => $this->setup->sendTest($user, Actor::user($user)), 'mail.test.sent');
    }

    public function destroy(#[CurrentUser] User $user): RedirectResponse
    {
        $this->setup->disconnect(Actor::user($user));

        return back();
    }

    /**
     * The mark of the look-up the page showed.
     *
     * @param  array<string, mixed>  $input
     */
    private static function discovery(array $input): ?string
    {
        return isset($input['discovery']) ? (string) $input['discovery'] : null;
    }

    /** Runs a step; a failure becomes a validation error under $field with a translated reason. */
    private function step(string $field, callable $run, ?string $status = null): RedirectResponse
    {
        try {
            $run();
        } catch (MailSetupFailed $failed) {
            throw ValidationException::withMessages([$field => self::message($failed)]);
        }

        return $status === null ? back() : back()->with('status', $status);
    }

    /** The name of the default mailer when it is not this page's account, or null. */
    private static function override(): ?string
    {
        $default = config('mail.default');

        return is_string($default) && $default !== 'tesserarr' ? $default : null;
    }

    private static function https(mixed $url): ?string
    {
        return Url::isHttps($url) && is_string($url) ? $url : null;
    }

    private static function message(MailSetupFailed $failed): string
    {
        $key = 'mail.error.'.$failed->reason;
        $text = __($key);

        return $text === $key ? __('mail.error.other', ['reason' => $failed->reason]) : $text;
    }
}
