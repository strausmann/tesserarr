<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PDOException;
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
 * A record that carries a database error (in the context, or among the previous
 * ones of an exception there) also loses the values of the statement, in every
 * text of it. A record without one is left as written: a request that names
 * "SQLSTATE" must not shorten its own line in the access log.
 *
 * Put on every channel by RedactingTap (config/logging.php).
 */
final class RedactEmailsProcessor implements ProcessorInterface
{
    public const REPLACEMENT = '[email]';

    private const MAX_PREVIOUS = 10;

    public function __invoke(LogRecord $record): LogRecord
    {
        $database = self::databaseMessages([$record->context, $record->extra]);

        /** @var array<mixed> $context */
        $context = self::value($record->context, $database);
        /** @var array<mixed> $extra */
        $extra = self::value($record->extra, $database);

        return $record->with(
            message: self::text($record->message, $database),
            context: $context,
            extra: $extra,
        );
    }

    /**
     * An exception as text for a store of its own (failed jobs), cleaned as in the log: "class: message in
     * file:line" first, as a thrown one prints itself, then the trace without arguments and the previous ones.
     */
    public static function describe(Throwable $e): string
    {
        $record = (new self)(new LogRecord(new DateTimeImmutable, 'failed_jobs', Level::Error, '', ['exception' => $e]));

        $parts = [];
        for ($entry = $record->context['exception'] ?? null; is_array($entry); $entry = $entry['previous']) {
            $parts[] = sprintf('%s: %s (code %s) in %s:%d', $entry['class'], $entry['message'], $entry['code'], $entry['file'], $entry['line'])
                .(isset($entry['sql']) ? "\nStatement: ".$entry['sql'] : '')
                ."\nStack trace:\n".implode("\n", $entry['trace']);
        }

        return implode("\n\nPrevious: ", $parts);
    }

    /**
     * The message of every database error in $values, and what is logged in its place; null without one.
     *
     * @param  array<mixed>  $values
     * @return array<string, string>|null
     */
    private static function databaseMessages(array $values): ?array
    {
        $messages = null;
        array_walk_recursive($values, static function (mixed $value) use (&$messages): void {
            for ($depth = 0; $value instanceof Throwable && $depth <= self::MAX_PREVIOUS; $depth++, $value = $value->getPrevious()) {
                if ($value instanceof QueryException || $value instanceof PDOException) {
                    $messages ??= [];
                    if ($value->getMessage() !== '') {
                        $messages[$value->getMessage()] = self::databaseMessage($value);
                    }
                }
            }
        });

        return $messages;
    }

    /**
     * What is logged of a database error. The message of a QueryException carries the statement with its values,
     * so it is made from the error of the driver underneath and never from the message itself.
     */
    private static function databaseMessage(QueryException|PDOException $e): string
    {
        if ($e instanceof QueryException) {
            $driver = $e->getPrevious();

            return $driver === null ? 'database error' : self::driverMessage($driver->getMessage());
        }

        return self::driverMessage($e->getMessage());
    }

    /** The first line only: PostgreSQL repeats values in the lines after it (DETAIL). */
    private static function driverMessage(string $message): string
    {
        return self::withoutStatementValues(substr($message, 0, strcspn($message, "\n")));
    }

    /**
     * Cuts what a text says about a statement: from "(Connection: …, SQL: …" on, and after the first line that
     * holds the SQLSTATE. A data error (class 22) quotes the value in that line, so only its code is kept.
     */
    private static function withoutStatementValues(string $text): string
    {
        if (preg_match('/ \(Connection: [^\n]*?SQL: /', $text, $found, PREG_OFFSET_CAPTURE) === 1) {
            $text = substr($text, 0, $found[0][1]);
        }
        if (preg_match('/SQLSTATE\[\w+\]/', $text, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return $text;
        }
        [$state, $at] = $found[0];
        if (str_starts_with($state, 'SQLSTATE[22')) {
            return substr($text, 0, $at).$state;
        }

        return substr($text, 0, $at + strcspn($text, "\n", $at));
    }

    /** @param array<string, string>|null $database */
    private static function value(mixed $value, ?array $database, int $depth = 0): mixed
    {
        return match (true) {
            is_string($value) => self::text($value, $database),
            $value instanceof Throwable => self::exception($value, $database),
            is_array($value) => $depth > 16 ? '[…]' : array_map(fn (mixed $v) => self::value($v, $database, $depth + 1), $value),
            $value instanceof Stringable => self::text((string) $value, $database),
            $value instanceof \UnitEnum => $value instanceof \BackedEnum ? $value->value : $value->name,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            // A model, a DTO: its JSON form, redacted like an array.
            $value instanceof \JsonSerializable => $depth > 16 ? '[…]' : self::value($value->jsonSerialize(), $database, $depth + 1),
            // Any other object could carry an address in a property the
            // formatter would print: only its class is kept.
            is_object($value) => '[object '.$value::class.']',
            default => $value,
        };
    }

    /** @param array<string, string>|null $database */
    private static function text(string $text, ?array $database): string
    {
        if ($database !== null) {
            // The whole messages first (a wrapping exception repeats them), then whatever is left of a cut one.
            $text = self::withoutStatementValues($database === [] ? $text : strtr($text, $database));
        }

        return EmailNormalizer::redact($text, self::REPLACEMENT);
    }

    /**
     * @param  array<string, string>|null  $database
     * @return array<string, mixed>
     */
    private static function exception(Throwable $e, ?array $database, int $depth = 0): array
    {
        $previous = $e->getPrevious();

        return [
            'class' => $e::class,
            'code' => $e->getCode(),
            'message' => $e instanceof QueryException ? self::text(self::databaseMessage($e), $database) : self::text($e->getMessage(), $database),
            // The statement with its placeholders, never its values.
            ...($e instanceof QueryException ? ['sql' => self::text($e->getSql(), null)] : []),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'previous' => $previous === null || $depth >= self::MAX_PREVIOUS ? null : self::exception($previous, $database, $depth + 1),
            'trace' => array_map(
                fn (array $frame) => isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal]',
                $e->getTrace(),
            ),
        ];
    }
}
