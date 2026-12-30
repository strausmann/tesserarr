<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use App\Database\BoundedProbe;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;
use Throwable;

/**
 * The server-side steps of a restore: count who uses the database, close it,
 * create and drop databases and swap their names. All of it runs from the
 * `postgres` maintenance database, because PostgreSQL does not rename a
 * database one is connected to.
 *
 * The same connection holds the lock of tesserarr:migrate and tesserarr:restore
 * (PostgresMigrationLock): an advisory lock belongs to one database, and the
 * one being restored changes its name during the run.
 */
class DatabaseSwap
{
    /** How long one try to connect may take, so that the waiting keeps its limit. */
    private const CONNECT_SECONDS = 5;

    /** How long one try may take in all, connecting and asking. */
    private const PROBE_SECONDS = 8;

    private ?Connection $maintenance = null;

    private ?Connection $reader = null;

    private ?int $readerPid = null;

    /**
     * @param  array<string, mixed>  $connection  the configuration of the database to restore
     */
    public function __construct(private readonly array $connection) {}

    /**
     * One statement over a connection of its own, with an end also for a server
     * that connects and then stays silent (BoundedProbe). A failure is the
     * driver's PDOException: the lazy connections of Laravel would replace its
     * reason with "no reconnector available".
     */
    public function ping(): void
    {
        BoundedProbe::run(function (): void {
            $options = [PDO::ATTR_TIMEOUT => self::CONNECT_SECONDS] + (array) ($this->connection['options'] ?? []);
            app(ConnectionFactory::class)->make(['database' => 'postgres', 'options' => $options] + $this->connection, 'maintenance')
                ->getPdo()->query('select 1');
        }, self::PROBE_SECONDS);
    }

    public function database(): string
    {
        return (string) ($this->connection['database'] ?? '');
    }

    /** The name a database gets that a restore loads the backup into. */
    public function restoreName(string $stamp): string
    {
        return $this->prefix().'_restore_'.$stamp;
    }

    /** The name the database in use is kept under after a restore. */
    public function keptName(string $stamp): string
    {
        return $this->prefix().'_before_'.$stamp;
    }

    public function exists(string $name): bool
    {
        return $this->maintenance()->selectOne('select 1 as found from pg_database where datname = ?', [$name]) !== null;
    }

    /**
     * The databases a restore loaded into and never swapped in: the run was
     * stopped before its end.
     *
     * @return list<string>
     */
    public function leftovers(): array
    {
        return $this->named('_restore_');
    }

    /**
     * The databases kept by a restore.
     *
     * @return list<string>
     */
    public function kept(): array
    {
        return $this->named('_before_');
    }

    /** @return array<string, mixed> the configuration of another database on the same server */
    public function configurationFor(string $database): array
    {
        return ['database' => $database] + $this->connection;
    }

    /**
     * A read-only session on the database in use, opened before it is closed for
     * new connections, so that it can still be read afterwards. It does not
     * count as somebody using the database. Null when it cannot be opened.
     */
    public function openReader(): ?Connection
    {
        try {
            $reader = app(ConnectionFactory::class)->make($this->connection, 'restore-reader');
            $reader->statement('set session characteristics as transaction read only');
            $this->readerPid = (int) ((array) $reader->selectOne('select pg_backend_pid() as pid'))['pid'];

            return $this->reader = $reader;
        } catch (Throwable) {
            return null;
        }
    }

    /** Ends the reader; a database with a session cannot be renamed. */
    public function closeReader(): void
    {
        try {
            $this->reader?->disconnect();
        } finally {
            $this->reader = null;
        }
    }

    /** Sessions of clients on the database in use, the reader left out. */
    public function connections(): int
    {
        $row = $this->maintenance()->selectOne(
            "select count(*) as open from pg_stat_activity where datname = ? and backend_type = 'client backend' and pid <> ?",
            [$this->database(), $this->readerPid ?? 0],
        );

        return (int) ((array) $row)['open'];
    }

    public function isOpen(): bool
    {
        $row = $this->maintenance()->selectOne('select datallowconn as open from pg_database where datname = ?', [$this->database()]);

        return $row === null || (bool) ((array) $row)['open'];
    }

    /** No new session, not even of a superuser, while closed. */
    public function close(): void
    {
        $this->allow($this->database(), false);
    }

    public function open(): void
    {
        $this->allow($this->database(), true);
    }

    public function create(string $name): void
    {
        $this->maintenance()->statement(sprintf('create database %s template template0', $this->quote($name)));
    }

    public function drop(string $name): void
    {
        $this->maintenance()->statement(sprintf('drop database if exists %s', $this->quote($name)));
    }

    /**
     * Gives $replacement the name of the database in use and keeps that one as
     * $kept. One transaction: either both databases are renamed or none is,
     * whatever stops the run.
     */
    public function swap(string $replacement, string $kept): void
    {
        $this->maintenance()->transaction(function () use ($replacement, $kept): void {
            $this->rename($this->database(), $kept);
            $this->rename($replacement, $this->database());
            $this->allow($kept, true);
        });
    }

    /**
     * What to do when no database carries the name the application expects, or
     * null when one does. Nothing is changed.
     *
     * @return list<string>|null
     */
    public function missingDatabaseHint(): ?array
    {
        if ($this->exists($this->database())) {
            return null;
        }
        $kept = $this->kept();
        $lines = [sprintf('There is no database called %s.', $this->database())];
        if ($kept === []) {
            $lines[] = 'Create it and load a dump, see "Restore on an empty system" in the guide.';

            return $lines;
        }
        $lines[] = sprintf('Databases kept by a restore: %s.', implode(', ', $kept));
        $lines[] = 'Rename the newest one back, then start again:';
        $lines[] = sprintf(
            'docker compose exec postgres psql -U %s -d postgres -c \'alter database "%s" rename to "%s"\'',
            (string) ($this->connection['username'] ?? ''),
            $kept[count($kept) - 1],
            $this->database(),
        );

        return $lines;
    }

    /** Drops the maintenance connection; the next question opens a new one. */
    public function reconnect(): void
    {
        try {
            $this->maintenance?->disconnect();
        } finally {
            $this->maintenance = null;
        }
    }

    public function maintenance(): Connection
    {
        return $this->maintenance ??= app(ConnectionFactory::class)->make(['database' => 'postgres'] + $this->connection, 'maintenance');
    }

    protected function rename(string $from, string $to): void
    {
        $this->maintenance()->statement(sprintf('alter database %s rename to %s', $this->quote($from), $this->quote($to)));
    }

    private function allow(string $name, bool $allow): void
    {
        $this->maintenance()->statement(sprintf('alter database %s allow_connections %s', $this->quote($name), $allow ? 'true' : 'false'));
    }

    /**
     * PostgreSQL cuts names at 63 bytes; the suffix and the time need 23. A name
     * too long for that is cut and carries a hash of the whole name, so that the
     * copies of two databases never look alike.
     */
    private function prefix(): string
    {
        $name = $this->database();

        return strlen($name) <= 40 ? $name : substr($name, 0, 31).'_'.substr(hash('sha256', $name), 0, 8);
    }

    /**
     * The databases of this one with the given suffix, oldest first.
     *
     * @return list<string>
     */
    private function named(string $suffix): array
    {
        $names = array_map(
            static fn (object $row): string => (string) ((array) $row)['datname'],
            $this->maintenance()->select('select datname from pg_database order by datname'),
        );
        $pattern = '/^'.preg_quote($this->prefix().$suffix, '/').'\d{14}$/';

        return array_values(array_filter($names, static fn (string $name): bool => preg_match($pattern, $name) === 1));
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
