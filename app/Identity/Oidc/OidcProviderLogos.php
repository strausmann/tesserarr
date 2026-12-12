<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * The logos of the OIDC providers (operator ruling 08.12.2026): uploaded by
 * an operator, kept in the database (`oidc_provider_logos`) and served by
 * Tesserarr itself (OidcLogoController), so the sign-in page loads nothing
 * from another site.
 *
 * - Only PNG, JPEG and WebP, recognised by their content: the type the
 *   browser claims and the file name count for nothing. getimagesize() must
 *   read the image and the size must be 1 to 1024 pixels each way. fileinfo
 *   must name the same type: a second opinion on the content. The tests
 *   cannot tell it apart from getimagesize() (every disguised file they send
 *   fails there first); it stays as a second reader with its own parser.
 * - No SVG: it is a document that can carry script and links. Safe only
 *   after a sanitiser, and the sign-in page is no place to trust one.
 * - At most MAX_BYTES; the route has a body limit just above it
 *   (LimitRequestBody), so a larger body is not even read.
 * - Addressed by its SHA-256: the address is made by the server, never from
 *   a name, and a new logo has a new one (the old address answers 404).
 *
 * The bytes travel as base64 into and out of the bytea column: PDO would
 * otherwise bind them as text, which PostgreSQL refuses for invalid UTF-8.
 */
final class OidcProviderLogos
{
    public const MAX_BYTES = 262_144;

    public const MAX_PIXELS = 1024;

    /** The request body limit of the routes that take a logo: the logo plus the other fields. */
    public const BODY_LIMIT = self::MAX_BYTES + 16_384;

    /** getimagesize() type => [content type, file extension]. */
    private const TYPES = [
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * The bytes and the content type of $file, when it is a logo Tesserarr takes.
     *
     * @return array{bytes: string, type: string}
     *
     * @throws ValidationException under the field `logo`
     */
    public static function read(UploadedFile $file): array
    {
        $size = $file->getSize();
        if (! $file->isValid() || $size === false || $size > self::MAX_BYTES) {
            throw ValidationException::withMessages(['logo' => __($file->isValid() ? 'oidc.logo.too_large' : 'oidc.logo.type')]);
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['logo' => __('oidc.logo.too_large')]);
        }

        $image = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $type = is_array($image) ? (self::TYPES[$image[2]] ?? null) : null;
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_array($image) || $type === null || $sniffed !== $type[0]
            || $image[0] < 1 || $image[1] < 1 || $image[0] > self::MAX_PIXELS || $image[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['logo' => __('oidc.logo.type')]);
        }

        return ['bytes' => $bytes, 'type' => $type[0]];
    }

    /** Stores $bytes as the logo of $provider (replacing one it had). */
    public function put(OidcProvider $provider, string $bytes, string $type): void
    {
        $this->db->statement(<<<'SQL'
            insert into oidc_provider_logos (oidc_provider_id, content, content_type, sha256, created_at, updated_at)
            values (?, decode(?, 'base64'), ?, ?, now(), now())
            on conflict (oidc_provider_id) do update
                set content = excluded.content, content_type = excluded.content_type, sha256 = excluded.sha256, updated_at = now()
            SQL, [$provider->getKey(), base64_encode($bytes), $type, hash('sha256', $bytes)]);
    }

    public function remove(OidcProvider $provider): bool
    {
        return $this->db->table('oidc_provider_logos')->where('oidc_provider_id', $provider->getKey())->delete() > 0;
    }

    /**
     * The logo with the SHA-256 $hash: bytes, content type, file extension.
     *
     * @return array{bytes: string, type: string, extension: string}|null
     */
    public function find(string $hash): ?array
    {
        $row = $this->db->table('oidc_provider_logos')->where('sha256', $hash)
            ->selectRaw("encode(content, 'base64') as content, content_type")->first();
        if ($row === null) {
            return null;
        }
        $extension = 'bin';
        foreach (self::TYPES as [$type, $ext]) {
            if ($type === $row->content_type) {
                $extension = $ext;
            }
        }

        return ['bytes' => (string) base64_decode((string) $row->content, true), 'type' => (string) $row->content_type, 'extension' => $extension];
    }

    /**
     * The address of each provider's logo, by provider id.
     *
     * @return array<int, string>
     */
    public function urls(): array
    {
        return $this->db->table('oidc_provider_logos')->pluck('sha256', 'oidc_provider_id')
            ->mapWithKeys(fn ($hash, $id) => [(int) $id => self::url((string) $hash)])->all();
    }

    /** The address of the logo with $hash, on this server (relative). */
    public static function url(string $hash): string
    {
        return route('oidc.logo', ['hash' => $hash], false);
    }
}
