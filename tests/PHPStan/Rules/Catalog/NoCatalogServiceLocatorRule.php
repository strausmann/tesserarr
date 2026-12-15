<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Catalog;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The classes that decide or show what a media share holds (GrantGate,
 * LevelBrowser, FolderSearch, BulkGrantAction, GrantRules) are taken as
 * constructor or action parameters, never pulled out of the container by
 * hand (task 21). A hand-pulled instance is invisible to the callers test
 * that counts the entries into the gate, and it is how a second, quieter way
 * to the folders would start. Reports app(X::class), resolve(X::class),
 * App::make(X::class) and ->make/->get/->makeWith/->resolve(X::class) for
 * one of the guarded classes.
 *
 * Limits: a class name built at runtime is not recognised.
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class NoCatalogServiceLocatorRule implements Rule
{
    private const FUNCTIONS = ['app', 'resolve'];

    private const METHODS = ['make', 'get', 'makewith', 'resolve'];

    /**
     * @param  list<string>  $guardedClasses
     * @param  list<string>  $namespaces  where the rule applies (the application code)
     */
    public function __construct(private readonly array $guardedClasses, private readonly array $namespaces) {}

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $namespace = $scope->getNamespace() ?? '';
        if (! array_filter($this->namespaces, fn (string $prefix) => str_starts_with($namespace.'\\', $prefix))) {
            return [];
        }

        $name = match (true) {
            $node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name => in_array($node->name->toLowerString(), self::FUNCTIONS, true) ? $node->name->toLowerString() : null,
            ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier => in_array($node->name->toLowerString(), self::METHODS, true) ? $node->name->toLowerString() : null,
            default => null,
        };
        if ($name === null) {
            return [];
        }

        $first = $node->getArgs()[0]->value ?? null;
        $class = match (true) {
            $first instanceof Node\Expr\ClassConstFetch && $first->class instanceof Node\Name && $first->name instanceof Node\Identifier && $first->name->toLowerString() === 'class' => $scope->resolveName($first->class),
            $first instanceof Node\Scalar\String_ => ltrim($first->value, '\\'),
            default => null,
        };
        if ($class === null || ! in_array($class, $this->guardedClasses, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s is not pulled out of the container by hand: take it as a constructor or action parameter, so that the callers test sees every way to the folders.', $class))
                ->identifier('tesserarr.catalog.serviceLocator')
                ->build(),
        ];
    }
}
