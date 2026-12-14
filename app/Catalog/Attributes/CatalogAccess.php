<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog\Attributes;

use Attribute;

/**
 * Marks a controller action that shows or changes what a media share holds:
 * every such action goes through App\Catalog\GrantGate (task 21), which is the
 * one place that decides who sees which folder.
 *
 * - `reads: true` (the default): the action shows folders or counts of them.
 *   It enters the gate exactly once per request, however many folders it
 *   shows (tests/Feature/Catalog/GrantGateCallersTest.php counts that).
 * - `reads: false`: the action changes the rules or the index (grants.manage)
 *   and shows no folder of its own; the permission on the route is its guard.
 *
 * tests/Feature/Catalog/GrantGateCallersTest.php fails for a route whose
 * controller takes one of the catalogue classes and carries no attribute.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class CatalogAccess
{
    public function __construct(public bool $reads = true) {}
}
