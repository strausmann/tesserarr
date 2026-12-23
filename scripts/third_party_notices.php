<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * THIRD_PARTY_NOTICES: the licence texts of the third-party packages that ship
 * in the image, generated from the same two lists the licence gate judges
 * (scripts/licence_gate.php, which this file loads for its input readers).
 *
 *   composer install --no-dev --no-scripts --no-autoloader
 *   npm ci --omit=dev --ignore-scripts
 *   composer licenses --format=json --no-dev --locked > composer-licences.json
 *   npx --yes license-checker-rseidelsohn@5.0.1 --production --excludePrivatePackages --json > npm-licences.json
 *   php scripts/third_party_notices.php generate composer-licences.json npm-licences.json licence-policy.yml > THIRD_PARTY_NOTICES
 *   php scripts/third_party_notices.php check composer-licences.json npm-licences.json licence-policy.yml THIRD_PARTY_NOTICES
 *   php scripts/third_party_notices.php verify-image THIRD_PARTY_NOTICES installed.json
 *   php scripts/third_party_notices.php --self-test
 *
 * What is listed:
 * - Composer: every package of the production tree except the project's own
 *   (a path repository, packages/).
 * - npm: the production tree, reduced to what the bundle can contain: the
 *   closure of package.json "dependencies" in package-lock.json, without the
 *   roots named in licence-policy.yml under "x-notice-build-only" (Vite
 *   plugins that run at build time and are not part of the output). The
 *   closure is cut to what the licence list names, that is what `npm ci`
 *   installed: the platform builds of other systems (optional packages) are not
 *   part of the image. It still follows the packages @scalar/api-reference lists, because
 *   its standalone bundle is copied verbatim and the list cannot tell which of
 *   them are inside: it errs on the side of naming too many, never too few.
 * - No version numbers: a version bump alone does not change the file, so a
 *   routine dependency update does not turn the freshness check red. A package
 *   that comes or goes, or whose licence text changes, does.
 *
 * What is printed for each: its name, its licence expression and the text of
 * its licence files (LICENSE, COPYING, NOTICE ...), identical texts once.
 * Licences that ask for nothing (0BSD, CC0-1.0, MIT-0, Unlicense) get no text.
 * A package without a licence file whose licence is MIT gets the standard MIT
 * text of LICENSES/MIT.txt and the line "no licence file in the package".
 * A package without a file that licence-policy.yml names under
 * "x-notice-borrowed-text" takes the file of that sibling (same repository).
 * Any other package without a licence file stops the run (exit 2): somebody
 * has to look at it.
 *
 * Exit 0: done / identical. Exit 1: check found a difference or verify-image
 * found a package missing. Exit 2: unusable input.
 */

require_once __DIR__.'/licence_gate.php';

/** Licences whose terms do not ask for the licence text to be passed on. */
const NOTICE_NOT_REQUIRED = ['0BSD', 'CC0-1.0', 'MIT-0', 'Unlicense'];

/** File names that hold a licence text or a NOTICE, in the order they are printed. */
const NOTICE_FILE_PATTERN = '/^(licen[cs]e|licen[cs]ing|copying|unlicense|notice)([-._][^\/]*)?$/i';

/**
 * @param  array<string, mixed>  $policy
 * @return list<string> npm names that run at build time only
 */
function notices_build_only(array $policy): array
{
    return array_values(array_map('strval', (array) ($policy['x-notice-build-only'] ?? [])));
}

/**
 * Packages that carry no licence file of their own and take the file of a sibling from the same repository.
 *
 * @param  array<string, mixed>  $policy
 * @return array<string, string> package name => name of the package whose licence file applies
 */
function notices_borrowed_text(array $policy): array
{
    return array_map('strval', (array) ($policy['x-notice-borrowed-text'] ?? []));
}

/**
 * The npm packages the bundle can contain, as "name@version": the closure of the
 * dependencies of package.json in the lockfile, minus the build-only roots.
 *
 * @param  array<string, mixed>  $lock  package-lock.json (lockfileVersion 3)
 * @param  array<string, mixed>  $manifest  package.json
 * @param  list<string>  $buildOnly
 * @return list<string>
 */
