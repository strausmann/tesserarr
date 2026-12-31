<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Syncthing;

use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\InvalidConnectionAddress;
use App\Connections\Probes\GuardedGet;
use App\Connections\TransportFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Throwable;

/**
 * Reads the folders of a Syncthing instance, read-only (P14, Connection-Edit-Syncthing.dc.html, "Ordner auf dieser
 * Instanz"): the folder list of `GET /rest/config/folders` and, per folder, `GET /rest/db/status?folder=<id>`
 * (https://docs.syncthing.net/rest/db-status-get.html). Every request goes through GuardedGet (key in the
 * `X-API-Key` header, never in the address; 5 s to connect and 10 in all; no redirect, no proxy; at most 1 MiB, counted
 * while it arrives, so also an answer that does not say how large it is).
 *
 * It reads no database and holds no state, so the satellite uses it too (job `syncthing_folders`: the key is the
 * satellite's own). The answer is read into a fixed shape: a field that is not declared is not kept, a state outside
 * the vocabulary is `unknown`, a text is cut. A failure is one class of the fixed vocabulary of
 * ProbeResult::ERROR_CLASSES, never the words of the service or of the transport (they carry the address). The key
 * is in no answer, no log line and no error text.
 *
 * A folder whose ID is longer than TEXT_MAX is left out and counted (`skipped`): cut, two IDs could become one.
 *
 * Bounds: at most MAX_FOLDERS folders, and the status calls stop after BUDGET seconds in all; the folders not asked
 * by then are listed with the state `unknown` and the answer says it is partial.
 */
final class SyncthingFolderReader
{
    public const MAX_FOLDERS = 200;

    /** What the folders may take as JSON: the satellite protocol takes 256 KiB of result, this leaves room. */
    public const MAX_BYTES = 200_000;

    /** Seconds the per-folder status calls may take together; the list itself has the 10 s of GuardedGet. */
    public const BUDGET = 15;

    /** What a folder can be doing; anything else Syncthing says becomes `unknown`. */
    public const STATES = ['idle', 'scanning', 'syncing', 'waiting', 'error', 'paused', 'unknown'];

    private const WAITING = ['scan-waiting', 'sync-waiting', 'sync-preparing', 'clean-waiting', 'cleaning', 'scan-preparing'];

    private const TYPES = ['sendreceive', 'sendonly', 'receiveonly', 'receiveencrypted'];

    private const TEXT_MAX = 200;

    /** @param  (callable(): float)|null  $clock  seconds, for a test */
    public function __construct(private readonly mixed $clock = null) {}

