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
 *   .github/licence-tools/node_modules/.bin/license-checker-rseidelsohn --production --excludePrivatePackages --json > npm-licences.json
 *   php scripts/third_party_notices.php generate composer-licences.json npm-licences.json licence-policy.yml > THIRD_PARTY_NOTICES
 *   php scripts/third_party_notices.php check composer-licences.json npm-licences.json licence-policy.yml THIRD_PARTY_NOTICES
 *   php scripts/third_party_notices.php verify-image THIRD_PARTY_NOTICES installed.json
 *   php scripts/third_party_notices.php --self-test
 *
 * What is listed (scope: Composer and npm packages, plus the base image texts;
 * the Debian packages of the image are not, their texts are under
 * /usr/share/doc/<package>/copyright):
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
 * A package without a licence file whose licence is MIT gets an entry that
 * says so, names the author and the source of its composer.json/package.json
 * and carries the terms of LICENSES/MIT.txt without year or holder; without
 * author and source the run stops.
 * The texts of components outside Composer and npm (FrankenPHP, Caddy, PHP, the
 * helper code of the build tool) are read from resources/licenses/base-image/.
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

/**
 * File names in the root of a package that hold a licence text or a notice, in the order they are printed: LICENSE,
 * LICENCE, LICENSING, COPYING, UNLICENSE, NOTICE(S), and the third-party notice files some packages ship for the code
 * they bundle (THIRD_PARTY_NOTICES, THIRD-PARTY-NOTICES, ThirdPartyNotices, ThirdPartyNoticeText, CopyrightNotice),
 * each with any suffix after a dot, dash or underscore. Only the root of the package is read: no shipped package
 * keeps such a file in a subfolder (checked on the real tree, see CONTRIBUTING.md).
 */
const NOTICE_FILE_PATTERN = '/^(licen[cs]e|licen[cs]ing|copying|unlicense|notices?|third[-_]?party[-_]?notices?(text)?|copyright[-_]?notices?)([-._][^\/]*)?$/i';

/**
 * Where each base image text comes from, so a text can be held against its upstream file at the version the image
 * has. "version" names the part of `frankenphp version` that gives the tag; "tag" is its template.
 */
const NOTICE_UPSTREAM = [
    'frankenphp-MIT.txt' => ['version' => 'frankenphp', 'url' => 'https://raw.githubusercontent.com/php/frankenphp/v{v}/LICENSE'],
    'caddy-Apache-2.0.txt' => ['version' => 'caddy', 'url' => 'https://raw.githubusercontent.com/caddyserver/caddy/v{v}/LICENSE'],
    'php-PHP-3.01.txt' => ['version' => 'php', 'url' => 'https://raw.githubusercontent.com/php/php-src/php-{v}/LICENSE'],
];

/** Header lines of the build tool text; the rest is cut from the LICENSE of the npm package behind "vite". */
const NOTICE_VITE_INTRO = "Vite and Rolldown: the helper code of the build tool that the browser bundle contains (the module preload helper of Vite).\nExcerpt of the licence file of the npm package behind \"vite\" (Vite-Plus core): the licence of Vite-Plus, of rolldown and of vite, verbatim; the bundled dependencies of those tools are not part of the browser bundle and are left out.\n";

/** The upstream could not be read: not the same thing as a text that differs. */
final class NoticeFetchError extends RuntimeException {}

/** Texts of components that are in the image but come with neither Composer nor npm. */
const NOTICE_BASE_IMAGE_FILES = ['caddy-Apache-2.0.txt', 'frankenphp-MIT.txt', 'php-PHP-3.01.txt', 'vite-rolldown-MIT.txt'];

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

    foreach ($buildOnly as $name) {
        if (! isset(((array) ($manifest['dependencies'] ?? []))[$name])) {
            throw new LicenceGateInputError("{$name} is listed under x-notice-build-only but is not in package.json \"dependencies\": the entry is stale, remove it");
        }
    }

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

    // A build-only root that something shipped needs is shipped after all: its text belongs in the file.
    foreach ($buildOnly as $name) {
        foreach ($names as $id) {
            if (substr($id, 0, (int) strrpos($id, '@')) === $name) {
                throw new LicenceGateInputError("{$name} is listed under x-notice-build-only but a shipped package needs it: it is not build-only, remove it from the list");
            }
        }
    }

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
 * What the metadata of a package says about who holds the rights and where the code lives.
 *
 * @param  array<string, mixed>  $manifest  composer.json / package.json, or the entry of installed.json
 * @return array{holders: list<string>, source: string}
 */
