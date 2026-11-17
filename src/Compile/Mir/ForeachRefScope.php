<?php

namespace Compile\Mir;

/**
 * Is a by-ref `foreach ($a as &$v)` SCOPED — is php's element reference unobservable outside the loop?
 *
 * php makes every visited element a reference slot shared with `$v`, and leaves `$v` bound to the last
 * one: a later `foreach ($a as $v)`, `$v = 99`, or a copy of `$a` written afterwards sees that binding
 * (docs/design/native/references.md §1, issue #720). A loop is scoped when none of that can happen:
 *
 * 1. the subject is a plain local, not a module cell, not a reference endpoint;
 * 2. the body never names the subject, and binds `$v` to nothing else (no alias, element / cell
 *    reference, unset, by-ref capture);
 * 3. from the loop on (from the outermost enclosing loop, when it is nested in one) `$v` is only unset or rebound by another by-ref foreach, and every use of the
 *    subject is a whole store, an element read / write / isset / unset, a foreach subject, or an
 *    argument of a builtin that only borrows its array ({@see EscapeSummaries::borrowsArrayArg}) —
 *    never a copy.
 *
 * Shape only (no types), blind to the ownership plan's memory ops: the front end decides with it before
 * inference, the native backend asks again on the final MIR and gets the same answer. A non-scoped loop binds
 * `$v = &$a[$k]` per iteration ({@see Passes\LowerStmts::foreachBindRef}); a scoped one keeps the cheaper
 * value-copy form, and the native backend lowers it as an element address.
 */
final class ForeachRefScope
{
    public static function scoped(Foreach_ $fe, FunctionDef $fn): bool
    {
        $arr = $fe->array;
        if (!$fe->byRef || $fe->genSlotBase >= 0 || !($arr instanceof LoadLocal)) {
            return false;
        }
        $s = $arr->name;
        $v = $fe->valueVar;
        if ($s === $v || $fe->keyVar === $s || $fe->keyVar === $v) {
            return false;
        }
        foreach ($fn->params as $p) {
            if ($p->byRef && $p->name === $s) {
                return false;
            }
        }
        if (!self::bodyOk($fe->body, $s, $v)) {
            return false;
        }
        $region = self::region($fn->body, $fe, null) ?? $fe;
        $active = false;
        return self::outsideOk($fn->body, $fe, $region, $s, $v, null, false, $active);
    }