function notices_npm_closure(array $lock, array $manifest, array $buildOnly): array
{
    $packages = $lock['packages'] ?? null;
    if (! is_array($packages)) {
        throw new LicenceGateInputError('package-lock.json has no "packages" object (lockfileVersion 3 expected)');
    }

    $resolve = function (string $from, string $name) use ($packages): ?string {
        // node resolution: the node_modules of the package, then every parent's.
        $base = $from;
        while (true) {
            $candidate = ($base === '' ? '' : $base.'/').'node_modules/'.$name;
            if (isset($packages[$candidate])) {
                return $candidate;
            }
            if ($base === '') {
                return null;
            }
            $cut = strrpos($base, '/node_modules/');
            $base = $cut === false ? '' : substr($base, 0, $cut);
        }
    };

    $queue = [];
    foreach (array_keys((array) ($manifest['dependencies'] ?? [])) as $root) {
        if (! in_array($root, $buildOnly, true)) {
            $queue[] = $resolve('', (string) $root) ?? throw new LicenceGateInputError("{$root} is in package.json but not in the lockfile");
        }
    }

    $seen = [];
    while ($queue !== []) {
        $path = array_pop($queue);
        if (isset($seen[$path])) {
            continue;
        }
        $seen[$path] = true;
        $package = (array) $packages[$path];
        foreach (['dependencies', 'optionalDependencies', 'peerDependencies'] as $kind) {
            foreach (array_keys((array) ($package[$kind] ?? [])) as $name) {
                // A peer the package marks optional is the application's choice, not a need of the package.
                if ($kind === 'peerDependencies' && ($package['peerDependenciesMeta'][$name]['optional'] ?? false) === true) {
                    continue;
                }
                $found = $resolve($path, (string) $name);
                // An optional or peer package that was not installed is not shipped.
                if ($found !== null) {
                    $queue[] = $found;
                }
            }
        }
    }

    $names = [];
    foreach (array_keys($seen) as $path) {
        $package = (array) $packages[$path];
        $name = (string) ($package['name'] ?? substr($path, (int) strrpos($path, 'node_modules/') + strlen('node_modules/')));
        $names[] = $name.'@'.($package['version'] ?? '');
    }
    sort($names, SORT_STRING);

    return $names;
}

/**
 * @return list<string> the ids named by an SPDX expression ("(MIT OR CC0-1.0)" gives MIT and CC0-1.0)
 */
function notices_licence_ids(string $expression): array
{
    preg_match_all('/[^\s()]+/', $expression, $matches);
    $ids = [];
    foreach ($matches[0] as $token) {
        if (in_array(strtoupper($token), ['AND', 'OR', 'WITH'], true)) {
            continue;
        }
        $ids[] = licence_normalise_id($token);
    }

    return $ids;
}

/** True unless every id of the expression is one that asks for nothing. */
function notices_text_required(string $expression): bool
{
    $ids = notices_licence_ids($expression);

    return $ids === [] || array_diff($ids, NOTICE_NOT_REQUIRED) !== [];
}

/**
 * The licence files of a package directory: [file name => text], texts with LF line ends and no trailing blanks.
 *
 * @return array<string, string>
 */
function notices_licence_files(string $directory): array
{
    if (! is_dir($directory)) {
        return [];
    }
    $names = array_values(array_filter(
        scandir($directory) ?: [],
        fn (string $name): bool => is_file($directory.'/'.$name) && preg_match(NOTICE_FILE_PATTERN, $name) === 1,
    ));
    sort($names, SORT_STRING);

    $files = [];
    foreach ($names as $name) {
        $text = (string) file_get_contents($directory.'/'.$name);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = rtrim(implode("\n", array_map('rtrim', explode("\n", $text))))."\n";
        if (trim($text) !== '') {
            $files[$name] = $text;
        }
    }

    return $files;
}

/**
 * @param  array<string, array{label: string, expression: string}>  $packages  from licence_packages()
 * @param  array<string, mixed>  $policy
 * @param  list<string>  $shippedNpm  "name@version" the bundle can contain
 * @param  list<string>  $ownComposer  names of the project's own Composer packages
 * @param  array<string, string>  $npmDirectories  "name@version" => directory of that installation, relative to the root
 * @return list<array{ecosystem: string, name: string, expression: string, files: array<string, string>, fallback: bool}>
 */
