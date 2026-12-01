<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Privacy\EncryptedPii;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Strausmann\JmapClient\Auth\AuthorizationServer;
use Strausmann\JmapClient\Auth\TokenSet;

/**
 * The sending account the operator set up (task 10a): one row, id 1. The
 * addresses, user names, passwords, tokens and a sign-in in progress are
 * encrypted with the key for personal data (EncryptedPii) and hidden from
 * serialisation; the settings page names them as "set" only.
 *
 * @property int $id
 * @property string|null $transport smtp|jmap
 * @property string $state unconfigured|ready|signin_pending|reauth_required
 * @property string|null $from_address
 * @property string|null $from_name
 * @property string|null $smtp_host
 * @property int|null $smtp_port
 * @property string|null $smtp_encryption tls (implicit), starttls (required) or auto (STARTTLS when offered)
 * @property string|null $smtp_username
 * @property string|null $smtp_password
 * @property string|null $jmap_session_url
 * @property string|null $jmap_auth oauth|token|password
 * @property string|null $jmap_username
 * @property string|null $jmap_secret
 * @property string|null $oauth_issuer
 * @property array<string, mixed>|null $oauth_metadata
 * @property string|null $oauth_client_id
 * @property string|null $oauth_access_token
 * @property string|null $oauth_refresh_token
 * @property CarbonImmutable|null $oauth_expires_at
 * @property string|null $oauth_pending
 * @property int|null $updated_by
 */
#[Hidden(self::SECRETS)]
final class MailAccount extends Model
{
    public const SMTP = 'smtp';

    public const JMAP = 'jmap';

    public const UNCONFIGURED = 'unconfigured';

    public const READY = 'ready';

    public const SIGNIN_PENDING = 'signin_pending';

    public const REAUTH_REQUIRED = 'reauth_required';

    /** The columns with secrets or addresses: encrypted, hidden, never in a page prop. */
    public const SECRETS = [
        'from_address', 'smtp_username', 'smtp_password', 'jmap_username', 'jmap_secret',
        'oauth_access_token', 'oauth_refresh_token', 'oauth_pending',
    ];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            ...array_fill_keys(self::SECRETS, EncryptedPii::class),
            'smtp_port' => 'integer',
            'oauth_metadata' => 'array',
            'oauth_expires_at' => 'immutable_datetime',
        ];
    }

    /** The account, or a new unsaved one with nothing set. */
    public static function current(): self
    {
        return self::query()->find(1) ?? (new self)->forceFill(['id' => 1, 'state' => self::UNCONFIGURED]);
    }

    public function isReady(): bool
    {
        return $this->state === self::READY && $this->transport !== null && $this->from_address !== null;
    }

    public function authorizationServer(): ?AuthorizationServer
    {
        return is_array($this->oauth_metadata) ? AuthorizationServer::fromArray($this->oauth_metadata) : null;
    }

    /**
     * What the stored OAuth tokens belong to: the session, the authorization
     * server, its token endpoint and the client. Two reads of the account
     * with the same grant may share tokens; a different grant may not.
     */
    public function grant(): string
    {
        return hash('sha256', json_encode([
            $this->transport, $this->jmap_session_url, $this->jmap_auth, $this->oauth_issuer,
            $this->oauth_metadata['token_endpoint'] ?? null, $this->oauth_client_id,
        ], JSON_THROW_ON_ERROR));
    }

    public function tokens(): ?TokenSet
    {
        return $this->oauth_access_token === null ? null
            : new TokenSet($this->oauth_access_token, $this->oauth_refresh_token, $this->oauth_expires_at);
    }
}
