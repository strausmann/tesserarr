<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/**
 * Tells a rule whether a call sits in a closure that is stored for later, and
 * hands the comment above a statement to the call in it. A
 * rule gets no parent node from PHPStan, and the scope does not say which call
 * the enclosing closure was handed to.
 *
 * Every call node gets the attribute {@see self::ATTRIBUTE}: true when, between
 * the call and the method or function around it, there is a closure that does
 * not run where it is written. A closure runs where it is written when it is
 * invoked at once, `(function () { … })()`, or passed to a function or method
 * that calls it at once (array_map(), a collection's each(), the application's
 * booted()). Anything else (a listener, a binding, a callback kept in a
 * variable) runs later, as often as its caller decides.
 *
 * The visitor sees no types, so a method counts only where its name settles it:
 * `booted()`, `booting()`, `each()`, `reduce()`, `tap()`, `pipe()`, `when()` and
 * `unless()` call the closure at once on every receiver Laravel has, as do the
 * eager static helpers `Arr::...` and `Collection::...`, and the sort and walk
 * functions of PHP. `map()`,
 * `filter()` and the like do so on an eager collection (`collect(...)`,
 * `Collection::make(...)`) but are lazy on a LazyCollection, so they count only
 * on a chain that starts at `collect()` or a class called `Collection` and has no
 * `lazy()` in it. Any other receiver stays deferred.
 */
final class ClosureContextVisitor extends NodeVisitorAbstract
{
    /** Static methods of Arr and Collection that call their closure before they return (not macro(), mixin() or the like). */
    private const EAGER_STATIC_METHODS = [
        'first', 'last', 'map', 'mapwithkeys', 'where', 'wherenotnull', 'sortby', 'sort', 'sortdesc', 'sortbydesc', 'times',
        'flatmap', 'filter', 'reject', 'partition', 'every', 'some', 'groupby', 'keyby', 'reduce', 'unique', 'pluck',
    ];

    public const ATTRIBUTE = 'tesserarr.inDeferredClosure';

    /** Functions that call the closure they get at once. */
    private const IMMEDIATE_FUNCTIONS = ['array_map', 'array_walk', 'array_filter', 'array_reduce', 'call_user_func', 'call_user_func_array', 'usort', 'uasort', 'uksort', 'array_walk_recursive', 'array_udiff', 'array_uintersect', 'iterator_apply', 'tap', 'with', 'value', 'rescue'];

    /** Functions whose first argument is a value or an array, and the callback comes after it. */
    private const VALUE_FIRST_FUNCTIONS = ['tap', 'with', 'usort', 'uasort', 'uksort', 'array_walk', 'array_walk_recursive', 'array_filter', 'array_reduce', 'iterator_apply', 'array_udiff', 'array_uintersect'];

    /** Methods that call the closure they get at once, or once at boot, whatever the receiver. */
    private const IMMEDIATE_METHODS = ['booted', 'booting', 'each', 'reduce', 'tap', 'pipe', 'when', 'unless'];

    /** Methods that call the closure at once on an eager collection and later on a lazy one. */
    private const EAGER_COLLECTION_METHODS = ['map', 'filter', 'reject', 'flatmap', 'mapwithkeys', 'mapinto', 'sortby', 'groupby', 'partition'];

    /** Calls that turn a collection lazy. */
    private const LAZY_METHODS = ['lazy', 'cursor', 'lazybyid', 'lazybyiddesc'];

    /**
     * One entry per closure the traversal is inside of: true when it is stored
     * for later. Saved and cleared at a method or function.
     *
     * @var list<bool>
     */
    private array $closures = [];

    /** @var list<list<bool>> */
    private array $outer = [];

    /** @var array<int, true> closures that run where they are written, by object id */
    private array $immediate = [];

    public function beforeTraverse(array $nodes): ?array
    {
        $this->closures = [];
        $this->outer = [];
        $this->immediate = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Node\FunctionLike && ! $node instanceof Node\Expr\Closure && ! $node instanceof Node\Expr\ArrowFunction) {
            $this->outer[] = $this->closures;
            $this->closures = [];

            return null;
        }

