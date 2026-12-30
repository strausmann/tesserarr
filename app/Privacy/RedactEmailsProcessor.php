<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Stringable;
use Throwable;

/**
 * Keeps addresses out of every log: replaces each address (EmailNormalizer::
 * PATTERN, "%40" included) in the message, the context and the extra fields,
 * at every depth, by "[email]". An object in the context becomes text (a
 * Stringable), its JSON form (JsonSerializable), its value (an enum), a date,
 * or its class name only.
 *
 * An exception in the context is replaced by a redacted description before a
 * formatter sees it: Laravel hands the exception over as an object in
 * context['exception'], and the formatter would print its message, the
 * messages of the previous exceptions and the arguments of the trace. The
 * description has class, code, the redacted message, file, line, the
 * previous exception (the same way) and the trace as "file:line" only, with
 * no arguments. The image sets zend.exception_ignore_args as well (task 1).
 *
 * Put on every channel by RedactingTap (config/logging.php).
 */
final class RedactEmailsProcessor implements ProcessorInterface
{
    public const REPLACEMENT = '[email]';

    private const MAX_PREVIOUS = 10;

    public function __invoke(LogRecord $record): LogRecord
    {
        /** @var array<mixed> $context */
        $context = self::value($record->context);
        /** @var array<mixed> $extra */
        $extra = self::value($record->extra);

        return $record->with(
            message: self::text($record->message),
            context: $context,
            extra: $extra,
        );
    }

    private static function value(mixed $value, int $depth = 0): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            $value instanceof Throwable => self::exception($value),
            is_array($value) => $depth > 16 ? '[…]' : array_map(fn (mixed $v) => self::value($v, $depth + 1), $value),
            $value instanceof Stringable => self::text((string) $value),
            $value instanceof \UnitEnum => $value instanceof \BackedEnum ? $value->value : $value->name,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            // A model, a DTO: its JSON form, redacted like an array.
            $value instanceof \JsonSerializable => $depth > 16 ? '[…]' : self::value($value->jsonSerialize(), $depth + 1),
            // Any other object could carry an address in a property the
            // formatter would print: only its class is kept.
            is_object($value) => '[object '.$value::class.']',
            default => $value,
        };
    }

    private static function text(string $text): string
    {
        return EmailNormalizer::redact(self::withoutStatementValues($text), self::REPLACEMENT);
    }

    /**
     * The message of a database error carries the statement with its values (" (Connection: …, SQL: …)"), and
     * PostgreSQL repeats values in the lines after the first one (DETAIL). Both go. A data error (class 22) quotes
     * the value in its first line, so only its code is kept.
     */
    private static function withoutStatementValues(string $text): string
    {
        if (preg_match('/SQLSTATE\[\w+\]/', $text, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return $text;
        }
        [$state, $at] = $found[0];
        if (str_starts_with($state, 'SQLSTATE[22')) {
            return substr($text, 0, $at).$state;
        }
        $rest = substr($text, $at);

        $first = substr($rest, 0, strcspn($rest, "\n"));
        $connection = strpos($first, ' (Connection: ');

        return substr($text, 0, $at).($connection === false ? $first : substr($first, 0, $connection));
    }

    /** @return array<string, mixed> */
    private static function exception(Throwable $e, int $depth = 0): array
    {
        $previous = $e->getPrevious();

        return [
            'class' => $e::class,
            'code' => $e->getCode(),
            'message' => self::text($e->getMessage()),
            // The statement with its placeholders, never its values.
            ...($e instanceof QueryException ? ['sql' => self::text($e->getSql())] : []),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'previous' => $previous === null || $depth >= self::MAX_PREVIOUS ? null : self::exception($previous, $depth + 1),
            'trace' => array_map(
                fn (array $frame) => isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal]',
                $e->getTrace(),
            ),
        ];
    }
}
