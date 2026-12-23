<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;

/**
 * What a singleton must not be built from: the request, the signed-in user
 * and the auth guards, the session, the configuration, the locale. Octane
 * resets these per request; a singleton built from them keeps the first
 * request's values (https://laravel.com/docs/13.x/octane#dependency-injection-and-octane).
 */
final class RequestState
{
    /**
     * Types a singleton must not receive, neither in its constructor nor as a
     * parameter of the closure that builds it.
     */
    public const TYPES = [
        'Symfony\Component\HttpFoundation\Request',
        'Illuminate\Contracts\Auth\Factory',
        'Illuminate\Contracts\Auth\Guard',
        'Illuminate\Contracts\Auth\Authenticatable',
        'Illuminate\Contracts\Session\Session',
        'Illuminate\Session\SessionManager',
        'Illuminate\Contracts\Config\Repository',
        'Illuminate\Contracts\Translation\Translator',
        'Illuminate\Contracts\Cookie\Factory',
    ];

    /**
     * Additionally refused in a singleton's constructor: the container. A
     * singleton that keeps it resolves from the boot container forever. The
     * closure that builds a binding gets the container as its parameter, which
     * is fine.
     */
    public const CONSTRUCTOR_ONLY_TYPES = [
        'Illuminate\Contracts\Container\Container',
    ];

    /** Container aliases of the request state. */
    public const ALIASES = ['request', 'auth', 'auth.driver', 'session', 'session.store', 'config', 'translator', 'cookie'];

    /** Helper functions that read request state. */
    public const HELPERS = ['request', 'auth', 'session', 'config', 'cookie', 'trans', '__', 'trans_choice'];

    /** Helper functions that resolve from the container by name. */
    public const RESOLVERS = ['app', 'resolve'];

    /** Facades of the request state, and the locale methods of App. */
    public const FACADES = [
        'Illuminate\Support\Facades\Auth',
        'Illuminate\Support\Facades\Request',
        'Illuminate\Support\Facades\Session',
        'Illuminate\Support\Facades\Config',
        'Illuminate\Support\Facades\Cookie',
        'Illuminate\Support\Facades\Lang',
    ];

    public const LOCALE_METHODS = ['getLocale', 'currentLocale', 'getFallbackLocale'];

    /** Container methods that resolve a binding. */
    public const MAKE_METHODS = ['make', 'makeWith', 'get', 'build'];

    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    /**
     * Constructor parameters of $class that receive request state.
     *
     * @return list<string> one description per parameter
     */
    public function inConstructorOf(string $class): array
    {
        if (! $this->reflectionProvider->hasClass($class)) {
            return [];
        }

        return self::constructorFindings($this->reflectionProvider->getClass($class), $this->reflectionProvider);
    }

    /**
     * @return list<string>
     */
    public static function constructorFindings(ClassReflection $class, ReflectionProvider $reflectionProvider): array
    {
        if (! $class->hasConstructor()) {
            return [];
        }

        $findings = [];
        foreach ($class->getConstructor()->getOnlyVariant()->getParameters() as $parameter) {
            foreach ($parameter->getType()->getObjectClassNames() as $typeName) {
                $hit = self::matches($typeName, [...self::TYPES, ...self::CONSTRUCTOR_ONLY_TYPES], $reflectionProvider);
                if ($hit) {
                    $findings[] = sprintf('constructor parameter $%s: %s', $parameter->getName(), $typeName);
                }
            }
        }

        return $findings;
    }

    /**
     * Places in a binding closure that read request state.
     *
     * @return list<string>
     */
    public function inClosure(Node\Expr\Closure|Node\Expr\ArrowFunction $closure, Scope $scope): array
    {
        $findings = [];
        foreach ($closure->params as $param) {
            if ($param->type instanceof Node\Name && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $typeName = $scope->resolveName($param->type);
                if (self::matches($typeName, self::TYPES, $this->reflectionProvider)) {
                    $findings[] = sprintf('closure parameter $%s: %s', $param->var->name, $typeName);
                }
            }
        }

        $this->collectReads(self::bodyOf($closure), $scope, $findings);

        return $findings;
    }

    /**
     * The classes a binding closure hands out: `new X(...)`, `$app->make(X::class)`
     * and `app(X::class)`, returned directly or through a variable assigned
     * from one of them in the closure. Their constructors take the request
     * state the closure itself never names.
     *
     * The assignments are followed in source order, per return statement: after
     * `if (...) { return $service; } $service = new Other;` the first return
     * still hands out the first class. A branch, a loop body and a `try` may or
     * may not have run, so a variable holds every class any of them assigned.
     *
     * @return list<string>
     */
    public function returnedClasses(Node\Expr\Closure|Node\Expr\ArrowFunction $closure, Scope $scope): array
    {
        $returned = [];
        if ($closure instanceof Node\Expr\ArrowFunction) {
            $this->recordReturn($closure->expr, [], $scope, $returned);
        } else {
            $this->followStatements($closure->stmts, [], $scope, $returned);
        }

        return array_values(array_unique($returned));
    }

