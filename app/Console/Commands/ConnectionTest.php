<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Console\Support\TerminalText;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * Tests connections from the console (task 19): one by its slug, every one of a
 * kind (`--kind=sonarr`) or all of them (`--all`). Exit 0 only when every
 * connection tested is ok; 1 when one is not (or the slug or kind names none);
 * 2 for a wrong call. Each test is an audit entry of the console. The output
 * names the connection, the state, the version and the class of an error;
 * never the address, the key or what the service said.
 */
final class ConnectionTest extends Command
{
    protected $signature = 'tesserarr:connection:test
        {slug? : the slug of one connection}
        {--kind= : test every connection of this kind (plex, sonarr, radarr, prowlarr, syncthing)}
        {--all : test every connection}';

    protected $description = 'Test one connection by its slug, all of a kind, or all of them; exit 0 only when every one is ok';

    public function handle(ConnectionTester $tester): int
    {
        $slug = $this->argument('slug');
        $kind = $this->option('kind');
        $all = (bool) $this->option('all');

        if (((is_string($slug) ? 1 : 0) + (is_string($kind) ? 1 : 0) + ($all ? 1 : 0)) !== 1) {
            $this->error('Name one connection by its slug, or use --kind=<kind>, or --all (only one of them).');

            return SymfonyCommand::INVALID;
        }

        $query = Connection::query()->orderBy('kind')->orderByRaw('lower(name)');
        if (is_string($slug)) {
            $query->where('slug', $slug);
        } elseif (is_string($kind)) {
            $parsed = ConnectionKind::tryFrom($kind);
            if ($parsed === null) {
                $this->error('Unknown kind. Use one of: '.implode(', ', ConnectionKind::values()).'.');

                return SymfonyCommand::INVALID;
            }
            $query->where('kind', $parsed->value);
        }

        $connections = $query->get();
        if ($connections->isEmpty()) {
            $this->error(is_string($slug)
                ? sprintf('No connection with the slug "%s".', TerminalText::safe($slug))
                : (is_string($kind) ? 'No connection of the kind "'.TerminalText::safe($kind).'".' : 'There is no connection yet.'));

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($connections as $connection) {
            $result = $tester->test($connection, Actor::console());
            $detail = $result->isOk()
                ? sprintf('ok, version %s, %d ms', $result->version, (int) $result->latencyMs)
                : $result->state->value.($result->errorClass === null ? '' : ' ('.$result->errorClass.')');
            $this->line(sprintf('%s [%s] %s: %s', TerminalText::safe($connection->name), $connection->kind->value, TerminalText::safe($connection->slug), $detail));
            $failed += $result->isOk() ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