        // A call that is a whole statement is justified by the comment above the statement.
        if ($node instanceof Node\Stmt\Expression && $node->getComments() !== []) {
            $node->expr->setAttribute(WorkerSafeComment::STATEMENT_COMMENTS, $node->getComments());
        }

        if ($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) {
            $node->setAttribute(self::ATTRIBUTE, in_array(true, $this->closures, true));
            $this->markImmediateClosures($node);
        }

        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            $this->closures[] = ! isset($this->immediate[spl_object_id($node)]);
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            array_pop($this->closures);
        } elseif ($node instanceof Node\FunctionLike) {
            $this->closures = array_pop($this->outer) ?? [];
        }

        return null;
    }

    private function markImmediateClosures(Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\StaticCall $call): void
    {
        if ($call instanceof Node\Expr\FuncCall && ! $call->isFirstClassCallable()
            && ($call->name instanceof Node\Expr\Closure || $call->name instanceof Node\Expr\ArrowFunction)) {
            $this->immediate[spl_object_id($call->name)] = true;

            return;
        }

        $name = match (true) {
            $call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name => strtolower($call->name->toString()),
            ! $call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            default => null,
        };
        if ($name === null || $call->isFirstClassCallable() || ! $this->callsClosureAtOnce($call, $name)) {
            return;
        }

        // The first argument of these is the value that is handed on, never the callback:
        // `tap(fn () => …, fn () => null)` returns the first closure without calling it.
        $skip = $call instanceof Node\Expr\FuncCall && in_array($name, self::VALUE_FIRST_FUNCTIONS, true) ? 1 : 0;
        foreach (array_slice($call->getArgs(), $skip) as $arg) {
            if ($arg->value instanceof Node\Expr\Closure || $arg->value instanceof Node\Expr\ArrowFunction) {
                $this->immediate[spl_object_id($arg->value)] = true;
            }
        }
    }

    private function callsClosureAtOnce(Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\StaticCall $call, string $name): bool
    {
        if ($call instanceof Node\Expr\FuncCall) {
            return in_array($name, self::IMMEDIATE_FUNCTIONS, true);
        }
        if (in_array($name, self::IMMEDIATE_METHODS, true)) {
            return true;
        }
        // Arr::map(), Arr::first(), Collection::times(): eager helpers.
        if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name
            && in_array($call->class->getLast(), ['Arr', 'Collection'], true)
            && in_array($name, self::EAGER_STATIC_METHODS, true)) {
            return true;
        }

        return $call instanceof Node\Expr\MethodCall
            && in_array($name, self::EAGER_COLLECTION_METHODS, true)
            && $this->startsAtEagerCollection($call->var);
    }

    /**
     * Whether a method chain starts at `collect(...)` or `Collection::...` and
     * never goes lazy on the way.
     */
    private function startsAtEagerCollection(Node\Expr $receiver): bool
    {
        while ($receiver instanceof Node\Expr\MethodCall || $receiver instanceof Node\Expr\NullsafeMethodCall) {
            if ($receiver->name instanceof Node\Identifier && in_array($receiver->name->toLowerString(), self::LAZY_METHODS, true)) {
                return false;
            }
            $receiver = $receiver->var;
        }

        if ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name) {
            return strtolower($receiver->name->toString()) === 'collect';
        }

        return $receiver instanceof Node\Expr\StaticCall && $receiver->class instanceof Node\Name
            && $this->isCollectionClass($receiver->class);
    }

    /**
     * Whether a class reference names an eager collection: `Collection` as
     * written (the visitor runs before PHPStan resolves names, so a `use` import
     * is not applied yet), or `Illuminate\Support\Collection` and the
     * collections of other namespaces that end in `\Collection`.
     */
    private function isCollectionClass(Node\Name $name): bool
    {
        return $name->getLast() === 'Collection';
    }
}