    /**
     * @param  array<mixed>  $statements
     * @param  array<string, list<string>>  $state  variable name => classes it may hold here
     * @param  list<string>  $returned
     * @return array<string, list<string>> the state after the statements
     */
    private function followStatements(array $statements, array $state, Scope $scope, array &$returned): array
    {
        foreach ($statements as $statement) {
            if (! $statement instanceof Node\Stmt) {
                continue;
            }
            $state = $this->followStatement($statement, $state, $scope, $returned);
        }

        return $state;
    }

    /**
     * @param  array<string, list<string>>  $state
     * @param  list<string>  $returned
     * @return array<string, list<string>>
     */
    private function followStatement(Node\Stmt $statement, array $state, Scope $scope, array &$returned): array
    {
        if ($statement instanceof Node\Stmt\Return_) {
            if ($statement->expr !== null) {
                $this->recordReturn($statement->expr, $state, $scope, $returned);
            }

            return $state;
        }

        if ($statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Assign
            && $statement->expr->var instanceof Node\Expr\Variable && is_string($statement->expr->var->name)) {
            $class = $this->builtClass($statement->expr->expr, $scope);
            if ($class === null) {
                unset($state[$statement->expr->var->name]);
            } else {
                $state[$statement->expr->var->name] = [$class];
            }

            return $state;
        }

        if ($statement instanceof Node\Stmt\If_) {
            $branches = [$this->followStatements($statement->stmts, $state, $scope, $returned)];
            foreach ($statement->elseifs as $elseif) {
                $branches[] = $this->followStatements($elseif->stmts, $state, $scope, $returned);
            }
            $branches[] = $statement->else === null ? $state : $this->followStatements($statement->else->stmts, $state, $scope, $returned);

            return self::merge($branches);
        }

        if ($statement instanceof Node\Stmt\Switch_) {
            $branches = [$state];
            foreach ($statement->cases as $case) {
                $branches[] = $this->followStatements($case->stmts, $state, $scope, $returned);
            }

            return self::merge($branches);
        }

        if ($statement instanceof Node\Stmt\TryCatch) {
            $afterTry = $this->followStatements($statement->stmts, $state, $scope, $returned);
            $branches = [$state, $afterTry];
            foreach ($statement->catches as $catch) {
                $branches[] = $this->followStatements($catch->stmts, self::merge([$state, $afterTry]), $scope, $returned);
            }
            $merged = self::merge($branches);

            return $statement->finally === null ? $merged : $this->followStatements($statement->finally->stmts, $merged, $scope, $returned);
        }

        if ($statement instanceof Node\Stmt\Foreach_ || $statement instanceof Node\Stmt\While_
            || $statement instanceof Node\Stmt\For_ || $statement instanceof Node\Stmt\Do_) {
            return self::merge([$state, $this->followStatements($statement->stmts, $state, $scope, $returned)]);
        }

        if ($statement instanceof Node\Stmt\Block) {
            return $this->followStatements($statement->stmts, $state, $scope, $returned);
        }

        return $state;
    }

    /**
     * @param  list<array<string, list<string>>>  $states
     * @return array<string, list<string>>
     */
    private static function merge(array $states): array
    {
        $merged = [];
        foreach ($states as $state) {
            foreach ($state as $name => $classes) {
                $merged[$name] = array_values(array_unique([...($merged[$name] ?? []), ...$classes]));
            }
        }

        return $merged;
    }

