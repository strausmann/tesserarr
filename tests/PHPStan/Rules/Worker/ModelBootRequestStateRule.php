<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A model boots once per worker: boot(), booted() and the boot<Trait>()
 * methods of its traits run for the first query and never again
 * (Model::$booted is static). Request state read there, outside a closure,
 * is the first request's value; a global scope or a model event built from
 * it applies it to every later user. Inside the scope or event closure it is
 * read per query and is fine.
 *
 * The same holds for a scope class that reads request state in its
 * constructor: booted() builds it once.
 *
 * Request state here: auth(), request(), session(), the Auth, Request and
 * Session facades (also by their global aliases, `\Auth::id()`), and the same
 * looked up by name in the container: `app('auth')`, `resolve('request')`,
 * `app()->make(Guard::class)`.
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class ModelBootRequestStateRule implements Rule
{
    private const HELPERS = ['auth', 'request', 'session'];

    private const FACADES = [
        'Illuminate\Support\Facades\Auth',
        'Illuminate\Support\Facades\Request',
        'Illuminate\Support\Facades\Session',
    ];

    /** Container names of the request, the guard and the session, for `app('auth')` and `$container->make('request')`. */
    private const ALIASES = ['auth', 'auth.driver', 'request', 'session', 'session.store'];

    /** The same by class, for `app(Guard::class)`. */
    private const CLASSES = [
        'Illuminate\Http\Request',
        'Symfony\Component\HttpFoundation\Request',
        'Illuminate\Auth\AuthManager',
        'Illuminate\Contracts\Auth\Factory',
        'Illuminate\Contracts\Auth\Guard',
        'Illuminate\Contracts\Auth\StatefulGuard',
        'Illuminate\Contracts\Session\Session',
        'Illuminate\Session\SessionManager',
        'Illuminate\Session\Store',
    ];

    private const RESOLVERS = ['app', 'resolve'];

    private const MAKE_METHODS = ['make', 'makeWith', 'get'];

    private const APP_FACADE = 'Illuminate\Support\Facades\App';

    private const MODEL = 'Illuminate\Database\Eloquent\Model';

    private const SCOPE = 'Illuminate\Database\Eloquent\Scope';

    private const BOOT = '%s reads request state (%s) in %s(), which runs once per worker: the value of the first request stays in every scope and listener it builds. Read it inside the closure, or justify it with a @phpstan-ignore and a reason.';

    private const SCOPE_CONSTRUCTOR = 'Scope %s reads request state (%s) in its constructor, and a scope is built once in booted(). Read it in apply(), or justify it with a @phpstan-ignore and a reason.';

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $scope->isInClass() || $scope->isInAnonymousFunction() || $scope->getFunction() === null) {
            return [];
        }
        $read = $this->requestRead($node, $scope);
        if ($read === null) {
            return [];
        }

        $class = $scope->getClassReflection();
        $method = $scope->getFunction()->getName();

        if ($class->is(self::MODEL) && str_starts_with(strtolower($method), 'boot')) {
            $message = sprintf(self::BOOT, 'Model '.$class->getDisplayName(), $read, $method);
        } elseif ($class->implementsInterface(self::SCOPE) && $method === '__construct') {
            $message = sprintf(self::SCOPE_CONSTRUCTOR, $class->getDisplayName(), $read);
        } else {
            return [];
        }

        return [RuleErrorBuilder::message($message)->identifier('tesserarr.worker.bootRequestState')->build()];
    }

    private function requestRead(Node $node, Scope $scope): ?string
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $function = strtolower($node->name->toString());
            if (in_array($function, self::HELPERS, true)) {
                return $function.'()';
            }
            if (in_array($function, self::RESOLVERS, true)) {
                $target = $this->lookupTarget($node, $scope);

                return $target === null ? null : sprintf('%s(%s)', $function, $target);
            }

            return null;
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $class = FacadeAlias::resolve($scope->resolveName($node->class));
            if (in_array($class, self::FACADES, true)) {
                return $class.'::'.$node->name->toString().'()';
            }
            if ($class === self::APP_FACADE && in_array($node->name->toString(), self::MAKE_METHODS, true)) {
                $target = $this->lookupTarget($node, $scope);

                return $target === null ? null : sprintf('%s::%s(%s)', $class, $node->name->toString(), $target);
            }

            return null;
        }

        // app()->make('auth'): the container is the result of an argument-less app().
        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier
            && in_array($node->name->toString(), self::MAKE_METHODS, true)
            && $node->var instanceof Node\Expr\FuncCall && $node->var->name instanceof Node\Name
            && in_array(strtolower($node->var->name->toString()), self::RESOLVERS, true) && $node->var->getArgs() === []) {
            $target = $this->lookupTarget($node, $scope);

            return $target === null ? null : sprintf('app()->%s(%s)', $node->name->toString(), $target);
        }

        return null;
    }

    /**
     * The request state a container lookup names in its first argument
     * (`'auth'`, `Guard::class`), or null for any other lookup.
     */
    private function lookupTarget(Node\Expr\CallLike $call, Scope $scope): ?string
    {
        $arg = $call->getArgs()[0]->value ?? null;
        if ($arg instanceof Node\Scalar\String_ && in_array($arg->value, self::ALIASES, true)) {
            return "'".$arg->value."'";
        }
        if ($arg instanceof Node\Expr\ClassConstFetch && $arg->class instanceof Node\Name
            && $arg->name instanceof Node\Identifier && $arg->name->toLowerString() === 'class') {
            $class = $scope->resolveName($arg->class);

            return in_array($class, self::CLASSES, true) ? $class : null;
        }

        return null;
    }
}
