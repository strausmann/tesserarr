<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Mfa\EnableTwoFactorWithoutFortifyCodes;
use App\Models\User;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * The QR code and the key of the secret being set up (task 12, review round
 * 1): in place of Fortify's controllers, which read the confirmed secret.
 * Here it is the pending secret of a new app or the unconfirmed secret of a
 * first one; a confirmed app's secret is never shown again (404). The label
 * in the authenticator app is the username. Answers are kept by no cache;
 * the secret travels in a JSON answer, never in the page state of the
 * interface (browser history).
 */
#[SelfService]
final class TotpSetupController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticationProvider $provider) {}

    public function qrCode(#[CurrentUser] User $user): JsonResponse
    {
        $url = $this->url($user);
        $svg = (new Writer(new ImageRenderer(
            new RendererStyle(192, 0, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(45, 55, 72))),
            new SvgImageBackEnd,
        )))->writeString($url);

        return $this->private(['svg' => trim(substr($svg, (int) strpos($svg, "\n") + 1)), 'url' => $url]);
    }

    public function secretKey(#[CurrentUser] User $user): JsonResponse
    {
        return $this->private(['secretKey' => $this->secret($user)]);
    }

    private function url(User $user): string
    {
        return $this->provider->qrCodeUrl((string) config('app.name'), (string) $user->username, $this->secret($user));
    }

    private function secret(User $user): string
    {
        $secret = EnableTwoFactorWithoutFortifyCodes::setupSecret($user);
        abort_if($secret === null, 404);

        return (string) Fortify::currentEncrypter()->decrypt($secret);
    }

    /** @param  array<string, string>  $body */
    private function private(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
