<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use Illuminate\Auth\Access\AuthorizationException;

/** The search over a whole share is for those who keep the rules (grants.manage). */
final class SearchNotAllowed extends AuthorizationException
{
    public function __construct()
    {
        parent::__construct('Searching a whole media share needs grants.manage.');
    }
}