function notices_entries(array $packages, array $policy, string $root, array $shippedNpm, array $ownComposer, string $mitText, array $npmDirectories = []): array
{
    $exceptions = [];
    foreach ((array) ($policy['x-licence-exceptions'] ?? []) as $exception) {
        $exceptions[(string) ($exception['purl'] ?? '')] = (string) ($exception['licence'] ?? '');
    }

    $entries = [];
    $missing = [];
    foreach ($packages as $purl => $package) {
        if (str_starts_with($purl, 'pkg:composer/')) {
            $ecosystem = 'composer';
            $name = substr($purl, strlen('pkg:composer/'), (int) strrpos($purl, '@') - strlen('pkg:composer/'));
            if (in_array($name, $ownComposer, true)) {
                continue;
            }
            $directory = "{$root}/vendor/{$name}";
        } else {
            $ecosystem = 'npm';
            $id = substr($purl, strlen('pkg:npm/'));
            if (! in_array($id, $shippedNpm, true)) {
                continue;
            }
            $name = substr($id, 0, (int) strrpos($id, '@'));
            // The copy the list names, not the top-level one: two versions of a package can both be installed.
            $directory = "{$root}/".($npmDirectories[$id] ?? "node_modules/{$name}");
        }

        $expression = $exceptions[$purl] ?? $package['expression'];
        $files = notices_text_required($expression) ? notices_licence_files($directory) : [];
        $fallback = false;
        $borrowed = notices_borrowed_text($policy)[$name] ?? null;
        if ($files === [] && $borrowed !== null) {
            $files = notices_licence_files(dirname($directory, substr_count($name, '/') + 1).'/'.$borrowed);
        }
        if ($files === [] && notices_text_required($expression)) {
            if (notices_licence_ids($expression) === ['MIT']) {
                $files = ['LICENSES/MIT.txt' => $mitText];
                $fallback = true;
            } else {
                $missing[] = "{$package['label']} ({$expression})";
            }
        }
        $entries[] = ['ecosystem' => $ecosystem, 'name' => $name, 'expression' => $expression, 'files' => $files, 'fallback' => $fallback];
    }
    if ($missing !== []) {
        throw new LicenceGateInputError('no licence file for: '.implode(', ', $missing)." (is the production tree installed under {$root}?)");
    }

    usort($entries, fn (array $a, array $b): int => [$a['ecosystem'], $a['name']] <=> [$b['ecosystem'], $b['name']]);

    return $entries;
}

/**
 * Where each npm package of the licence-checker list is installed, relative to the root:
 * "/repo/node_modules/a/node_modules/b" gives "node_modules/a/node_modules/b".
 *
 * @param  array<string, mixed>  $npm  output of `license-checker-rseidelsohn --json`
 * @return array<string, string>
 */
function notices_npm_directories(array $npm): array
{
    $directories = [];
    foreach ($npm as $id => $package) {
        $path = str_replace('\\', '/', (string) ($package['path'] ?? ''));
        $at = strpos('/'.$path, '/node_modules/');
        if ($at !== false) {
            $directories[(string) $id] = substr('/'.$path, $at + 1);
        }
    }

    return $directories;
}

/**
 * The text of the file. Packages that share every text are printed as one group.
 *
 * @param  list<array{ecosystem: string, name: string, expression: string, files: array<string, string>, fallback: bool}>  $entries
 */
function notices_render(array $entries): string
{
    $groups = [];
    foreach ($entries as $entry) {
        $key = $entry['ecosystem'].'|'.hash('sha256', implode("\0", $entry['files']).($entry['fallback'] ? "\0fallback" : ''));
        $groups[$key]['entries'][] = $entry;
        $groups[$key]['files'] = $entry['files'];
        $groups[$key]['fallback'] = $entry['fallback'];
    }

    $out = "Third-party notices of Tesserarr\n"
        ."================================\n\n"
        ."Tesserarr itself is licensed under the GNU Affero General Public License v3.0 or later (LICENSE).\n"
        ."The image ships the third-party packages listed below. Each keeps its own licence; the texts follow\n"
        ."as the packages carry them. This file is generated by scripts/third_party_notices.php from the\n"
        ."Composer and npm licence lists (CONTRIBUTING.md, \"Dependencies and licences\"); do not edit it by hand.\n"
        ."Versions are left out on purpose: the list names every package, the lockfiles name its version.\n";

    foreach (['composer' => 'Composer packages (PHP)', 'npm' => 'npm packages (browser bundle)'] as $ecosystem => $title) {
        $out .= "\n\n{$title}\n".str_repeat('-', strlen($title))."\n";
        foreach ($groups as $key => $group) {
            if (! str_starts_with($key, $ecosystem.'|')) {
                continue;
            }
            $out .= "\n";
            foreach ($group['entries'] as $entry) {
                $out .= "Package: {$entry['name']} (".notices_plain_expression($entry['expression']).")\n";
            }
            if ($group['fallback']) {
                $out .= "\nThese packages carry no licence file; their metadata names the licence above. Standard text:\n";
            }
            foreach ($group['files'] as $file => $text) {
                $out .= "\n".($group['fallback'] ? '' : "[{$file}]\n")."\n".$text;
            }
            if ($group['files'] === []) {
                $out .= "\n(This licence asks for no text to be passed on.)\n";
            }
            $out .= "\n".str_repeat('~', 40)."\n";
        }
    }

    return $out;
}

