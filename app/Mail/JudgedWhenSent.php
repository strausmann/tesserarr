<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

/**
 * A mail whose own send() applies `mail.without_key`, so that every outcome of
 * it is in the audit log: OutgoingMail::queueWithin() queues it without asking.
 */
interface JudgedWhenSent extends EncryptableMail {}