    /**
     * @return array{ok: true, folders: list<array{id: string, label: string, type: string, paused: bool, state: string, problem: bool, need_bytes: int|null, pull_errors: int|null}>, partial: bool, truncated: bool, skipped: int}|array{ok: false, error_class: string}
     */
    public function read(string $baseUrl, #[SensitiveParameter] ?string $key): array
    {
        try {
            $base = ConnectionAddress::parse($baseUrl);
        } catch (InvalidConnectionAddress) {
            return ['ok' => false, 'error_class' => 'invalid_address'];
        }
        if ($key === null || $key === '') {
            return ['ok' => false, 'error_class' => 'no_key'];
        }
        $header = [ConnectionKind::Syncthing->keyHeader() => $key];

        $list = $this->get($base.'/rest/config/folders', $header);
        if (is_string($list)) {
            return ['ok' => false, 'error_class' => $list];
        }
        if (! array_is_list($list)) {
            return ['ok' => false, 'error_class' => 'bad_response'];
        }

        $truncated = count($list) > self::MAX_FOLDERS;
        $started = $this->now();
        $partial = false;
        $folders = [];
        $bytes = 0;
        $skipped = 0;
        $seen = [];
        foreach (array_slice($list, 0, self::MAX_FOLDERS) as $entry) {
            if (is_array($entry) && self::tooLong($entry['id'] ?? null)) {
                $skipped++;

                continue;
            }
            $id = is_array($entry) ? self::clean($entry['id'] ?? null) : null;
            // The same ID twice would be one row twice (and a key twice on the page): the first one counts.
            if ($id === null || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $label = self::clean($entry['label'] ?? null) ?? $id;
            $type = is_string($entry['type'] ?? null) && in_array($entry['type'], self::TYPES, true) ? $entry['type'] : 'sendreceive';
            $paused = ($entry['paused'] ?? false) === true;

            // A request never runs past the budget: it gets what is left of it (at least half a second).
            $left = self::BUDGET - ($this->now() - $started);
            $status = null;
            if ($left > 0) {
                $status = $this->get($base.'/rest/db/status?folder='.rawurlencode((string) ($entry['id'])), $header, $left);
            }
            // A state that is not known, whatever the reason (budget spent, the call failed), makes the list partial.
            if (! is_array($status) && ! $paused) {
                $partial = true;
            }
            $folder = $this->folder($id, $label, $type, $paused, is_array($status) ? $status : null);
            // The answer of a satellite is capped by the protocol (256 KiB as JSON): stay clear of it and say so.
            $bytes += strlen((string) json_encode($folder));
            if ($bytes > self::MAX_BYTES) {
                $truncated = true;
                break;
            }
            $folders[] = $folder;
        }

        return ['ok' => true, 'folders' => $folders, 'partial' => $partial, 'truncated' => $truncated, 'skipped' => $skipped];
    }

    /**
     * @param  array<string, mixed>|null  $status  null: not asked, or the answer was not usable
     * @return array{id: string, label: string, type: string, paused: bool, state: string, problem: bool, need_bytes: int|null, pull_errors: int|null}
     */
    private function folder(string $id, string $label, string $type, bool $paused, ?array $status): array
    {
        $raw = is_string($status['state'] ?? null) ? $status['state'] : null;
        $state = match (true) {
            $paused => 'paused',
            $status === null || $raw === null => 'unknown',
            in_array($raw, ['idle', 'scanning', 'syncing', 'error'], true) => $raw,
            in_array($raw, self::WAITING, true) => 'waiting',
            default => 'unknown',
        };
        $need = $status['needBytes'] ?? null;
        $pull = $status['pullErrors'] ?? null;
        $needBytes = is_int($need) && $need >= 0 ? $need : null;
        $pullErrors = is_int($pull) && $pull >= 0 ? $pull : null;

        return [
            'id' => $id,
            'label' => $label,
            'type' => $type,
            'paused' => $paused,
            'state' => $state,
            // A paused folder was stopped on purpose; an unknown state is not an alarm, it is told as unknown.
            'problem' => $state === 'error' || ($pullErrors ?? 0) > 0,
            'need_bytes' => $needBytes,
            'pull_errors' => $pullErrors,
        ];
    }

    /**
     * @param  array<string, string>  $header
     * @return array<mixed>|string the decoded JSON array, or the class of the failure
     */
    private function get(string $url, #[SensitiveParameter] array $header, float $timeout = GuardedGet::TIMEOUT): array|string
    {
        try {
            $response = GuardedGet::send($url, $header, $timeout);
        } catch (ConnectionException $e) {
            return TransportFailure::classOf($e);
        } catch (Throwable) {
            return 'bad_response';
        }

        return $this->decode($response);
    }

    /** @return array<mixed>|string */
    private function decode(Response $response): array|string
    {
        $status = $response->status();

        return match (true) {
            $status === 401 => 'unauthorized',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 502 || $status === 503 || $status === 504 => 'bad_gateway',
            $status >= 300 && $status < 400 => 'redirected',
            $status < 200 || $status >= 300 => 'bad_status',
            default => is_array($body = $response->json()) ? $body : 'bad_response',
        };
    }

    /** A text of a service, cleaned: no control or bidi characters, cut to TEXT_MAX; null when nothing is left. */
    public static function clean(mixed $value): ?string
    {
        $clean = self::visible($value);

        return $clean === null ? null : mb_substr($clean, 0, self::TEXT_MAX);
    }

    /** Whether clean() would cut this text. */
    public static function tooLong(mixed $value): bool
    {
        return mb_strlen(self::visible($value) ?? '') > self::TEXT_MAX;
    }

    private static function visible(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $clean = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);

        return is_string($clean) && $clean !== '' ? $clean : null;
    }

    private function now(): float
    {
        return is_callable($this->clock) ? (float) ($this->clock)() : microtime(true);
    }
}