function notices_package_metadata(array $manifest): array
{
    $holders = [];
    foreach ((array) ($manifest['authors'] ?? []) as $author) {
        $name = is_array($author) ? (string) ($author['name'] ?? '') : (string) $author;
        if (trim($name) !== '') {
            $holders[] = trim($name);
        }
    }
    $single = $manifest['author'] ?? null;
    $single = is_array($single) ? (string) ($single['name'] ?? '') : trim((string) $single);
    // "Name <mail> (site)" keeps the name only: an address of a person is not needed to name the holder.
    $single = trim((string) preg_replace('/\s*[<(].*$/', '', $single));
    if ($single !== '') {
        $holders[] = $single;
    }

    $source = '';
    $repository = $manifest['repository'] ?? ($manifest['source']['url'] ?? ($manifest['support']['source'] ?? ''));
    $repository = is_array($repository) ? (string) ($repository['url'] ?? '') : (string) $repository;
    foreach ([$repository, (string) ($manifest['homepage'] ?? '')] as $candidate) {
        $candidate = (string) preg_replace(['/^git\+/', '/\.git$/', '/^git:\/\//', '/^ssh:\/\/git@/'], ['', '', 'https://', 'https://'], trim($candidate));
        if ($source === '' && preg_match('#^https?://#', $candidate) === 1) {
            $source = $candidate;
        }
    }

    return ['holders' => array_values(array_unique($holders)), 'source' => $source];
}

/**
 * The text for an MIT package that ships no licence file: the licence the metadata names, the holder and the source
 * the metadata names, and the terms. No year and no holder is invented.
 *
 * @param  array{holders: list<string>, source: string}  $metadata
 */
function notices_fallback_text(array $metadata, string $mitText): string
{
    $terms = (string) preg_replace('/^.*?\n\n(?:Copyright[^\n]*\n\n)?/s', '', $mitText, 1);
    $out = 'This package carries no licence file. Its metadata names the MIT licence';
    $out .= $metadata['holders'] !== [] ? ' and the author(s): '.implode(', ', $metadata['holders']).'.' : '.';
    $out .= $metadata['source'] !== '' ? "\nSource named by the metadata: {$metadata['source']}\n" : "\n";

    return $out."\nThe terms of the MIT licence:\n\n".$terms;
}

/**
 * @param  array<string, array{label: string, expression: string}>  $packages  from licence_packages()
 * @param  array<string, mixed>  $policy
 * @param  list<string>  $shippedNpm  "name@version" the bundle can contain
 * @param  list<string>  $ownComposer  names of the project's own Composer packages
 * @param  array<string, string>  $npmDirectories  "name@version" => directory of that installation, relative to the root
 * @param  array<string, array<string, mixed>>  $composerMeta  Composer package name => entry of installed.json
 * @return list<array{ecosystem: string, name: string, expression: string, files: array<string, string>, fallback: bool}>
 */
