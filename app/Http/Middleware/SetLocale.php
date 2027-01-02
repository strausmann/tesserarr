<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chooses the language of the interface for this request: the language of the
 * signed-in user's profile, else the best match of the browser's
 * Accept-Language (de-CH counts as de), else the default language of the
 * instance (general setting locale.default, English until it is set).
 *
 * The locale is set per request here, the only place it may be set
 * (CONTRIBUTING.md, "Worker-safe code"); Octane resets it after the request.
 * The same value goes to the page as the Inertia prop `locale`
 * (HandleInertiaRequests), so server and client never disagree.
 */
final class SetLocale
{
    /** The languages of lang/*.json, the first is the fallback. */
    public const SUPPORTED = ['en', 'de'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    /** The language a guest chose on the sign-in page (DE / EN, task 11). */
    public const COOKIE = 'tesserarr_locale';

    /** Request attribute: the language of this request is chosen. */
    private const CHOSEN = 'locale.chosen';

    public function handle(Request $request, Closure $next): Response
    {
        $chosen = $request->query('lang');
        if (is_string($chosen) && in_array($chosen, self::SUPPORTED, true) && ! $request->user() instanceof User) {
            Cookie::queue(self::COOKIE, $chosen, 60 * 24 * 365);
            $request->cookies->set(self::COOKIE, $chosen);
        }

        App::setLocale(self::resolve($request));
        $request->attributes->set(self::CHOSEN, true);

        return $next($request);
    }

    /**
     * For an answer made before this middleware ran (a 419, a route that does not exist, the maintenance page): the
     * language of the guest's cookie, else of the browser. No account and no setting is read, so it also works when the
     * database is what failed. The API of other programs (tokens and satellites) is left in English.
     */
    public static function chooseForRefusal(Request $request): void
    {
        if ($request->attributes->has(self::CHOSEN) || ($request->is('api/*') && ! $request->is('api/v1/app/*'))) {
            return;
        }
        $language = self::ofSealedCookie($request) ?? self::ofRequest($request);
        if ($language !== null) {
            App::setLocale($language);
        }
    }

    public static function resolve(Request $request): string
    {
        $user = $request->user();
        if ($user instanceof User && in_array($user->locale, self::SUPPORTED, true)) {
            return $user->locale;
        }

        return self::ofBrowser($request);
    }

    /** The language without an account: asking for the user would sign one in from "remember me". */
    public static function ofBrowser(Request $request): string
    {
        $asked = self::ofRequest($request);
        if ($asked !== null) {
            return $asked;
        }

        $default = app(SettingsRegistry::class)->value(SettingKey::DefaultLocale);

        return in_array($default, self::SUPPORTED, true) ? (string) $default : self::SUPPORTED[0];
    }

    /**
     * The guest's cookie as the browser sent it, where EncryptCookies has not opened it (no route, no such method). One
     * that does not open, or was sealed for another name, says nothing.
     */
    private static function ofSealedCookie(Request $request): ?string
    {
        $sealed = $request->cookies->get(self::COOKIE);
        if (! is_string($sealed) || in_array($sealed, self::SUPPORTED, true)) {
            return null;
        }
        try {
            $value = CookieValuePrefix::validate(self::COOKIE, (string) Crypt::decrypt($sealed, false), Crypt::getAllKeys());
        } catch (DecryptException) {
            return null;
        }

        return in_array($value, self::SUPPORTED, true) ? $value : null;
    }

    /** What the request itself says: the guest's cookie, else Accept-Language. */
    private static function ofRequest(Request $request): ?string
    {
        // What a guest chose with the language links of the sign-in page.
        $cookie = $request->cookies->get(self::COOKIE);
        if (is_string($cookie) && in_array($cookie, self::SUPPORTED, true)) {
            return $cookie;
        }

        // The language a browser asks for, when it names one of ours
        // (Symfony matches de_CH to de).
        foreach ($request->getLanguages() as $asked) {
            $language = strtolower(substr($asked, 0, 2));
            if (in_array($language, self::SUPPORTED, true)) {
                return $language;
            }
        }

        return null;
    }
}
