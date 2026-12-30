<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

/** A mail of the application: it knows whether it goes out encrypted (ComposesAppMail). */
interface EncryptableMail
{
    public function isEncrypted(): bool;

    /**
     * Queued after the transaction (Queueable).
     *
     * @return $this
     */
    public function afterCommit();
}
