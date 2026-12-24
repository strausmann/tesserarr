<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

/**
 * What a satellite can be asked to do (Spec 16.2). Read-only: nothing here
 * changes a file. The value is the name on the wire (a job's `type`, an entry
 * of the heartbeat's `capabilities`).
 *
 * - Probe: a harmless check that the satellite answers and which roots it has.
 * - IndexScan: lists a folder of one of its roots (grown to the full index of
 *   the folder tree in task 18a; payload `{root, path, mode}`).
 * - SyncthingCheck: asks the Syncthing next to the satellite (payload
 *   `{base_url}`, the API key stays with the satellite; task 19).
 * - SyncthingFolders: reads the folders of the Syncthing next to the satellite, read-only (payload `{base_url}`,
 *   the key stays with the satellite; P14).
 */
enum JobType: string
{
    case Probe = 'probe';
    case IndexScan = 'index_scan';
    case SyncthingCheck = 'syncthing_check';
    case SyncthingFolders = 'syncthing_folders';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $type) => $type->value, self::cases());
    }
}
