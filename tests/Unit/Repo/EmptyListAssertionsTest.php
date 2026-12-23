<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Tests\Support\Guard\EmptyListAssertions;

// `assertJson(['kinds' => []])` is a subset check, and an empty array is a subset of any array: the
// assertion passes whatever the response holds. This guard keeps such calls out of the suite.
// A token scan sees only an empty list written inside the call; see the class comment for what it misses.

it('keeps subset assertions with an empty expected list out of the test suite', function () {
    $offending = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = $file->getPathname();
        if ($file->getExtension() !== 'php' || $path === __FILE__ || str_contains($path, '/Fixtures/')) {
            continue;
        }
        array_push($offending, ...EmptyListAssertions::scan((string) file_get_contents($path), substr($path, strlen(dirname(__DIR__, 3)) + 1)));
    }

    expect($offending)->toBe([], "An empty list in assertJson/assertJsonFragment matches any list. Use json('…') with toBe([]) or assertJsonCount(0, '…'):\n".implode("\n", $offending));
});

it('names file and line of every empty list in a subset assertion', function (string $call) {
    $source = "<?php\n\n\$this->getJson('/x')\n    ->assertOk()\n    ->{$call};\n";

    expect(EmptyListAssertions::scan($source, 'tests/Feature/ExampleTest.php'))->toBe(['tests/Feature/ExampleTest.php:5']);
})->with([
    'top level' => ["assertJson(['kinds' => []])"],
    'nested' => ["assertJson(['data' => ['items' => []]])"],
    'array() syntax' => ["assertJson(['kinds' => array()])"],
    'fragment' => ["assertJsonFragment(['kinds' => []])"],
    'whitespace inside' => ["assertJson(['kinds' => [ ]])"],
]);

it('accepts exact assertions, filled lists and unrelated empty arrays', function (string $code) {
    expect(EmptyListAssertions::scan("<?php\n{$code};\n", 'f.php'))->toBe([]);
})->with([
    'filled list' => ["\$r->assertJson(['kinds' => ['password_bootstrap']])"],
    'exact count' => ["\$r->assertJsonCount(0, 'kinds')"],
    'exact value' => ["expect(\$r->json('kinds'))->toBe([])"],
    'empty array outside the call' => ["\$x = []; \$r->assertJson(['a' => \$x])"],
    'append is not a literal' => ["\$r->assertJson(['a' => \$rows[]])"],
    'other method' => ["\$r->assertJsonStructure(['data' => []])"],
    'in a string' => ["\$r->assertJson(['a' => '[]'])"],
]);
