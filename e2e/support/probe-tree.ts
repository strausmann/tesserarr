// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';

/** A small source tree (repo-relative path -> content) in a directory of its own, for the probes of the guards. */
export function tree(files: Record<string, string>): string {
    const dir = mkdtempSync(join(tmpdir(), 'tesserarr-guard-'));
    for (const [path, content] of Object.entries(files)) {
        mkdirSync(dirname(join(dir, path)), { recursive: true });
        writeFileSync(join(dir, path), content);
    }

    return dir;
}
