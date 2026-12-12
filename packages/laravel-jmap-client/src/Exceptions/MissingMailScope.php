<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The account may not send. Stalwart drops a capability from `using` that the
 * token has no scope for and then answers `unknownMethod`, without a word
 * about the scope; a session without the submission capability is the same
 * situation. The fix is to sign in again with the scope
 * urn:ietf:params:oauth:scope:mail (or an app password that may send).
 */
final class MissingMailScope extends JmapException
{
    public const SCOPE = 'urn:ietf:params:oauth:scope:mail';

    public function __construct()
    {
        parent::__construct('missing_mail_scope', 'The JMAP account may not send mail: sign in again with the scope '.self::SCOPE.'.');
    }
}