function notices_entries(array $packages, array $policy, string $root, array $shippedNpm, array $ownComposer, string $mitText, array $npmDirectories = [], array $composerMeta = []): array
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
            $manifestFile = $directory.'/'.($ecosystem === 'composer' ? 'composer.json' : 'package.json');
            $own = is_file($manifestFile) ? (array) json_decode((string) file_get_contents($manifestFile), true) : [];
            $metadata = notices_package_metadata($own);
            $fromList = notices_package_metadata($composerMeta[$name] ?? []);
            $metadata = ['holders' => $metadata['holders'] ?: $fromList['holders'], 'source' => $metadata['source'] ?: $fromList['source']];
            if (notices_licence_ids($expression) === ['MIT'] && ($metadata['holders'] !== [] || $metadata['source'] !== '')) {
                $files = ['no licence file' => notices_fallback_text($metadata, $mitText)];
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
 * @param  array<string, string>  $baseImage  file name => text of the components outside Composer and npm
 */
function notices_render(array $entries, array $baseImage = []): string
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
        ."Tesserarr itself is licensed under the GNU Affero General Public License v3.0 or later (LICENSE).\n\n"
        ."What this file covers: the Composer packages (PHP) and the npm packages (browser bundle) that ship in the\n"
        ."image, each with its licence text as the package carries it, and the texts of the components named under\n"
        ."\"Components of the image outside Composer and npm\" at the end. Each keeps its own licence. This file is\n"
        ."generated by scripts/third_party_notices.php from the Composer and npm licence lists (CONTRIBUTING.md,\n"
        ."\"Dependencies and licences\"); do not edit it by hand. Versions are left out on purpose: the list names every\n"
        ."package, the lockfiles name its version.\n\n"
        ."What it does not cover: the operating system packages of the base image (Debian); their licence texts are in the\n"
        ."image under /usr/share/doc/<package>/copyright, and the Debian project publishes the sources. Neither are the\n"
        ."Go modules compiled into the Caddy and FrankenPHP binary, nor the libraries linked into PHP: their sources and\n"
        ."licences are those of the upstream projects at the versions named in docker/base-images.env.\n";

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
            foreach ($group['files'] as $file => $text) {
                $out .= "\n".($group['fallback'] ? '' : "[{$file}]\n")."\n".$text;
                unset($file);
            }
            if ($group['files'] === []) {
                $out .= "\n(This licence asks for no text to be passed on.)\n";
            }
            $out .= "\n".str_repeat('~', 40)."\n";
        }
    }

    $out .= "\n\nComponents of the image outside Composer and npm\n".str_repeat('-', 48)."\n";
    foreach ($baseImage as $file => $text) {
        $out .= "\n[{$file}]\n\n".$text."\n".str_repeat('~', 40)."\n";
    }

    return $out;
}

/**
 * The texts of resources/licenses/base-image/ (FrankenPHP, Caddy, PHP, the helper code of the build tool).
 *
 * @return array<string, string>
 */
function notices_base_image(string $root): array
{
    $texts = [];
    foreach (NOTICE_BASE_IMAGE_FILES as $file) {
        $text = @file_get_contents("{$root}/resources/licenses/base-image/{$file}");
        if ($text === false || trim($text) === '') {
            throw new LicenceGateInputError("resources/licenses/base-image/{$file} is missing or empty");
        }
        $texts[$file] = notices_normalise_text($text);
    }

    return $texts;
}

/**
 * Data from outside Composer and npm that the source carries, with its licence text from LICENSES/: the table of
 * app/Identity/DoNotEmit.php, taken from the Unicode Character Database.
 *
 * @return array<string, string>
 */
function notices_data(string $root): array
{
    $text = @file_get_contents("{$root}/LICENSES/Unicode-3.0.txt");
    if ($text === false || trim($text) === '') {
        throw new LicenceGateInputError('LICENSES/Unicode-3.0.txt is missing or empty');
    }

    return ['Unicode data in app/Identity/DoNotEmit.php: Unicode-3.0.txt' => notices_normalise_text($text)];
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

    $composerMeta = [];
    foreach ((array) ($installed['packages'] ?? []) as $package) {
        $composerMeta[(string) ($package['name'] ?? '')] = (array) $package;
    }
    $entries = notices_entries($packages, $policy, $root, $shipped, $own, $mit, notices_npm_directories($npmList), $composerMeta);

    return [notices_render($entries, notices_base_image($root) + notices_data($root)), array_map(fn (array $e): string => $e['name'], $entries)];
}

/** LF line ends, no trailing blanks, one final newline: the form in which texts are compared and printed. */
function notices_normalise_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    return rtrim(implode("\n", array_map('rtrim', explode("\n", $text))))."\n";
}

/**
 * The text of resources/licenses/base-image/vite-rolldown-MIT.txt, cut from the LICENSE of Vite-Plus core.
 */
function notices_vite_excerpt(string $licence): string
{
    $lines = explode("\n", notices_normalise_text($licence));
    $bundled = array_search('# Licenses of bundled dependencies', $lines, true);
    $rolldown = array_search('## rolldown', $lines, true);
    $vite = array_search('## vite', $lines, true);
    if ($bundled === false || $rolldown === false || $vite === false) {
        throw new LicenceGateInputError('the LICENSE of the build tool has a form this script does not know (no sections for bundled dependencies, rolldown and vite)');
    }

    $part = fn (int $from, int $to): string => rtrim(implode("\n", array_slice($lines, $from, $to - $from)));
    $rolldownEnd = $rolldown;
    while (($lines[$rolldownEnd] ?? '---------------------------------------') !== '---------------------------------------') {
        $rolldownEnd++;
    }
    $viteStart = $vite;
    while (! str_starts_with($lines[$viteStart] ?? '> # Vite core license', '> # Vite core license')) {
        $viteStart++;
    }
    $viteEnd = $viteStart;
    while (($lines[$viteEnd] ?? '> SOFTWARE.') !== '> SOFTWARE.') {
        $viteEnd++;
    }
    $rule = str_repeat('-', 39);

    return NOTICE_VITE_INTRO."\n".$part(0, $bundled)."\n\n{$rule}\n\n".$part($rolldown, $rolldownEnd)."\n{$rule}\n\n".$part($viteStart, $viteEnd + 1)."\n";
}

