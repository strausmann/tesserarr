// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Writes .gz, .br and .zst next to each built text file, for "precompressed" in docker/Caddyfile: a compressor per
// response would stay in memory as long as a client does not read.
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import {
    brotliCompressSync,
    constants,
    gzipSync,
    zstdCompressSync,
} from 'node:zlib';

const root = process.argv[2] ?? 'public/build';

for (const entry of readdirSync(root, {
    recursive: true,
    withFileTypes: true,
})) {
    if (
        !entry.isFile() ||
        !/\.(js|css|json|svg|txt|map|html)$/.test(entry.name)
    ) {
        continue;
    }

    const path = join(entry.parentPath, entry.name);
    const content = readFileSync(path);

    writeFileSync(`${path}.gz`, gzipSync(content, { level: 9 }));
    writeFileSync(
        `${path}.br`,
        brotliCompressSync(content, {
            params: { [constants.BROTLI_PARAM_QUALITY]: 11 },
        }),
    );
    writeFileSync(
        `${path}.zst`,
        zstdCompressSync(content, {
            params: { [constants.ZSTD_c_compressionLevel]: 19 },
        }),
    );
}
