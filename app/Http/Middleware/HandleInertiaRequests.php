<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Authorization\Permission;
use App\Broadcasting\LiveStamp;
use App\Http\Ui\Audience;
use App\Http\Ui\CollapsibleSection;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use App\Updates\ReleaseCheck;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * The asset version: the running build (TESSERARR_VERSION, plus the
     * commit when the image knows it), the same value the bundle is built
     * with (vite.config.ts) and the header X-Tesserarr-Version names. A visit the user starts from a tab of another
     * version becomes a full page load; a background request does not
     * (router.reload is async), the update notice covers that time.
     *
     * @see https://inertiajs.com/docs/v3/advanced/asset-versioning
     */
    public function version(Request $request): string
    {
        return AddVersionHeader::build();
    }

    /**
     * No copy of a page of an account is kept, by a cache or by the browser for Back (`no-store`).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);
        if ($request->user() instanceof User) {
            $response->headers->addCacheControlDirective('no-store');
            $response->headers->addCacheControlDirective('private');
        }

        return $response;
    }

    /**
     * Inertia keeps every page in the browser history and shows it again on Back, without asking the server. So a
     * page of an account is encrypted there, and the key is dropped on every page without an account (after any
     * sign-out, also a forced one). Another account or another tab: the client compares the shared prop `accountId`
     * (resources/js/lib/history-guard.ts).
     *
     * Encrypting needs a secure context in the browser; asked for over plain http, Inertia stops at the first visit.
     * There the client shows no kept page at all. An installation whose APP_URL is https counts as secure also behind
     * a proxy that hides it: its session cookie travels over https only.
     */
    private function protectHistory(Request $request, ?User $user): void
    {
        Inertia::encryptHistory($user !== null && ($request->isSecure()
            || config('session.secure') === true
            || in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)));

        if ($user === null && $request->hasSession()) {
            Inertia::clearHistory();
        }
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        $this->protectHistory($request, $user);
        $locale = App::getLocale();
        // Asked once per request through the gate (the Authorizer); the
        // navigation shows only what the account may open.
        $granted = $user === null ? [] : Audience::granted($user);
        $audience = $user === null ? Audience::Guest : Audience::fromGranted($granted);

        $instance = app(SettingsRegistry::class)->resolveMany([SettingKey::DisplayName, SettingKey::TimeZone]);

        return [
            ...parent::share($request),
            // The display name and time zone the operator set (general settings).
            'name' => $instance[SettingKey::DisplayName->value]->value,
            'timeZone' => $instance[SettingKey::TimeZone->value]->value,
            'auth' => [
                'user' => $request->user(),
            ],
            // The language SetLocale chose and its strings (lang/<locale>.json),
            // read per request: nothing here outlives it (worker-safe code).
            'locale' => $locale,
            'translations' => $this->translations($locale),
            'audience' => $audience->value,
            // In every answer, also a partial one: the client drops the history of another account.
            'accountId' => Inertia::always($user?->getKey()),
            // When the server looked, so that a late answer about an earlier account is told apart, and how long an
            // idle sign-in lasts: after that the tab drops its history key on its own.
            'accountAt' => Inertia::always(microtime(true)),
            'sessionSeconds' => Inertia::always($user === null ? null : (int) config('session.lifetime') * 60),
            // The name of the account's role, as the navigation shows it under the name.
            'role' => $user?->roles()->value('name'),
            'permissions' => Permission::values($granted),
            'version' => AddVersionHeader::running(),
            // The host passkeys are bound to (task 11): the page explains a
            // mismatch when it is opened under another address (lib/passkeys.ts).
            'passkeys' => ['rp_id' => (string) config('passkeys.relying_party_id')],
            // The live interface (task 22): the app key of Reverb, which is public by design (it names the app to the
            // WebSocket; the secret signs the server's own calls and never leaves it). The socket opens on the host the
            // page was opened under, path /app (docker/Caddyfile forwards it). Null without Reverb: the pages poll.
            'live' => $user === null ? null : $this->live(),
            // The newest published release, for the operator's "About"
            // dialog only. Optional: loaded by the dialog with a partial
            // reload, never with a page (App\Updates\ReleaseCheck).
            'release' => Inertia::optional(fn () => $audience === Audience::Operator
                ? app(ReleaseCheck::class)->latest()
                : null),
            'ui' => [
                // The operator's default theme (general settings); the client follows it until the person chooses.
                'themeDefault' => app(SettingsRegistry::class)->value(SettingKey::DefaultTheme),
                'collapsed' => $user !== null ? CollapsibleSection::known($user->ui_collapsed ?? []) : [],
            ],
        ];
    }

    /**
     * @return array{key: string, stamp: int}|null
     */
    private function live(): ?array
    {
        $key = config('broadcasting.connections.reverb.key');

        if (config('broadcasting.default') !== 'reverb' || ! is_string($key) || $key === '') {
            return null;
        }

        return ['key' => $key, 'stamp' => LiveStamp::current()];
    }

    /**
     * @return array<string, string>
     */
    private function translations(string $locale): array
    {
        /** @var array<string, string> $lines */
        $lines = app('translator')->getLoader()->load($locale, '*', '*');

        return $lines;
    }
}
