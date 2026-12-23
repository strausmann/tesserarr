<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reads the stored sessions the way the application does and searches what
 * is inside, not only how it is stored. A session the table holds as Base64
 * of an encrypted payload cannot be found by a text search; the person who
 * reads the session (the application, with the key) can. Validation puts the
 * input of a failed request into the session (`_old_input`), so the question
 * is what a session says once it is decoded.
 *
 * The steps are those of Illuminate\Session\DatabaseSessionHandler and
 * EncryptedStore: Base64 of the stored text, decrypted with the application
 * key when the session is encrypted, then the session array (JSON or PHP
 * serialisation, `session.serialization`).
 */
final class SessionDecoder
{
    /**
     * Where $needle sits in a decoded session, as "session <id>: <path>". Every
     * session in the table must decode, or this throws: a session that cannot
     * be read cannot be cleared.
     *
     * @return list<string>
     */
    public static function find(string $needle): array
    {
        $hits = [];
        foreach (self::sessions() as $id => $data) {
            foreach (self::walk($data, '') as $path => $value) {
                if ($needle !== '' && (stripos($path, $needle) !== false || stripos($value, $needle) !== false
                    || stripos(rawurldecode($value), $needle) !== false)) {
                    $hits[] = 'session '.substr($id, 0, 8).': '.$path;
                }
            }
        }

        return $hits;
    }

    /**
     * Every stored session, decoded.
     *
     * @return array<string, array<mixed>> session id => the session array
     */
    public static function sessions(): array
    {
        $sessions = [];
        foreach (DB::table('sessions')->get(['id', 'payload']) as $row) {
            $sessions[(string) $row->id] = self::decode((string) $row->payload, (string) $row->id);
        }

        return $sessions;
    }

    /** @return array<mixed> */
    private static function decode(string $payload, string $id): array
    {
        $text = base64_decode($payload, true);
        if ($text === false) {
            throw new RuntimeException("Session {$id} is not Base64: the store changed, and this decoder has to follow.");
        }

        // EncryptedStore decrypts with the default (the encrypter unserialises what it serialised).
        if (config('session.encrypt')) {
            try {
                $text = (string) app('encrypter')->decrypt($text);
            } catch (DecryptException) {
                // An unencrypted session in an encrypted store: readable as it is (the Base64 search finds it too).
            }
        }

        $data = json_decode($text, true);
        if (! is_array($data)) {
            $data = @unserialize($text, ['allowed_classes' => false]);
        }
        if (! is_array($data)) {
            throw new RuntimeException("Session {$id} does not decode into a session array.");
        }

        return $data;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, string> path => text of every leaf, keys included in the path
     */
    private static function walk(array $data, string $prefix): array
    {
        $leaves = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $leaves += self::walk($value, $path);
            } elseif (is_scalar($value)) {
                $leaves[$path] = (string) $value;
            }
        }

        return $leaves;
    }
}
