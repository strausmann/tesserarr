<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Whole PostgreSQL databases, for the tests of tesserarr:restore.

function databasePdo(string $database): PDO
{
    $config = config('database.connections.pgsql');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $database),
        (string) $config['username'],
        (string) $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/** A closed connection leaves pg_stat_activity a moment later; the command counts it. */
function waitUntilUnused(string $database): void
{
    $query = databasePdo('postgres')->prepare('select count(*) from pg_stat_activity where datname = ?');
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $query->execute([$database]);
        if ((int) $query->fetchColumn() === 0) {
            return;
        }
        usleep(50_000);
    }
    throw new RuntimeException('the database is still in use');
}

/** @return list<string> the databases whose name starts with $prefix */
function databasesStarting(string $prefix): array
{
    $query = databasePdo('postgres')->prepare('select datname from pg_database where datname like ? order by datname');
    $query->execute([$prefix.'%']);

    return $query->fetchAll(PDO::FETCH_COLUMN);
}
