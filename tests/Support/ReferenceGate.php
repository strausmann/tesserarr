<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

/**
 * The grant rules written as plainly as they can be, on arrays: every folder against every rule. The application
 * answers the same questions with one query (App\Catalog\GrantGate), which has to agree with this on any tree.
 */
final class ReferenceGate
{
    /**
     * @param  list<string>  $rules  the paths of the rules that apply to the account on one share
     */
    public static function visibility(string $path, array $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule === '' || $path === $rule || str_starts_with($path, $rule.'/')) {
                return 'full';
            }
        }
        // On the way to a rule: by name only. The root of the share is above every folder.
        foreach ($rules as $rule) {
            if ($path === '' || str_starts_with($rule, $path.'/')) {
                return 'path';
            }
        }

        return null;
    }

    /**
     * The key figures of one share. The shared level is made of the full folders whose parent is not in the index as
     * a full folder; counted are the full folders directly inside those.
     *
     * @param  list<array{path: string, parent: string|null, name: string, size: int, mtime: int, first_seen: int}>  $folders
     * @param  list<string>  $rules
     * @return array{folders: int, size: int, new: int, changed: int|null, names: list<string>}
     */
    public static function figures(array $folders, array $rules, ?int $visited): array
    {
        $full = [];
        foreach ($folders as $folder) {
            if (self::visibility($folder['path'], $rules) === 'full') {
                $full[$folder['path']] = $folder;
            }
        }
        $roots = [];
        foreach ($full as $path => $folder) {
            if ($folder['parent'] === null || ! array_key_exists($folder['parent'], $full)) {
                $roots[$path] = $folder;
            }
        }
        $counted = [];
        foreach ($full as $folder) {
            if ($folder['parent'] !== null && array_key_exists($folder['parent'], $roots)) {
                $counted[] = $folder;
            }
        }

        return [
            'folders' => count($counted),
            'size' => array_sum(array_column($roots, 'size')),
            'new' => $visited === null ? 0 : count(array_filter($counted, fn (array $folder) => $folder['first_seen'] > $visited)),
            'changed' => $full === [] ? null : max(array_column($full, 'mtime')),
            'names' => array_column($counted, 'name'),
        ];
    }
}
