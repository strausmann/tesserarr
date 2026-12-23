<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The `$singletons` property of a service provider binds each entry with
 * `singleton()`, so the same rule applies as to the call
 * (SingletonRequestStateRule): the class takes no request state, no
 * configuration and no container in its constructor. An entry is either
 * `Abstract::class => Concrete::class` or `Concrete::class`. A
 * "worker-safe: <reason>" comment on the entry (or the property) allows it.
 *
 * @implements Rule<InClassNode>
 */
final class ProviderSingletonsRule implements Rule
{
    private const PROVIDER = 'Illuminate\Support\ServiceProvider';

    private readonly RequestState $requestState;

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
        $this->requestState = new RequestState($reflectionProvider);
    }

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->getClassReflection()->is(self::PROVIDER)) {
            return [];
        }
        $property = $node->getOriginalNode()->getProperty('singletons');
        if ($property === null || WorkerSafeComment::justifies($property)) {
            return [];
        }

        $errors = [];
        foreach ($property->props as $item) {
            // `public $singletons = [], $bindings = [...]` is one declaration with two items.
            if ($item->name->toString() !== 'singletons' || ! $item->default instanceof Node\Expr\Array_) {
                continue;
            }
            foreach ($item->default->items as $entry) {
                if (WorkerSafeComment::justifies($entry)) {
                    continue;
                }
                $abstract = $entry->key === null ? null : $this->className($entry->key, $scope);
                $concrete = $this->className($entry->value, $scope);
                if ($concrete === null) {
                    continue;
                }
                $name = $abstract ?? ($entry->key instanceof Node\Scalar\String_ ? $entry->key->value : $concrete);
                foreach ($this->requestState->inConstructorOf($concrete) as $finding) {
                    $errors[] = RuleErrorBuilder::message(sprintf(SingletonRequestStateRule::MESSAGE, $name, $finding))
                        ->identifier('tesserarr.worker.singletonRequestState')
                        ->line($entry->getStartLine())
                        ->build();
                }
            }
        }

        return $errors;
    }

    /**
     * The class an expression names: `Foo::class` or a string that is a known class.
     */
    private function className(Node\Expr $expr, Scope $scope): ?string
    {
        if ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class') {
            return $scope->resolveName($expr->class);
        }
        if ($expr instanceof Node\Scalar\String_ && $this->reflectionProvider->hasClass($expr->value)) {
            return $expr->value;
        }

        return null;
    }
}
