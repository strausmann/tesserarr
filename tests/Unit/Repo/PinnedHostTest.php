<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A pinned connection only holds when the pinned name is the one curl looks up:
| every CURLOPT_RESOLVE entry is built by PinnedHost::entry(), which refuses
| the names curl would rewrite.
*/

it('builds every CURLOPT_RESOLVE entry with PinnedHost', function () {
    $root = dirname(__DIR__, 3);
    $seen = [];
    foreach ([$root.'/app', $root.'/bootstrap', $root.'/packages/laravel-jmap-client/src'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // Code only: what a comment says about the option does not count.
            $code = implode('', array_map(
                static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text,
                PhpToken::tokenize((string) file_get_contents($file->getPathname())),
            ));
            $used = substr_count($code, 'CURLOPT_RESOLVE');
            if ($used === 0) {
                continue;
            }
            $name = substr($file->getPathname(), strlen($root) + 1);
            $seen[] = $name;
            expect(preg_match_all('/CURLOPT_RESOLVE\s*=>\s*\[\s*(PinnedHost::entry|self::resolveEntry)\(/', $code))->toBe($used, $name)
                ->and($code)->toContain('PinnedHost::entry(');
        }
    }

    // The two places that pin today; an empty search would prove nothing.
    expect($seen)->toEqualCanonicalizing(['app/Identity/Oidc/GuardedOidcClient.php', 'packages/laravel-jmap-client/src/Discovery/HostGuard.php']);
});