/** Takes off parentheses that wrap the whole expression: "((MIT))" becomes "MIT", "(MIT) OR (ISC)" stays. */
function notices_plain_expression(string $expression): string
{
    while (str_starts_with($expression, '(') && str_ends_with($expression, ')')) {
        $depth = 0;
        foreach (str_split(substr($expression, 0, -1)) as $position => $character) {
            $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);
            if ($depth === 0 && $position > 0) {
                return $expression; // the first parenthesis closes before the end: two groups
            }
        }
        $expression = substr($expression, 1, -1);
    }

    return $expression;
}

/**
 * Every name the notice lists, from its "Package: name (licence)" lines. The marker is not a bullet on purpose:
 * licence texts are full of lines that start with "* ".
 *
 * @return list<string>
 */
function notices_listed_names(string $notice): array
{
    preg_match_all('/^Package: (\S+) \(/m', $notice, $matches);

    return $matches[1];
}

/**
 * Names of the Composer packages of an installed.json that are not the project's own and are not in the notice.
 *
 * @param  array<string, mixed>  $installed  vendor/composer/installed.json
 * @return list<string>
 */
function notices_unlisted_composer(array $installed, string $notice): array
{
    $listed = array_flip(notices_listed_names($notice));
    $missing = [];
    foreach ((array) ($installed['packages'] ?? []) as $package) {
        if (($package['dist']['type'] ?? null) === 'path') {
            continue;
        }
        $name = (string) ($package['name'] ?? '');
        if ($name !== '' && ! isset($listed[$name])) {
            $missing[] = $name;
        }
    }

    return $missing;
}

/** The first place two texts differ, with a few lines around it, for the log of a failed check. */
function notices_first_difference(string $current, string $expected): string
{
    $have = explode("\n", $current);
    $want = explode("\n", $expected);
    $line = 0;
    while ($line < count($have) && $line < count($want) && $have[$line] === $want[$line]) {
        $line++;
    }

    $out = 'First difference at line '.($line + 1).":\n";
    foreach (array_slice($have, $line, 6) as $text) {
        $out .= '- '.$text."\n";
    }
    foreach (array_slice($want, $line, 6) as $text) {
        $out .= '+ '.$text."\n";
    }

    return $out;
}

/**
 * @return array{0: string, 1: list<string>}
 */
function notices_build(string $composerList, string $npmList, string $policyFile, string $root): array
{
    $policy = licence_read_json($policyFile);
    $npmList = licence_read_json($npmList);
    $packages = licence_packages(licence_read_json($composerList), $npmList);

    $installed = licence_read_json("{$root}/vendor/composer/installed.json");
    $own = [];
    foreach ((array) ($installed['packages'] ?? []) as $package) {
        if (($package['dist']['type'] ?? null) === 'path') {
            $own[] = (string) $package['name'];
        }
    }

    $shipped = notices_npm_closure(
        licence_read_json("{$root}/package-lock.json"),
        licence_read_json("{$root}/package.json"),
        notices_build_only($policy),
    );
    $mit = @file_get_contents(__DIR__.'/../LICENSES/MIT.txt');
    if ($mit === false) {
        throw new LicenceGateInputError('cannot read LICENSES/MIT.txt');
    }
    $mit = rtrim($mit)."\n";

    $entries = notices_entries($packages, $policy, $root, $shipped, $own, $mit, notices_npm_directories($npmList));

    return [notices_render($entries), array_map(fn (array $e): string => $e['name'], $entries)];
}

