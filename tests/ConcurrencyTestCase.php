<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Base of tests/Concurrency and tests/Privacy (DatabaseTruncation: child
 * processes, a queue worker, see the plain-text sweep). The audit log refuses
 * TRUNCATE (trigger audit_entries_no_truncate), so it is left out of the
 * truncation; its rows do not take part in the races.
 *
 * The rows the children committed would stay behind for the next suite (feature tests count audit entries of their
 * own). So after the last test of a class the database counts as not migrated: the next class that refreshes it
 * migrates afresh and starts without them. Nothing of the audit log's protection is touched.
 */
abstract class ConcurrencyTestCase extends TestCase
{
    /** @var list<string> */
    protected $exceptTables = ['audit_entries'];

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;

        parent::tearDownAfterClass();
    }
}
