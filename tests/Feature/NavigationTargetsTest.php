<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Every target of the main navigation (resources/js/lib/navigation.ts) is a
// page that exists. A target whose page a later task of the milestone builds
// is listed here with that task; the list shrinks as the pages arrive and is
// empty before a release: the run of the milestone pull request into `main`
// (and every run on `main`) fails while anything is left in it.

/** Target => the task of 0.1.0 that builds its page. */
const NAVIGATION_PENDING = [];

/**
 * The hrefs written in a navigation source: every `href:` with a literal in single quotes, double quotes or
 * backticks (a template without `${}` is a literal too). The `href: string` of a type is no entry.
 *
 * An entry that cannot be read as a literal (a variable, a template with `${}`) is not skipped: it is a target
 * this test cannot check, so it fails and names the entry. Skipping it would leave the check green with a target
 * nobody looked at.
 *
 * @return list<string>
 */
function parseNavigationTargets(string $source): array
{
    preg_match_all('/\bhref:\s*([^,}]+)/', $source, $entries);
    $targets = [];
    foreach ($entries[1] as $entry) {
        $entry = trim($entry);
        if (preg_match('/^string\b/', $entry) === 1) {
            continue;
        }
        if (! preg_match('/^([\'"`])([^\'"`$]*)\1$/', $entry, $literal) || ! str_starts_with($literal[2], '/')) {
            throw new RuntimeException("navigation.ts has an href this test cannot read as a path: {$entry}");
        }
        $targets[] = $literal[2];
    }

    return array_values(array_unique($targets));
}

/**
 * The hrefs written in navigation.ts.
 *
 * @return list<string>
 */
function navigationTargets(): array
{
    return parseNavigationTargets((string) file_get_contents(base_path('resources/js/lib/navigation.ts')));
}

function hasPage(string $path): bool
{
    try {
        $route = Route::getRoutes()->match(Request::create($path, 'GET'));
    } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
        return false;
    }

    return ! $route->isFallback;
}

/** The run checks what goes to `main`: the milestone pull request, or `main` itself. */
function runTargetsMain(): bool
{
    return getenv('GITHUB_BASE_REF') === 'main' || getenv('GITHUB_REF') === 'refs/heads/main';
}

it('reads the targets from navigation.ts', function () {
    expect(navigationTargets())->toContain('/dashboard', '/shared', '/account');
});

it('reads single-quoted, double-quoted and backtick targets', function () {
    expect(parseNavigationTargets("{ href: '/a' }, { href: \"/b\" },\n{ href: `/c` }"))->toBe(['/a', '/b', '/c']);
});

it('ignores the type of an href and reads a target on its own line', function () {
    $source = "type Item = { label: string; href: string; permission?: string };\nconst x = {\n    href:\n        \"/d\",\n};";

    expect(parseNavigationTargets($source))->toBe(['/d']);
});

it('fails on an href it cannot read instead of skipping it', function (string $entry) {
    expect(fn () => parseNavigationTargets("{ href: {$entry} }"))
        ->toThrow(RuntimeException::class, 'cannot read as a path');
})->with([
    'a template with an expression' => ['`/users/${id}`'],
    'a variable' => ['target'],
    'a call' => ['route("x")'],
    'a target without a slash' => ["'users'"],
]);

it('leads every navigation target to a page or names the task that builds it', function () {
    $missing = array_values(array_filter(
        navigationTargets(),
        fn (string $path) => ! hasPage($path) && ! array_key_exists($path, NAVIGATION_PENDING),
    ));

    expect($missing)->toBe([], 'Navigation targets without a page: '.implode(', ', $missing));
});

it('lists only targets that are still in the navigation and still have no page', function () {
    $targets = navigationTargets();
    $stale = array_values(array_filter(
        array_keys(NAVIGATION_PENDING),
        fn (string $path) => ! in_array($path, $targets, true) || hasPage($path),
    ));

    expect($stale)->toBe([], 'Remove from NAVIGATION_PENDING: '.implode(', ', $stale));
});

it('has no pending navigation target when the run goes to main', function () {
    expect(runTargetsMain() ? array_keys(NAVIGATION_PENDING) : [])->toBe([]);
});
