<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Exceptions;

/**
 * The record of the sends that began (SendLedger) could not be made or read, so the client cannot tell a first attempt
 * from a later one. It sends nothing rather than guess; another attempt tries again. Nothing of the failure is kept:
 * the text of a database or cache error may hold a statement.
 */
final class JmapLedgerUnavailable extends JmapException
{
    public function __construct()
    {
        parent::__construct('ledger_unavailable', 'The record of the sends that began could not be made or read; nothing was sent.');
    }
}
