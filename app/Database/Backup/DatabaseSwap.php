<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;

/**
 * The server-side steps of a restore: count who uses the database, create,
 * drop and rename databases. All of it runs from the `postgres` maintenance
 * database, because PostgreSQL does not rename a database one is connected to.
 */
final class DatabaseSwap
{
    private ?Connection $maintenance = null;

    /**
     * @param  array<string, mixed>  $connection  the configuration of the database to restore
     */
    public function __construct(private readonly array $connection) {}

    public function database(): string
    {
        return (string) ($this->connection['database'] ?? '');
    }

    public function connections(): int
    {
        $row = $this->maintenance()->selectOne('select count(*) as open from pg_stat_activity where datname = ?', [$this->database()]);

        return (int) ((array) $row)['open'];
    }

    public function create(string $name): void
    {
        $this->maintenance()->statement(sprintf('create database %s template template0', $this->quote($name)));
    }

    public function drop(string $name): void
    {
        $this->maintenance()->statement(sprintf('drop database if exists %s', $this->quote($name)));
    }

    public function rename(string $from, string $to): void
    {
        $this->maintenance()->statement(sprintf('alter database %s rename to %s', $this->quote($from), $this->quote($to)));
    }

    private function maintenance(): Connection
    {
        return $this->maintenance ??= app(ConnectionFactory::class)->make(['database' => 'postgres'] + $this->connection, 'maintenance');
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
