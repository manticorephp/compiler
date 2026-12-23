<?php

namespace Compile\Mir;

/**
 * Who keeps a closure's env alive while its body runs. php holds the callee for
 * the whole call: `$cb = null` inside the body of the closure `$cb` held last
 * must not free the captures the body still reads.
 *
 * The body holds it: a closure that captures takes a count on its env at entry
 * and gives it back on every exit, the unwind included. One place covers every
 * way in (a typed or erased callee, a callback, a reflection call). A generator
 * body holds the env (or the captures) in its frame instead.
 *
 * The call site holds a borrowed callee only when evaluating the arguments may
 * drop it before the body is entered ({@see argsRunCode}).
 */
final class ClosureEnvHold
{
    /** Can closure body `$fn` lose its env while it still reads it? Not when nothing in it can drop a value. */
    public static function needed(FunctionDef $fn): bool
    {
        return !self::inert($fn->body);
    }

    /** @param Node[] $args */
    public static function argsRunCode(array $args): bool
    {
        foreach ($args as $a) {
            if (!self::inert($a)) { return true; }
        }
        return false;
    }

    /** Neither runs user code nor releases a value: constants, local reads and scalar operators under plain control flow. */
    private static function inert(Node $n): bool
    {
        $k = $n->kind;
        $op = false;
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL || $k === Node::KIND_DIV
            || $k === Node::KIND_MOD || $k === Node::KIND_NEG || $k === Node::KIND_NOT || $k === Node::KIND_BITOP
            || $k === Node::KIND_BITNOT || $k === Node::KIND_CONCAT || $k === Node::KIND_CMP
            || $k === Node::KIND_SPACESHIP || $k === Node::KIND_CAST) {
            $op = true;
        } elseif ($k === Node::KIND_INCDEC) {
            return $n->type->kind === Type::KIND_INT || $n->type->kind === Type::KIND_FLOAT;
        } elseif ($k !== Node::KIND_INT_CONST && $k !== Node::KIND_FLOAT_CONST && $k !== Node::KIND_STRING_CONST
            && $k !== Node::KIND_BOOL_CONST && $k !== Node::KIND_NULL_CONST && $k !== Node::KIND_LOAD_LOCAL
            && $k !== Node::KIND_RETURN && $k !== Node::KIND_BLOCK && $k !== Node::KIND_IF && $k !== Node::KIND_TERNARY) {
            return false;
        }
        foreach (Walk::children($n) as $c) {
            if ($op && !self::scalar($c->type)) { return false; }
            if (!self::inert($c)) { return false; }
        }
        return true;
    }

    private static function scalar(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || $k === Type::KIND_STRING || $k === Type::KIND_NULL;
    }
}