function notices_self_test(): int
{
    $failures = 0;
    $expect = function (string $what, mixed $actual, mixed $expected) use (&$failures): void {
        if ($actual !== $expected) {
            $failures++;
            fwrite(STDERR, "FAIL: {$what}: ".json_encode($actual).' expected '.json_encode($expected)."\n");
        }
    };

    $expect('text required for MIT', notices_text_required('(MIT)'), true);
    $expect('no text for 0BSD', notices_text_required('0BSD'), false);
    $expect('text for an OR with a licence that asks', notices_text_required('(MIT OR CC0-1.0)'), true);
    $expect('no text when every side asks nothing', notices_text_required('(CC0-1.0 OR Unlicense)'), false);
    $expect('a nested installation keeps its own directory', notices_npm_directories([
        'b@2.0.0' => ['path' => '/ci/work/node_modules/a/node_modules/b'],
        'b@1.0.0' => ['path' => '/ci/work/node_modules/b'],
        'odd@1.0.0' => ['path' => '/ci/work/elsewhere'],
    ]), ['b@2.0.0' => 'node_modules/a/node_modules/b', 'b@1.0.0' => 'node_modules/b']);
    $expect('star is ignored', notices_licence_ids('MIT*'), ['MIT']);
    $expect('parentheses around everything are dropped', notices_plain_expression('((AFL-2.1 OR BSD-3-Clause))'), 'AFL-2.1 OR BSD-3-Clause');
    $expect('two groups keep theirs', notices_plain_expression('(MIT) OR (GPL-3.0-only)'), '(MIT) OR (GPL-3.0-only)');

    $lock = ['lockfileVersion' => 3, 'packages' => [
        '' => [],
        'node_modules/app' => ['version' => '1.0.0', 'dependencies' => ['shared' => '^1', 'nested' => '^1']],
        'node_modules/app/node_modules/shared' => ['version' => '1.1.0'],
        'node_modules/shared' => ['version' => '2.0.0'],
        'node_modules/nested' => ['version' => '1.0.0', 'peerDependencies' => ['notinstalled' => '*']],
        'node_modules/tool' => ['version' => '3.0.0', 'dependencies' => ['toolonly' => '^1']],
        'node_modules/toolonly' => ['version' => '1.0.0'],
        'node_modules/@s/scoped' => ['version' => '0.1.0'],
    ]];
    $manifest = ['dependencies' => ['app' => '^1', 'tool' => '^3', '@s/scoped' => '^0']];
    $expect('closure keeps what the roots need', notices_npm_closure($lock, $manifest, ['tool']), ['@s/scoped@0.1.0', 'app@1.0.0', 'nested@1.0.0', 'shared@1.1.0']);
    $expect('closure without exclusion', in_array('toolonly@1.0.0', notices_npm_closure($lock, $manifest, []), true), true);

    $a = ['ecosystem' => 'composer', 'name' => 'x/a', 'expression' => '(MIT)', 'files' => ['LICENSE' => "Copyright A\n"], 'fallback' => false];
    $b = ['ecosystem' => 'composer', 'name' => 'x/b', 'expression' => '(MIT)', 'files' => ['LICENSE' => "Copyright A\n"], 'fallback' => false];
    $c = ['ecosystem' => 'composer', 'name' => 'x/c', 'expression' => '(MIT)', 'files' => ['LICENSE' => "Copyright C\n"], 'fallback' => false];
    $rendered = notices_render([$a, $b, $c]);
    $expect('identical texts are printed once', substr_count($rendered, 'Copyright A'), 1);
    $expect('every package is listed', notices_listed_names($rendered), ['x/a', 'x/b', 'x/c']);
    $expect('a bullet inside a licence text is no package', notices_listed_names("Package: x/a (MIT)\n* x/fake (MIT)\n"), ['x/a']);
    $expect('the first difference is named by line', explode("\n", notices_first_difference("a\nb\nc\n", "a\nX\nc\n"))[0], 'First difference at line 2:');
    $expect('render is stable', notices_render([$a, $b, $c]), $rendered);

    $installed = ['packages' => [['name' => 'x/a', 'dist' => ['type' => 'zip']], ['name' => 'own/pkg', 'dist' => ['type' => 'path']], ['name' => 'x/gone', 'dist' => ['type' => 'zip']]]];
    $expect('image check names the package that is missing', notices_unlisted_composer($installed, $rendered), ['x/gone']);

    // Two versions of one package: the entry has to carry the text of the copy the list names.
    $tree = sys_get_temp_dir().'/notices-tree-'.bin2hex(random_bytes(4));
    mkdir("{$tree}/node_modules/b", 0777, true);
    mkdir("{$tree}/node_modules/a/node_modules/b", 0777, true);
    file_put_contents("{$tree}/node_modules/b/LICENSE", "top-level copy\n");
    file_put_contents("{$tree}/node_modules/a/node_modules/b/LICENSE", "nested copy\n");
    $listed = ['pkg:npm/b@2.0.0' => ['label' => 'npm b@2.0.0', 'expression' => '(MIT)']];
    $entries = notices_entries($listed, [], $tree, ['b@2.0.0'], [], "standard\n", ['b@2.0.0' => 'node_modules/a/node_modules/b']);
    $expect('the entry carries the text of the nested copy', array_values($entries[0]['files']), ["nested copy\n"]);
    $entries = notices_entries($listed, [], $tree, ['b@2.0.0'], [], "standard\n");
    $expect('without a directory it falls back to the top-level copy', array_values($entries[0]['files']), ["top-level copy\n"]);
    foreach (['node_modules/b/LICENSE', 'node_modules/a/node_modules/b/LICENSE'] as $file) {
        unlink("{$tree}/{$file}");
    }
    foreach (['node_modules/b', 'node_modules/a/node_modules/b', 'node_modules/a/node_modules', 'node_modules/a', 'node_modules'] as $folder) {
        rmdir("{$tree}/{$folder}");
    }
    rmdir($tree);

    $directory = sys_get_temp_dir().'/notices-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents("{$directory}/LICENSE.md", "Line  \r\nTwo\r\n\r\n");
    file_put_contents("{$directory}/README.md", 'not a licence');
    file_put_contents("{$directory}/NOTICE", "Apache notice\n");
    $files = notices_licence_files($directory);
    $expect('licence files are found and README is not one', array_keys($files), ['LICENSE.md', 'NOTICE']);
    $expect('text is normalised', $files['LICENSE.md'], "Line\nTwo\n");
    array_map('unlink', glob("{$directory}/*") ?: []);
    rmdir($directory);

    echo $failures === 0 ? "third-party notices self-test: passed\n" : "third-party notices self-test: {$failures} failed\n";

    return $failures === 0 ? 0 : 1;
}