    /** The outermost loop around `$fe` (a use anywhere in it may run after the loop), else `$fe`; null = not under `$n`. */
    private static function region(Node $n, Foreach_ $fe, ?Node $loop): ?Node
    {
        if ($n === $fe) {
            return $loop ?? $fe;
        }
        if ($loop === null && ($n instanceof While_ || $n instanceof DoWhile_ || $n instanceof For_ || $n instanceof Foreach_)) {
            $loop = $n;
        }
        foreach (Walk::children($n) as $c) {
            $r = self::region($c, $fe, $loop);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }

    private static function bodyOk(Node $n, string $s, string $v): bool
    {
        if ($n instanceof MemoryOp_) {
            return true;
        }
        if ($n instanceof LoadLocal) {
            return $n->name !== $s;
        }
        if ($n instanceof StoreLocal || $n instanceof IncDec || $n instanceof StaticLocalDecl_) {
            if ($n->name === $s) {
                return false;
            }
        } elseif ($n instanceof RefAlias_) {
            return $n->target !== $s && $n->source !== $s && $n->target !== $v && $n->source !== $v;
        } elseif ($n instanceof RefBind_ || $n instanceof RefAddr_) {
            if ($n->target === $s || $n->target === $v) {
                return false;
            }
        } elseif ($n instanceof RefCell_) {
            return false;
        } elseif ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof LoadLocal && $t->name === $v) {
                    return false;
                }
            }
        } elseif ($n instanceof Foreach_) {
            if ($n->valueVar === $s || $n->keyVar === $s || $n->valueVar === $v || $n->keyVar === $v) {
                return false;
            }
        } elseif ($n instanceof Call && self::dynamicNames($n)) {
            return false;
        }
        foreach (Walk::children($n) as $c) {
            if (!self::bodyOk($c, $s, $v)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Uses in program order from `$region` on (`$active`); before it only what makes the subject a module
     * cell or an alias counts. `$skipV`: inside another by-ref foreach over `$v`, whose names are its own binding.
     */
    private static function outsideOk(Node $n, Foreach_ $fe, Node $region, string $s, string $v, ?Node $parent, bool $skipV, bool &$active): bool
    {
        if ($n === $region) {
            $active = true;
        }
        if ($n === $fe || $n instanceof MemoryOp_) {
            return true;
        }
        if (($n instanceof StaticLocalDecl_ && $n->name === $s) || ($n instanceof RefAlias_ && ($n->target === $s || $n->source === $s))) {
            return false;
        }
        if (!$active) {
            foreach (Walk::children($n) as $c) {
                if (!self::outsideOk($c, $fe, $region, $s, $v, $n, $skipV, $active)) {
                    return false;
                }
            }
            return true;
        }
        if ($n instanceof LoadLocal) {
            if ($n->name === $v && !$skipV) {
                return $parent instanceof Unset_;
            }
            return $n->name !== $s || self::borrowsSubject($parent, $n);
        }
        if ($n instanceof StoreLocal || $n instanceof IncDec || $n instanceof StaticLocalDecl_) {
            if (($n->name === $v && !$skipV) || ($n->name === $s && !($n instanceof StoreLocal))) {
                return false;
            }
        } elseif ($n instanceof RefAlias_) {
            if ($n->target === $s || $n->source === $s || (!$skipV && ($n->target === $v || $n->source === $v))) {
                return false;
            }
        } elseif ($n instanceof RefBind_ || $n instanceof RefAddr_) {
            if ($n->target === $s || ($n->target === $v && !$skipV) || ($n instanceof RefAddr_ && self::rootIs($n->lvalue, $s))) {
                return false;
            }
        } elseif ($n instanceof RefCell_) {
            if (self::rootIs($n->refSource, $s) || (!$skipV && self::rootIs($n->refSource, $v))) {
                return false;
            }
        } elseif ($n instanceof Foreach_) {
            if ($n->keyVar === $s || ($n->valueVar === $s && $n->byRef) || (!$skipV && $n->keyVar === $v)) {
                return false;
            }
            if ($n->valueVar === $v && !$skipV) {
                if (!$n->byRef) {
                    return false;
                }
                $skipV = true;
            }
        } elseif ($n instanceof Call && self::dynamicNames($n)) {
            return false;
        }
        foreach (Walk::children($n) as $c) {
            if (!self::outsideOk($c, $fe, $region, $s, $v, $n, $skipV, $active)) {
                return false;
            }
        }
        return true;
    }

    /** A read of the subject `$ll` under `$parent` that cannot copy the array. */
    private static function borrowsSubject(?Node $parent, LoadLocal $ll): bool
    {
        if ($parent instanceof ArrayAccess_) {
            return $parent->array === $ll;
        }
        if ($parent instanceof StoreElement) {
            return $parent->array === $ll;
        }
        if ($parent instanceof Foreach_) {
            return $parent->array === $ll;
        }
        if ($parent instanceof Unset_) {
            return true;
        }
        return $parent instanceof Call && EscapeSummaries::borrowsArrayArg($parent->function);
    }

    private static function rootIs(Node $n, string $name): bool
    {
        while ($n instanceof ArrayAccess_) {
            $n = $n->array;
        }
        return $n instanceof LoadLocal && $n->name === $name;
    }

    private static function dynamicNames(Call $c): bool
    {
        $f = \strtolower(\ltrim($c->function, '\\'));
        return $f === 'compact' || $f === 'extract' || $f === 'get_defined_vars';
    }
}
