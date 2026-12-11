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
        $w = new self($fe, $region, $s, $v, $region === $fe && self::flowSafe($fn->body, $s));
        return $w->walk($fn->body, null, false, true);
    }

    private bool $active = false;
    /** The subject may still hold php's element references here (set at the loop, cleared by a whole store on every path). */
    private bool $t = false;
    /** A `break` out of the innermost switch carried a tainted state. */
    private bool $brkT = false;
    private bool $insw = false;

    private function __construct(
        private Foreach_ $fe,
        private Node $region,
        private string $s,
        private string $v,
        private bool $flow,
    ) {
    }

    /**
     * Constructs the kill model does not follow: with any of them the answer stays "a use after the loop counts".
     */
    private static function flowSafe(Node $n, string $s): bool
    {
        if ($n instanceof MemoryOp_) {
            return true;
        }
        if ($n instanceof Goto_ || $n instanceof Label_ || ($n instanceof Call && self::dynamicNames($n))) {
            return false;
        }
        if (($n instanceof StaticLocalDecl_ && $n->name === $s)
            || ($n instanceof RefAlias_ && ($n->target === $s || $n->source === $s))
            || ($n instanceof RefBind_ && $n->target === $s)
            || ($n instanceof RefAddr_ && ($n->target === $s || self::rootIs($n->lvalue, $s)))
            || ($n instanceof RefCell_ && self::rootIs($n->refSource, $s))) {
            return false;
        }
        if ($n instanceof Closure_) {
            foreach ($n->captures as $i => $c) {
                if (($n->captureByRef[$i] ?? false) && $c instanceof LoadLocal && $c->name === $s) {
                    return false;
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            if (!self::flowSafe($c, $s)) {
                return false;
            }
        }
        return true;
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
     * `$straight`: `$n` runs unconditionally once its parent does (a statement of a block / switch arm / if branch,
     * not of a loop, try or expression) — only there a whole store of the subject kills `$t`. `$t` follows
     * if / switch joins (OR) and a break / return / throw ends the path (`$t` = false after it).
     */
    private function walk(Node $n, ?Node $parent, bool $skipV, bool $straight): bool
    {
        $s = $this->s;
        $v = $this->v;
        if ($n === $this->region) {
            $this->active = true;
            $this->t = true;
        }
        if ($n === $this->fe || $n instanceof MemoryOp_) {
            return true;
        }
        if (($n instanceof StaticLocalDecl_ && $n->name === $s) || ($n instanceof RefAlias_ && ($n->target === $s || $n->source === $s))) {
            return false;
        }
        if ($this->flow) {
            if ($straight) {
                if ($n instanceof Block) {
                    foreach ($n->stmts as $st) {
                        if (!$this->walk($st, $n, $skipV, true)) {
                            return false;
                        }
                    }
                    return true;
                }
                if ($n instanceof If_) {
                    if (!$this->walk($n->cond, $n, $skipV, false)) {
                        return false;
                    }
                    $t0 = $this->t;
                    if (!$this->walk($n->then, $n, $skipV, true)) {
                        return false;
                    }
                    $tThen = $this->t;
                    $this->t = $t0;
                    if ($n->else !== null && !$this->walk($n->else, $n, $skipV, true)) {
                        return false;
                    }
                    $this->t = $tThen || $this->t;
                    return true;
                }
                if ($n instanceof Switch_) {
                    return $this->walkSwitch($n, $skipV);
                }
                if ($n instanceof Break_ || $n instanceof Continue_) {
                    if ($n->level > 1 || !$this->insw) {
                        return !$this->t;
                    }
                    $this->brkT = $this->brkT || $this->t;
                    $this->t = false;
                    return true;
                }
                if ($n instanceof Return_ || $n instanceof Throw_) {
                    foreach (Walk::children($n) as $c) {
                        if (!$this->walk($c, $n, $skipV, false)) {
                            return false;
                        }
                    }
                    $this->t = false;
                    return true;
                }
            } elseif (($n instanceof Break_ || $n instanceof Continue_) && $n->level > 1 && $this->t) {
                return false;
            }
        }
        if (!$this->active) {
            foreach (Walk::children($n) as $c) {
                if (!$this->walk($c, $n, $skipV, false)) {
                    return false;
                }
            }
            return true;
        }
        if ($n instanceof LoadLocal) {
            if ($n->name === $v && !$skipV) {
                return $parent instanceof Unset_;
            }
            return $n->name !== $s || !$this->t || self::borrowsSubject($parent, $n);
        }
        if ($n instanceof StoreLocal || $n instanceof IncDec || $n instanceof StaticLocalDecl_) {
            if (($n->name === $v && !$skipV) || ($n->name === $s && !($n instanceof StoreLocal))) {
                return false;
            }
        } elseif ($n instanceof RefAlias_) {
            if (!$skipV && ($n->target === $v || $n->source === $v)) {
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
            if (!$this->walk($c, $n, $skipV, false)) {
                return false;
            }
        }
        if ($this->flow && $straight && $n instanceof StoreLocal && $n->name === $s) {
            $this->t = false;
        }
        return true;
    }

    /** A switch in straight position: arms fall through into each other, `break` leaves with its own state. */
    private function walkSwitch(Switch_ $n, bool $skipV): bool
    {
        if (!$this->walk($n->subject, $n, $skipV, false)) {
            return false;
        }
        $t0 = $this->t;
        foreach ($n->arms as $arm) {
            if ($arm->value !== null && !$this->walk($arm->value, $n, $skipV, false)) {
                return false;
            }
        }
        $outerBrk = $this->brkT;
        $outerIn = $this->insw;
        $this->brkT = false;
        $this->insw = true;
        $hasDefault = false;
        $carry = false;
        foreach ($n->arms as $arm) {
            if ($arm->value === null) {
                $hasDefault = true;
            }
            $this->t = $t0 || $carry;
            foreach ($arm->body as $st) {
                if (!$this->walk($st, $n, $skipV, true)) {
                    return false;
                }
            }
            $carry = $this->t;
        }
        $this->t = $this->brkT || $carry || (!$hasDefault && $t0);
        $this->brkT = $outerBrk;
        $this->insw = $outerIn;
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