/**
 * @param  list<string>  $argv
 */
function notices_main(array $argv): int
{
    $command = $argv[1] ?? '';
    if ($command === '--self-test') {
        return notices_self_test();
    }

    try {
        if (in_array($command, ['generate', 'check'], true) && count($argv) === ($command === 'generate' ? 5 : 6)) {
            [$notice] = notices_build($argv[2], $argv[3], $argv[4], getcwd() ?: '.');
            if ($command === 'generate') {
                echo $notice;

                return 0;
            }
            $current = @file_get_contents($argv[5]);
            if ($current === $notice) {
                echo "THIRD_PARTY_NOTICES is up to date.\n";

                return 0;
            }
            fwrite(STDERR, "THIRD_PARTY_NOTICES is out of date. Regenerate it (see the header of scripts/third_party_notices.php) and commit it.\n");
            echo notices_first_difference((string) $current, $notice);

            return 1;
        }
        if ($command === 'verify-image' && count($argv) === 4) {
            $notice = @file_get_contents($argv[2]);
            if ($notice === false || trim($notice) === '') {
                fwrite(STDERR, "THIRD_PARTY_NOTICES is missing or empty in the image.\n");

                return 1;
            }
            $missing = notices_unlisted_composer(licence_read_json($argv[3]), $notice);
            if ($missing !== []) {
                fwrite(STDERR, "Composer packages of the image that THIRD_PARTY_NOTICES does not list:\n- ".implode("\n- ", $missing)."\n");

                return 1;
            }
            echo 'THIRD_PARTY_NOTICES in the image names '.count(notices_listed_names($notice))." packages and covers every Composer package of the image.\n";

            return 0;
        }
    } catch (LicenceGateInputError $e) {
        fwrite(STDERR, 'third party notices: '.$e->getMessage()."\n");

        return 2;
    }

    fwrite(STDERR, "usage: php scripts/third_party_notices.php generate <composer-licences.json> <npm-licences.json> <licence-policy.yml>\n"
        ."       php scripts/third_party_notices.php check <composer-licences.json> <npm-licences.json> <licence-policy.yml> <THIRD_PARTY_NOTICES>\n"
        ."       php scripts/third_party_notices.php verify-image <THIRD_PARTY_NOTICES> <installed.json>\n"
        ."       php scripts/third_party_notices.php --self-test\n");

    return 2;
}

exit(notices_main($_SERVER['argv']));
