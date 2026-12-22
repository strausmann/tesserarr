<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\MediaShares\AbsolutePath;
use App\MediaShares\ForbiddenRoots;
use App\MediaShares\InvalidMediaShare;

/**
 * Turns a folder as a Plex server names it into the folder as Tesserarr sees it (task 22b), with
 * the pairs remembered per connection. The longest pair on path segments wins: `/data/media2` is
 * not below `/data/media`. Only the proposal of the import uses this; it is not a path mapping of
 * a share (Spec 16.17 e) and changes nothing outside the proposal.
 */
final class PlexPathTranslator
{
    /** Pairs one connection may remember. */
    public const MAX_PAIRS = 32;

    /** The longest prefix of a path or pair this table keeps (the unique index has to fit a btree page). */
    public const MAX_PREFIX = 1024;

    /**
     * The folder here for a Plex folder, or null when no pair matches. A $draft pair replaces a
     * stored pair with the same Plex prefix for this call only.
     *
     * @param  list<array{from: string, to: string}>  $draft
     */
    public function apply(int $connectionId, string $plexPath, array $draft = []): ?string
    {
        $pairs = [];
        foreach (PlexImportPrefix::query()->where('connection_id', $connectionId)->get(['plex_prefix', 'local_prefix']) as $row) {
            $pairs[$row->plex_prefix] = $row->local_prefix;
        }
        foreach ($draft as $pair) {
            try {
                $pairs[AbsolutePath::clean($pair['from'])] = AbsolutePath::clean($pair['to']);
            } catch (InvalidMediaShare) {
                continue;
            }
        }

        return self::translate($plexPath, $pairs);
    }

    /**
     * @param  array<string, string>  $pairs  Plex prefix => folder here
     */
    public static function translate(string $plexPath, array $pairs): ?string
    {
        try {
            $clean = AbsolutePath::clean($plexPath);
        } catch (InvalidMediaShare) {
            return null;
        }

        $best = null;
        foreach ($pairs as $from => $to) {
            if (ForbiddenRoots::covers($from, $clean) && ($best === null || strlen($from) > strlen($best))) {
                $best = $from;
            }
        }
        if ($best === null) {
            return null;
        }

        $rest = $best === '/' ? $clean : substr($clean, strlen($best));
        $joined = ($pairs[$best] === '/' ? '' : $pairs[$best]).$rest;

        return $joined === '' ? '/' : $joined;
    }

    /**
     * The shortest pair that explains why $localPath belongs to $plexPath: identical trailing
     * segments are taken off both, at least one segment stays on each side. Without a
     * common ending the pair is the two whole paths.
     *
     * @return array{from: string, to: string}
     */
    public static function derive(string $plexPath, string $localPath): array
    {
        $plex = self::segments(AbsolutePath::clean($plexPath));
        $local = self::segments(AbsolutePath::clean($localPath));

        while (count($plex) > 1 && count($local) > 1 && end($plex) === end($local)) {
            array_pop($plex);
            array_pop($local);
        }

        return ['from' => '/'.implode('/', $plex), 'to' => '/'.implode('/', $local)];
    }

    /** @return list<array{id: int, from: string, to: string}> the pairs of a connection, oldest first */
    public function pairs(int $connectionId): array
    {
        $pairs = [];
        foreach (PlexImportPrefix::query()->where('connection_id', $connectionId)->orderBy('id')->get() as $row) {
            $pairs[] = ['id' => $row->id, 'from' => $row->plex_prefix, 'to' => $row->local_prefix];
        }

        return $pairs;
    }

    /** @return list<string> */
    private static function segments(string $clean): array
    {
        return $clean === '/' ? [] : explode('/', substr($clean, 1));
    }
}