    /**
     * @param  array<string, list<string>>  $state
     * @param  list<string>  $returned
     */
    private function recordReturn(Node\Expr $expr, array $state, Scope $scope, array &$returned): void
    {
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            array_push($returned, ...($state[$expr->name] ?? []));

            return;
        }
        $class = $this->builtClass($expr, $scope);
        if ($class !== null) {
            $returned[] = $class;
        }
    }

    /**
     * The class an expression builds: `new X`, or a container lookup of
     * `X::class` (`make`, `makeWith`, `get`, `build`, `app()`, `resolve()`).
     */
    private function builtClass(Node\Expr $expr, Scope $scope): ?string
    {
        if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name) {
            return $scope->resolveName($expr->class);
        }

        $isLookup = ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name
                && in_array(strtolower($expr->name->toString()), self::RESOLVERS, true))
            || ($expr instanceof Node\Expr\MethodCall && $expr->name instanceof Node\Identifier
                && in_array($expr->name->toString(), self::MAKE_METHODS, true) && $this->mayBeContainer($expr->var, $scope));
        if (! $isLookup) {
            return null;
        }

        $arg = $expr->getArgs()[0]->value ?? null;
        if ($arg instanceof Node\Expr\ClassConstFetch && $arg->class instanceof Node\Name
            && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class') {
            return $scope->resolveName($arg->class);
        }

        return null;
    }

    /**
     * Walks what runs while the binding is built. A closure inside the body is
     * deferred (the service may call it per use) and is skipped, unless it is
     * invoked right there: `(fn () => request()->ip())()` runs at construction.
     *
     * @param  array<mixed>  $nodes
     * @param  list<string>  $findings
     */
    private function collectReads(array $nodes, Scope $scope, array &$findings): void
    {
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $this->collectReads($node, $scope, $findings);

                continue;
            }
            if (! $node instanceof Node) {
                continue;
            }
            if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
                continue;
            }
            if ($node instanceof Node\Expr\FuncCall
                && ($node->name instanceof Node\Expr\Closure || $node->name instanceof Node\Expr\ArrowFunction)) {
                $this->collectReads(self::bodyOf($node->name), $scope, $findings);
                $this->collectReads($node->args, $scope, $findings);

                continue;
            }

            $finding = $this->readOf($node, $scope);
            if ($finding !== null) {
                $findings[] = $finding;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $this->collectReads([$node->{$name}], $scope, $findings);
            }
        }
    }

    /**
     * @return array<Node>
     */
    private static function bodyOf(Node\Expr\Closure|Node\Expr\ArrowFunction $closure): array
    {
        return $closure instanceof Node\Expr\ArrowFunction ? [$closure->expr] : $closure->stmts;
    }

    private function readOf(Node $node, Scope $scope): ?string
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $function = strtolower($node->name->toString());
            if (in_array($function, self::HELPERS, true)) {
                return $function.'()';
            }
            if (in_array($function, self::RESOLVERS, true)) {
                $target = $this->resolvedTarget($node->getArgs()[0] ?? null, $scope);

                return $target === null ? null : $function.'('.$target.')';
            }
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $class = FacadeAlias::resolve($scope->resolveName($node->class));
            $method = $node->name->toString();
            if (in_array($class, self::FACADES, true)
                || ($class === 'Illuminate\Support\Facades\App' && in_array($method, self::LOCALE_METHODS, true))) {
                return $class.'::'.$method.'()';
            }
        }

        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $method = $node->name->toString();
            if (in_array($method, self::MAKE_METHODS, true) && $this->mayBeContainer($node->var, $scope)) {
                $target = $this->resolvedTarget($node->getArgs()[0] ?? null, $scope);

                return $target === null ? null : 'make('.$target.')';
            }
            if (in_array($method, self::LOCALE_METHODS, true)) {
                return $method.'()';
            }
        }

        if ($node instanceof Node\Expr\ArrayDimFetch && $node->dim instanceof Node\Scalar\String_
            && in_array($node->dim->value, self::ALIASES, true) && $node->var instanceof Node\Expr\Variable
            && is_string($node->var->name) && $this->mayBeContainer($node->var, $scope)) {
            return sprintf("\$%s['%s']", $node->var->name, $node->dim->value);
        }

        return null;
    }

    /**
     * Whether a lookup receiver can be the container: a container type, or a
     * value whose type is unknown (an untyped `$app`). A local array or another
     * object is not, so `$values['config']` and `$settings->get('config')`
     * read no request state.
     */
    private function mayBeContainer(Node\Expr $receiver, Scope $scope): bool
    {
        return ! (new ObjectType('Illuminate\Contracts\Container\Container'))
            ->isSuperTypeOf($scope->getType($receiver))
            ->no();
    }

    /**
     * The name of the request state a resolver argument points to, or null.
     */
    private function resolvedTarget(?Node\Arg $arg, Scope $scope): ?string
    {
        if ($arg === null) {
            return null;
        }
        if ($arg->value instanceof Node\Scalar\String_) {
            $name = $arg->value->value;

            return in_array($name, self::ALIASES, true) || self::matches($name, self::TYPES, $this->reflectionProvider) ? $name : null;
        }
        if ($arg->value instanceof Node\Expr\ClassConstFetch && $arg->value->class instanceof Node\Name
            && $arg->value->name instanceof Node\Identifier && $arg->value->name->toLowerString() === 'class') {
            $name = $scope->resolveName($arg->value->class);

            return self::matches($name, self::TYPES, $this->reflectionProvider) ? $name : null;
        }

        return null;
    }

    /**
     * @param  list<string>  $types
     */
    private static function matches(string $typeName, array $types, ReflectionProvider $reflectionProvider): bool
    {
        if (! $reflectionProvider->hasClass($typeName)) {
            return false;
        }
        $class = $reflectionProvider->getClass($typeName);
        foreach ($types as $type) {
            if ($class->is($type)) {
                return true;
            }
        }

        return false;
    }
}
