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
use PHPStan\Type\TypeUtils;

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

    /**
     * States seen along the way while the body of a try block is followed, null outside one.
     *
     * @var list<array<string, list<string>>>|null
     */
    private ?array $trail = null;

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
            foreach (TypeUtils::flattenTypes($parameter->getType()) as $member) {
                foreach ($member->getObjectClassNames() as $typeName) {
                    $hit = self::matches($typeName, [...self::TYPES, ...self::CONSTRUCTOR_ONLY_TYPES], $reflectionProvider);
                    if ($hit) {
                        $findings[] = sprintf('constructor parameter $%s: %s', $parameter->getName(), $typeName);
                    }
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
            if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                foreach (self::typeNames($param->type) as $name) {
                    $typeName = $scope->resolveName($name);
                    if (self::matches($typeName, self::TYPES, $this->reflectionProvider)) {
                        $findings[] = sprintf('closure parameter $%s: %s', $param->var->name, $typeName);
                    }
                }
            }
        }

        $this->collectReads(self::bodyOf($closure), $scope, $findings);

        return $findings;
    }

    /**
     * The class names in a parameter type: `X`, `?X`, `X|null`, `X&Y`.
     *
     * @return list<Node\Name>
     */
    private static function typeNames(Node\ComplexType|Node\Identifier|Node\Name|null $type): array
    {
        if ($type instanceof Node\Name) {
            return [$type];
        }
        if ($type instanceof Node\NullableType) {
            return self::typeNames($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            return array_merge(...array_map(self::typeNames(...), $type->types));
        }

        return [];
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
     * @param  array<string, list<string>>  $state  classes the variables hold when the closure starts (a with() parameter)
     * @return list<string>
     */
    public function returnedClasses(Node\Expr\Closure|Node\Expr\ArrowFunction $closure, Scope $scope, array $state = []): array
    {
        $returned = [];
        if ($closure instanceof Node\Expr\ArrowFunction) {
            $this->recordReturn($closure->expr, $state, $scope, $returned);
        } else {
            $this->followStatements($closure->stmts, $state, $scope, $returned);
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
            // Inside a try body every state along the way may be the one a catch block starts from.
            if ($this->trail !== null) {
                $this->trail[] = $state;
            }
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
            $classes = $this->builtClasses($statement->expr->expr, $state, $scope);
            if ($classes === []) {
                unset($state[$statement->expr->var->name]);
            } else {
                $state[$statement->expr->var->name] = array_values(array_unique($classes));
            }

            return $state;
        }

        if ($statement instanceof Node\Stmt\If_) {
            // A branch that returns or throws never reaches the code after the if.
            $branches = [];
            $blocks = [$statement->stmts, ...array_map(fn ($elseif) => $elseif->stmts, $statement->elseifs), ...($statement->else === null ? [] : [$statement->else->stmts])];
            foreach ($blocks as $block) {
                $end = $this->followStatements($block, $state, $scope, $returned);
                if (! self::terminates($block)) {
                    $branches[] = $end;
                }
            }
            if ($statement->else === null) {
                $branches[] = $state;
            }

            return self::merge($branches);
        }

        if ($statement instanceof Node\Stmt\Switch_) {
            // A case without break, return or throw falls into the next one, which then starts
            // from the state the previous case ended in as well as from the state at the switch.
            $branches = [$state];
            $fallThrough = null;
            foreach ($statement->cases as $case) {
                $start = $fallThrough === null ? $state : self::merge([$state, $fallThrough]);
                $end = $this->followStatements($case->stmts, $start, $scope, $returned);
                if (! self::terminates($case->stmts)) {
                    $branches[] = $end;
                }
                $last = $case->stmts === [] ? null : $case->stmts[array_key_last($case->stmts)];
                $leaves = $last instanceof Node\Stmt\Break_ || $last instanceof Node\Stmt\Return_
                    || $last instanceof Node\Stmt\Continue_ || ($last instanceof Node\Stmt\Expression && $last->expr instanceof Node\Expr\Throw_);
                $fallThrough = $leaves ? null : $end;
            }

            return self::merge($branches);
        }

        if ($statement instanceof Node\Stmt\TryCatch) {
            $outer = $this->trail;
            $this->trail = [$state];
            $afterTry = $this->followStatements($statement->stmts, $state, $scope, $returned);
            $alongTheWay = self::merge($this->trail);
            $this->trail = $outer;
            $branches = [$state, $afterTry];
            foreach ($statement->catches as $catch) {
                $branches[] = $this->followStatements($catch->stmts, self::merge([$state, $afterTry, $alongTheWay]), $scope, $returned);
            }
            $merged = self::merge($branches);

            return $statement->finally === null ? $merged : $this->followStatements($statement->finally->stmts, $merged, $scope, $returned);
        }

        if ($statement instanceof Node\Stmt\Foreach_ || $statement instanceof Node\Stmt\While_
            || $statement instanceof Node\Stmt\For_ || $statement instanceof Node\Stmt\Do_) {
            // A second pass starts from what the first one assigned: a return on a later iteration
            // sees the assignments of the earlier ones.
            $entry = $state;
            if ($statement instanceof Node\Stmt\Foreach_ && $statement->valueVar instanceof Node\Expr\Variable && is_string($statement->valueVar->name)) {
                // The loop variable holds an element of the iterable, not what it held before.
                $entry[$statement->valueVar->name] = array_values(array_unique($scope->getType($statement->expr)->getIterableValueType()->getObjectClassNames()));
            }
            $once = $this->followStatements($statement->stmts, $entry, $scope, $returned);
            $twice = $this->followStatements($statement->stmts, self::merge([$entry, $once]), $scope, $returned);

            return self::merge([$state, $once, $twice]);
        }

        if ($statement instanceof Node\Stmt\Block) {
            return $this->followStatements($statement->stmts, $state, $scope, $returned);
        }

        return $state;
    }

    /**
     * Whether a block ends in a return or a throw, so the code after it is not reached from it.
     *
     * @param  array<mixed>  $statements
     */
    private static function terminates(array $statements): bool
    {
        $last = $statements === [] ? null : $statements[array_key_last($statements)];

        return $last instanceof Node\Stmt\Return_
            || ($last instanceof Node\Stmt\Expression && $last->expr instanceof Node\Expr\Throw_);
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
        array_push($returned, ...$this->builtClasses($expr, $state, $scope));
    }

    /**
     * The classes an expression may build, after following the ways to pick one:
     * `new X`, a container lookup of `X::class` (`make`, `makeWith`, `get`,
     * `build`, `app()`, `resolve()`), a variable assigned from one of them, both
     * arms of `?:` and `??` and of a ternary, every arm of `match`, and the
     * first argument of `tap()` and `with()`.
     *
     * @param  array<string, list<string>>  $state
     * @return list<string>
     */
    private function builtClasses(Node\Expr $expr, array $state, Scope $scope): array
    {
        if ($expr instanceof Node\Expr\Variable) {
            return is_string($expr->name) ? ($state[$expr->name] ?? []) : [];
        }
        if ($expr instanceof Node\Expr\Ternary) {
            return [
                ...$this->builtClasses($expr->if ?? $expr->cond, $state, $scope),
                ...$this->builtClasses($expr->else, $state, $scope),
            ];
        }
        if ($expr instanceof Node\Expr\BinaryOp\Coalesce) {
            return [...$this->builtClasses($expr->left, $state, $scope), ...$this->builtClasses($expr->right, $state, $scope)];
        }
        if ($expr instanceof Node\Expr\Match_) {
            $classes = [];
            foreach ($expr->arms as $arm) {
                array_push($classes, ...$this->builtClasses($arm->body, $state, $scope));
            }

            return $classes;
        }
        if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name) {
            return [$scope->resolveName($expr->class)];
        }
        if (! $expr instanceof Node\Expr\CallLike || $expr->isFirstClassCallable()) {
            return [];
        }

        $first = $expr->getArgs()[0]->value ?? null;
        $function = $expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name ? strtolower($expr->name->toString()) : null;
        $callback = $expr->getArgs()[1]->value ?? null;
        // with($value, $callback) returns what the callback returns; with($value) and tap() return $value.
        if ($function === 'with' && ($callback instanceof Node\Expr\Closure || $callback instanceof Node\Expr\ArrowFunction)) {
            // The callback's first parameter holds the value that was passed in.
            $parameter = $callback->params[0]->var ?? null;
            $seed = $parameter instanceof Node\Expr\Variable && is_string($parameter->name) && $first !== null
                ? [$parameter->name => $this->builtClasses($first, $state, $scope)] : [];
            // A variable the callback captures keeps what it held; the parameter overrides it.
            $seed = [...$state, ...$seed];

            return $this->returnedClasses($callback, $scope, $seed);
        }
        if (in_array($function, ['tap', 'with'], true) && $first !== null) {
            return $this->builtClasses($first, $state, $scope);
        }

        $isLookup = ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name
                && in_array(strtolower($expr->name->toString()), self::RESOLVERS, true))
            || ($expr instanceof Node\Expr\MethodCall && $expr->name instanceof Node\Identifier
                && in_array($expr->name->toString(), self::MAKE_METHODS, true) && $this->mayBeContainer($expr->var, $scope))
            || ($expr instanceof Node\Expr\StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier
                && in_array($expr->name->toString(), self::MAKE_METHODS, true)
                && FacadeAlias::resolve($scope->resolveName($expr->class)) === 'Illuminate\Support\Facades\App');
        if ($isLookup && $first instanceof Node\Expr\ClassConstFetch && $first->class instanceof Node\Name
            && $first->name instanceof Node\Identifier && $first->name->toLowerString() === 'class') {
            return [$scope->resolveName($first->class)];
        }

        return [];
    }

    /**
     * What an argument expression reads of the request state or builds from it:
     * the reads in it and the constructors of the classes it builds (`new X`).
     * For `$app->instance('x', new X(request()))`.
     *
     * @return list<string>
     */
    public function inExpression(Node\Expr $expr, Scope $scope): array
    {
        $findings = [];
        $this->collectReads([$expr], $scope, $findings);
        if ($findings === []) {
            // What the code says (`new X`, `make(X::class)`), and what PHPStan knows of an
            // object held in a variable or returned by a call.
            $classes = [...$this->builtClasses($expr, [], $scope), ...$scope->getType($expr)->getObjectClassNames()];
            foreach (array_unique($classes) as $class) {
                // The object may be request state itself (a user, a session), not only hold it.
                if (self::matches($class, self::TYPES, $this->reflectionProvider)) {
                    $findings[] = 'the instance is of the request-state type '.$class;
                }
                array_push($findings, ...$this->inConstructorOf($class));
            }
        }

        return $findings;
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

    /**
     * What a node reads of the request state, or null: the one set of reading
     * ways for the singleton rules and the model and scope rule (a helper, a
     * facade, a container lookup by name or class, `$app['request']`, the locale).
     *
     * @param  bool  $withConfiguration  also count the configuration (`config()`, the
     *                                   Config facade, the repository): a singleton must not be built from it,
     *                                   but a model may read it once at boot
     */
    public function readOf(Node $node, Scope $scope, bool $withConfiguration = true): ?string
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $function = strtolower($node->name->toString());
            if (in_array($function, self::HELPERS, true) && ($withConfiguration || $function !== 'config')) {
                return $function.'()';
            }
            if (in_array($function, self::RESOLVERS, true) && ! $node->isFirstClassCallable()) {
                $target = $this->resolvedTarget($node->getArgs()[0] ?? null, $scope, $withConfiguration);

                return $target === null ? null : $function.'('.$target.')';
            }
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $class = FacadeAlias::resolve($scope->resolveName($node->class));
            $method = $node->name->toString();
            $app = $class === 'Illuminate\Support\Facades\App';
            if ($app && in_array($method, self::MAKE_METHODS, true) && ! $node->isFirstClassCallable()) {
                $target = $this->resolvedTarget($node->getArgs()[0] ?? null, $scope, $withConfiguration);

                return $target === null ? null : $class.'::'.$method.'('.$target.')';
            }
            if ((in_array($class, self::FACADES, true) && ($withConfiguration || $class !== 'Illuminate\Support\Facades\Config'))
                || ($app && in_array($method, self::LOCALE_METHODS, true))) {
                return $class.'::'.$method.'()';
            }
        }

        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $method = $node->name->toString();
            if (in_array($method, self::MAKE_METHODS, true) && ! $node->isFirstClassCallable() && $this->mayBeContainer($node->var, $scope)) {
                $target = $this->resolvedTarget($node->getArgs()[0] ?? null, $scope, $withConfiguration);

                return $target === null ? null : 'make('.$target.')';
            }
            if (in_array($method, self::LOCALE_METHODS, true)) {
                return $method.'()';
            }
        }

        if ($node instanceof Node\Expr\ArrayDimFetch && $node->dim instanceof Node\Scalar\String_
            && in_array($node->dim->value, self::ALIASES, true) && ($withConfiguration || ! self::isConfiguration($node->dim->value))
            && $this->mayBeContainer($node->var, $scope)) {
            $receiver = $node->var instanceof Node\Expr\Variable && is_string($node->var->name) ? '$'.$node->var->name : 'container';

            return sprintf("%s['%s']", $receiver, $node->dim->value);
        }

        return null;
    }

    private static function isConfiguration(string $name): bool
    {
        return $name === 'config' || $name === 'Illuminate\Contracts\Config\Repository';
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
    private function resolvedTarget(?Node\Arg $arg, Scope $scope, bool $withConfiguration = true): ?string
    {
        if ($arg === null) {
            return null;
        }
        $name = null;
        $quoted = false;
        if ($arg->value instanceof Node\Scalar\String_) {
            $name = in_array($arg->value->value, self::ALIASES, true) || self::matches($arg->value->value, self::TYPES, $this->reflectionProvider)
                ? $arg->value->value : null;
            $quoted = $name !== null && in_array($name, self::ALIASES, true);
        } elseif ($arg->value instanceof Node\Expr\ClassConstFetch && $arg->value->class instanceof Node\Name
            && $arg->value->name instanceof Node\Identifier && $arg->value->name->toLowerString() === 'class') {
            $resolved = $scope->resolveName($arg->value->class);
            $name = self::matches($resolved, self::TYPES, $this->reflectionProvider) ? $resolved : null;
        }

        if ($name !== null && ! $withConfiguration
            && (self::isConfiguration($name) || self::matches($name, ['Illuminate\\Contracts\\Config\\Repository'], $this->reflectionProvider))) {
            return null;
        }

        return $quoted ? "'".$name."'" : $name;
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
