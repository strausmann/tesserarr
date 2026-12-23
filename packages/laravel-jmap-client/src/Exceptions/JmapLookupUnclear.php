<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * An earlier attempt may have sent the message, and the look for it did not
 * come to an answer (the server failed, the folder changed while it was read,
 * more messages than are read). Nothing was sent in this attempt, so another
 * attempt may try the look again; the last one turns it into
 * SubmissionUnknown.
 */
final class JmapLookupUnclear extends JmapException
{
    public function __construct(string $step)
    {
        parent::__construct('lookup_unclear', sprintf('The JMAP server gave no clear answer to %s; nothing was sent in this attempt.', $step));
    }
}
