<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;

/**
 * The parts of a PGP/MIME message (RFC 3156 §4): the outer
 * multipart/encrypted with protocol="application/pgp-encrypted", its control
 * part ("Version: 1") and the armored OpenPGP message. Symfony Mime has no
 * part for them, so these few lines describe them.
 */
final class PgpMimePart extends AbstractPart
{
    private function __construct(
        private readonly string $type,
        private readonly string $subtype,
        private readonly string $body,
    ) {
        parent::__construct();
    }

    public static function control(): self
    {
        return new self('application', 'pgp-encrypted', "Version: 1\r\n");
    }

    public static function payload(string $armored): self
    {
        return new self('application', 'octet-stream', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $armored)."\r\n");
    }

    public static function encrypted(self $control, self $payload): AbstractMultipartPart
    {
        return new class($control, $payload) extends AbstractMultipartPart
        {
            public function getMediaSubtype(): string
            {
                return 'encrypted';
            }

            public function getPreparedHeaders(): Headers
            {
                $headers = parent::getPreparedHeaders();
                $headers->setHeaderParameter('Content-Type', 'protocol', 'application/pgp-encrypted');

                return $headers;
            }
        };
    }

    public function bodyToString(): string
    {
        return $this->body;
    }

    /** @return iterable<string> */
    public function bodyToIterable(): iterable
    {
        yield $this->body;
    }

    public function getMediaType(): string
    {
        return $this->type;
    }

    public function getMediaSubtype(): string
    {
        return $this->subtype;
    }

    public function getPreparedHeaders(): Headers
    {
        $headers = parent::getPreparedHeaders();
        $headers->addTextHeader('Content-Transfer-Encoding', '7bit');
        if ($this->subtype === 'octet-stream') {
            $headers->addParameterizedHeader('Content-Disposition', 'inline', ['filename' => 'encrypted.asc']);
        }

        return $headers;
    }
}