/**
 * Versions the image reports: "FrankenPHP v1.14.0 PHP 8.5.13 Caddy v2.11.9 h1:..." gives the three parts.
 *
 * @return array{frankenphp: string, php: string, caddy: string}
 */
function notices_image_versions(string $report): array
{
    if (preg_match('/FrankenPHP v(\S+) PHP (\S+) Caddy v(\S+)/', $report, $m) !== 1) {
        throw new LicenceGateInputError('cannot read the versions from "frankenphp version": '.trim($report));
    }

    return ['frankenphp' => $m[1], 'php' => $m[2], 'caddy' => $m[3]];
}

/**
 * Holds every base image text against its upstream file at the version of the image. A new version with the same
 * text passes; a text that differs, or a file that is not there any more, is a finding. An upstream that cannot be
 * read throws NoticeFetchError, which is not a finding about the text.
 *
 * @param  array{frankenphp: string, php: string, caddy: string}  $versions
 * @param  array<string, string>  $texts  file name => text as kept in the repository
 * @param  callable(string): string  $fetch  url => body (a LICENSE file; for a .tgz the LICENSE inside)
 * @return list<string> findings, empty when every text equals its upstream
 */
function notices_compare_upstream(array $versions, array $texts, string $viteUrl, callable $fetch): array
{
    $findings = [];
    foreach (NOTICE_UPSTREAM as $file => $source) {
        $url = str_replace('{v}', $versions[$source['version']], $source['url']);
        if (notices_normalise_text($fetch($url)) !== ($texts[$file] ?? null)) {
            $findings[] = "{$file} differs from {$url}";
        }
    }
    if (notices_vite_excerpt($fetch($viteUrl)) !== ($texts['vite-rolldown-MIT.txt'] ?? null)) {
        $findings[] = "vite-rolldown-MIT.txt differs from the LICENSE inside {$viteUrl}";
    }

    return $findings;
}

