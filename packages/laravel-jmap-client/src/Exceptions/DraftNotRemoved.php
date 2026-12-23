<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The server refused to submit the message, and the draft the client had
 * imported for it could not be destroyed (RFC 8621 §4.6): it stays in the
 * Drafts folder of the sending account, with whatever the message holds (an
 * invitation link, in plain text for a recipient without a key).
 *
 * $retrySafe is true when the next attempt can find the draft by its
 * Message-ID and deal with it; false when the account cannot be asked, and
 * the draft has to be removed by hand.
 */
final class DraftNotRemoved extends JmapException
{
    /** The error type of the refusal (RFC 8621 §7.5), cleaned: the operator sees why the mail was refused as well. */
    public readonly string $refusal;

    public function __construct(public readonly bool $retrySafe, string $refusal = 'unknown')
    {
        $this->refusal = preg_match('/\A[A-Za-z]{1,40}\z/', $refusal) === 1 ? $refusal : 'unknown';
        parent::__construct('draft_not_removed', sprintf('The JMAP server refused the message (%s) and the imported draft could not be removed from the Drafts folder.', $this->refusal));
    }
}
