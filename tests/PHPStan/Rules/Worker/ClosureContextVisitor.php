<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Worker;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

/**
 * Tells a rule whether a call sits in a closure that is stored for later. A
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
 */
final class ClosureContextVisitor extends NodeVisitorAbstract
{
    public const ATTRIBUTE = 'tesserarr.inDeferredClosure';

    /** Functions that call the closure they get at once. */
    private const IMMEDIATE_FUNCTIONS = ['array_map', 'array_walk', 'array_filter', 'array_reduce', 'call_user_func', 'call_user_func_array', 'tap', 'with', 'value', 'rescue'];

    /** Methods that call the closure they get at once, or once at boot. */
    private const IMMEDIATE_METHODS = ['booted', 'booting', 'each', 'map', 'filter', 'reject', 'reduce', 'flatmap', 'tap', 'when', 'unless', 'pipe'];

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
        if ($call instanceof Node\Expr\FuncCall && ($call->name instanceof Node\Expr\Closure || $call->name instanceof Node\Expr\ArrowFunction)) {
            $this->immediate[spl_object_id($call->name)] = true;

            return;
        }

        $name = match (true) {
            $call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name => strtolower($call->name->toString()),
            ! $call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            default => null,
        };
        $known = $call instanceof Node\Expr\FuncCall ? self::IMMEDIATE_FUNCTIONS : self::IMMEDIATE_METHODS;
        if ($name === null || ! in_array($name, $known, true) || $call->isFirstClassCallable()) {
            return;
        }

        foreach ($call->getArgs() as $arg) {
            if ($arg->value instanceof Node\Expr\Closure || $arg->value instanceof Node\Expr\ArrowFunction) {
                $this->immediate[spl_object_id($arg->value)] = true;
            }
        }
    }
}