/** Reads a URL (three tries); a .tgz gives its package/LICENSE. */
function notices_fetch(string $url): string
{
    $context = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'tesserarr-notices-check']]);
    $body = false;
    for ($try = 0; $try < 3 && $body === false; $try++) {
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            sleep(2);
        }
    }
    if ($body === false) {
        throw new NoticeFetchError("cannot read {$url}");
    }
    if (! str_ends_with($url, '.tgz')) {
        return $body;
    }

    $archive = tempnam(sys_get_temp_dir(), 'notices-tgz-').'.tgz';
    file_put_contents($archive, $body);
    try {
        $licence = (new PharData($archive))->offsetGet('package/LICENSE')->getContent();
    } catch (Throwable $e) {
        throw new NoticeFetchError("no package/LICENSE in {$url}: ".$e->getMessage());
    } finally {
        array_map('unlink', [$archive]);
    }

    return (string) $licence;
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
    array_map('unlink', ["{$tree}/node_modules/b/LICENSE", "{$tree}/node_modules/a/node_modules/b/LICENSE"]);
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

    // I1: every spelling of a notice file is taken over, a README never is.
    $directory = sys_get_temp_dir().'/notices-names-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $names = ['THIRD_PARTY_NOTICES', 'THIRD-PARTY-NOTICES', 'ThirdPartyNotices.txt', 'ThirdPartyNoticeText.txt', 'CopyrightNotice.txt', 'NOTICE.md', 'NOTICES', 'LICENSE-MIT', 'COPYING'];
    foreach ($names as $name) {
        file_put_contents("{$directory}/{$name}", "text of {$name}\n");
    }
    file_put_contents("{$directory}/README.md", 'readme');
    file_put_contents("{$directory}/changelog-notice-board.md", 'not a notice file');
    foreach ($names as $name) {
        $expect("notice file {$name} is taken over", isset(notices_licence_files($directory)[$name]), true);
    }
    $expect('a README and a file that only contains the word are not', array_diff(array_keys(notices_licence_files($directory)), $names), []);
    array_map('unlink', glob("{$directory}/*") ?: []);
    rmdir($directory);

    // M1: the metadata of a package without a licence file, and no placeholder in the text.
    $metadata = notices_package_metadata(['author' => 'Jane Doe <jane@example.invalid> (https://example.invalid)', 'repository' => ['url' => 'git+https://example.invalid/jane/pkg.git']]);
    $expect('author and source come from the metadata', $metadata, ['holders' => ['Jane Doe'], 'source' => 'https://example.invalid/jane/pkg']);
    $expect('authors of composer.json', notices_package_metadata(['authors' => [['name' => 'A'], ['name' => 'B']]])['holders'], ['A', 'B']);
    $fallback = notices_fallback_text($metadata, "MIT License\n\nCopyright (c) <year> <copyright holders>\n\nPermission is hereby granted.\n");
    $expect('the fallback names author and source', str_contains($fallback, 'Jane Doe') && str_contains($fallback, 'https://example.invalid/jane/pkg'), true);
    $expect('the fallback has no placeholder and no invented copyright line', str_contains($fallback, '<year>') || str_contains($fallback, '<copyright holders>') || str_contains($fallback, 'Copyright (c)'), false);
    $expect('the fallback keeps the terms', str_contains($fallback, 'Permission is hereby granted.'), true);

    $tree = sys_get_temp_dir().'/notices-meta-'.bin2hex(random_bytes(4));
    mkdir("{$tree}/node_modules/anon", 0777, true);
    file_put_contents("{$tree}/node_modules/anon/package.json", '{"name":"anon","license":"MIT"}');
    $listed = ['pkg:npm/anon@1.0.0' => ['label' => 'npm anon@1.0.0', 'expression' => 'MIT']];
    $thrown = '';
    try {
        notices_entries($listed, [], $tree, ['anon@1.0.0'], [], "MIT License\n\nCopyright (c) <year> <copyright holders>\n\nTerms.\n");
    } catch (LicenceGateInputError $e) {
        $thrown = $e->getMessage();
    }
    $expect('a package without licence file, author and source stops the run', str_contains($thrown, 'anon@1.0.0'), true);
    array_map('unlink', ["{$tree}/node_modules/anon/package.json"]);
    rmdir("{$tree}/node_modules/anon");
    rmdir("{$tree}/node_modules");
    rmdir($tree);

    // M3: a build-only entry that is stale, or that something shipped needs, stops the run.
    $lock = ['lockfileVersion' => 3, 'packages' => ['' => [], 'node_modules/app' => ['version' => '1.0.0', 'dependencies' => ['plugin' => '^1']], 'node_modules/plugin' => ['version' => '1.0.0'], 'node_modules/tool' => ['version' => '1.0.0']]];
    foreach ([
        'stale entry' => [['dependencies' => ['app' => '^1']], ['gone'], 'gone'],
        'needed by a shipped package' => [['dependencies' => ['app' => '^1', 'plugin' => '^1']], ['plugin'], 'plugin'],
    ] as $what => [$manifest, $buildOnly, $needle]) {
        $thrown = '';
        try {
            notices_npm_closure($lock, $manifest, $buildOnly);
        } catch (LicenceGateInputError $e) {
            $thrown = $e->getMessage();
        }
        $expect("build-only check stops on a {$what}", str_contains($thrown, $needle), true);
    }
    $expect('a true build-only root passes', in_array('tool@1.0.0', notices_npm_closure($lock, ['dependencies' => ['app' => '^1', 'tool' => '^1']], ['tool']), true), false);

    // N2: base image texts held against upstream; a new version with the same text passes, a changed text does not.
    $upstream = [
        'https://raw.githubusercontent.com/php/frankenphp/v2.0.0/LICENSE' => "MIT frankenphp\r\n",
        'https://raw.githubusercontent.com/caddyserver/caddy/v3.0.0/LICENSE' => "Apache caddy\n\n",
        'https://raw.githubusercontent.com/php/php-src/php-9.0.1/LICENSE' => "PHP licence  \n",
        'https://example.invalid/vite.tgz' => "Intro of the tool\n\n# Licenses of bundled dependencies\n\n## rolldown\nLicense: MIT\n> rolldown text\n\n---------------------------------------\n\n## vite\nLicense: MIT\n\n> # Vite core license\n> terms\n> SOFTWARE.\n> \n",
    ];
    $fetch = fn (string $url): string => $upstream[$url] ?? throw new NoticeFetchError("cannot read {$url}");
    $kept = [
        'frankenphp-MIT.txt' => "MIT frankenphp\n",
        'caddy-Apache-2.0.txt' => "Apache caddy\n",
        'php-PHP-3.01.txt' => "PHP licence\n",
        'vite-rolldown-MIT.txt' => notices_vite_excerpt($upstream['https://example.invalid/vite.tgz']),
    ];
    $newer = ['frankenphp' => '2.0.0', 'caddy' => '3.0.0', 'php' => '9.0.1'];
    $expect('a new version with the same text passes', notices_compare_upstream($newer, $kept, 'https://example.invalid/vite.tgz', $fetch), []);
    $changed = $kept;
    $changed['caddy-Apache-2.0.txt'] = "Apache caddy, changed\n";
    $expect('a changed text is a finding', count(notices_compare_upstream($newer, $changed, 'https://example.invalid/vite.tgz', $fetch)), 1);
    $changed = $kept;
    $changed['vite-rolldown-MIT.txt'] .= "extra\n";
    $expect('a changed build tool text is a finding', count(notices_compare_upstream($newer, $changed, 'https://example.invalid/vite.tgz', $fetch)), 1);
    $thrown = '';
    try {
        notices_compare_upstream(['frankenphp' => '9.9.9', 'caddy' => '3.0.0', 'php' => '9.0.1'], $kept, 'https://example.invalid/vite.tgz', $fetch);
    } catch (NoticeFetchError $e) {
        $thrown = 'fetch';
    }
    $expect('an upstream that cannot be read is no finding about the text', $thrown, 'fetch');
    $expect('versions come out of the report of the image', notices_image_versions('FrankenPHP v1.14.0 PHP 8.5.13 Caddy v2.11.9 h1:abc'), ['frankenphp' => '1.14.0', 'php' => '8.5.13', 'caddy' => '2.11.9']);
    $expect('the excerpt has no more than the three licences', str_contains(notices_vite_excerpt($upstream['https://example.invalid/vite.tgz']), 'Licenses of bundled dependencies'), false);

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
        if ($command === 'verify-upstream' && count($argv) === 5) {
            $versions = notices_image_versions((string) @file_get_contents($argv[2]));
            $lock = licence_read_json($argv[3]);
            $viteUrl = (string) ($lock['packages']['node_modules/vite']['resolved'] ?? '');
            if ($viteUrl === '') {
                throw new LicenceGateInputError('package-lock.json has no resolved URL for node_modules/vite');
            }
            try {
                $findings = notices_compare_upstream($versions, notices_base_image($argv[4]), $viteUrl, 'notices_fetch');
            } catch (NoticeFetchError $e) {
                fwrite(STDERR, 'UPSTREAM NOT REACHABLE (not a difference in a text): '.$e->getMessage()."\n");

                return 3;
            }
            if ($findings !== []) {
                fwrite(STDERR, "A base image text is not what its upstream has at the version of the image:\n- ".implode("\n- ", $findings)."\nLook at the upstream file and update resources/licenses/base-image/, then regenerate THIRD_PARTY_NOTICES.\n");

                return 1;
            }
            echo 'The base image texts equal their upstream files at FrankenPHP '.$versions['frankenphp'].', PHP '.$versions['php'].', Caddy '.$versions['caddy'].".\n";

            return 0;
        }
        if ($command === 'verify-image' && count($argv) === 4) {
            $notice = @file_get_contents($argv[2]);
            if ($notice === false || trim($notice) === '') {
                fwrite(STDERR, "THIRD_PARTY_NOTICES is missing or empty in the image.\n");

                return 1;
            }
            foreach (NOTICE_BASE_IMAGE_FILES as $file) {
                if (! str_contains($notice, "[{$file}]")) {
                    fwrite(STDERR, "THIRD_PARTY_NOTICES in the image has no text [{$file}] of a component outside Composer and npm.\n");

                    return 1;
                }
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
        ."       php scripts/third_party_notices.php verify-upstream <frankenphp-version.txt> <package-lock.json> <repo-root>\n"
        ."       php scripts/third_party_notices.php --self-test\n");

    return 2;
}

exit(notices_main($_SERVER['argv']));
