<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use App\Connections\ConnectionAddress;
use App\Connections\InvalidConnectionAddress;

/**
 * What the satellite is told by its environment (config/tesserarr.php,
 * `satellite`), checked once at start. A refusal names the setting and never
 * repeats its value: the token, a path or an address stays out of logs and
 * the terminal.
 *
 * - The central address is https. Plain http only for a literal loopback address (127.0.0.0/8 or ::1)
 *   (development, tests): a token never crosses a network in the clear.
 * - The token comes from TESSERARR_SATELLITE_TOKEN_FILE (a Docker secret,
 *   recommended) or from TESSERARR_SATELLITE_TOKEN, not both; it holds no
 *   whitespace (it ends up in a header).
 * - The key of the Syncthing next to the satellite (task 19) comes from
 *   TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE (a Docker secret) or
 *   TESSERARR_SATELLITE_SYNCTHING_API_KEY, not both; it is optional (without it
 *   the Syncthing check answers "unauthorized"). It never leaves the satellite.
 * - TESSERARR_SATELLITE_SYNCTHING_URL is the one address the Syncthing key may be sent to. The central
 *   instance names an address in each job; one of another origin is refused. Without it no check runs.
 * - TESSERARR_CENTRAL_CA_FILE adds a CA for a central instance with its own
 *   one. Certificate checking is not a setting.
 */
final readonly class AgentSettings
{
    private function __construct(
        public string $centralUrl,
        public string $token,
        public ?string $caFile,
        public LocalRoots $roots,
        public string $healthFile,
        public ?string $syncthingKey = null,
        public ?string $syncthingUrl = null,
    ) {}

    /**
     * @param  array<string, mixed>  $config  config('tesserarr.satellite')
     *
     * @throws SatelliteMisconfigured
     */
    public static function fromConfig(array $config): self
    {
        $healthFile = self::text($config['health_file'] ?? null) ?? '/tmp/tesserarr-satellite-ok';

        return new self(
            self::centralUrl(self::text($config['central_url'] ?? null)),
            self::token(self::text($config['token'] ?? null), self::text($config['token_file'] ?? null)),
            self::caFile(self::text($config['ca_file'] ?? null)),
            LocalRoots::parse(self::text($config['roots'] ?? null)),
            $healthFile,
            self::syncthingKey(self::text($config['syncthing_api_key'] ?? null), self::text($config['syncthing_api_key_file'] ?? null)),
            self::syncthingUrl(self::text($config['syncthing_url'] ?? null)),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function centralUrl(?string $url): string
    {
        if ($url === null) {
            throw new SatelliteMisconfigured('TESSERARR_CENTRAL_URL is not set.');
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;

        if (! is_array($parts) || $host === null || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new SatelliteMisconfigured('TESSERARR_CENTRAL_URL must be an address like https://host, without credentials, query or fragment.');
        }

        // A literal loopback address only: the name "localhost" is resolved by the machine's
        // hosts file and could point elsewhere.
        $literal = trim($host, '[]');
        $loopback = (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($literal, '127.'))
            || (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && inet_pton($literal) === inet_pton('::1'));
        if ($scheme !== 'https' && ! ($scheme === 'http' && $loopback)) {
            throw new SatelliteMisconfigured('TESSERARR_CENTRAL_URL must use https (http only for a loopback address).');
        }

        return rtrim($url, '/');
    }

    private static function token(?string $token, ?string $file): string
    {
        if ($token !== null && $file !== null) {
            throw new SatelliteMisconfigured('Set TESSERARR_SATELLITE_TOKEN or TESSERARR_SATELLITE_TOKEN_FILE, not both.');
        }

        if ($file !== null) {
            $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
            if ($content === false) {
                throw new SatelliteMisconfigured('TESSERARR_SATELLITE_TOKEN_FILE cannot be read.');
            }
            $token = self::text($content);
        }

        if ($token === null) {
            throw new SatelliteMisconfigured('No satellite token: set TESSERARR_SATELLITE_TOKEN_FILE (or TESSERARR_SATELLITE_TOKEN).');
        }
        if (preg_match('/^[\x21-\x7E]+$/', $token) !== 1) {
            throw new SatelliteMisconfigured('The satellite token holds a character that cannot be part of a token.');
        }

        return $token;
    }

    private static function syncthingKey(?string $key, ?string $file): ?string
    {
        if ($key !== null && $file !== null) {
            throw new SatelliteMisconfigured('Set TESSERARR_SATELLITE_SYNCTHING_API_KEY or TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE, not both.');
        }
        if ($file !== null) {
            $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
            if ($content === false) {
                throw new SatelliteMisconfigured('TESSERARR_SATELLITE_SYNCTHING_API_KEY_FILE cannot be read.');
            }
            $key = self::text($content);
        }
        if ($key !== null && preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            throw new SatelliteMisconfigured('The Syncthing key of the satellite holds a character that cannot be part of a key.');
        }

        return $key;
    }

    private static function syncthingUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        try {
            return ConnectionAddress::parse($url);
        } catch (InvalidConnectionAddress) {
            throw new SatelliteMisconfigured('TESSERARR_SATELLITE_SYNCTHING_URL is not an http or https address with a host.');
        }
    }

    private static function caFile(?string $file): ?string
    {
        if ($file !== null && (! is_file($file) || ! is_readable($file))) {
            throw new SatelliteMisconfigured('TESSERARR_CENTRAL_CA_FILE cannot be read.');
        }

        return $file;
    }
}
