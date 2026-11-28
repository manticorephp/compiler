<?php

namespace Compile\Mir\Passes;

use Compile\Mir\AllocationKind;
use Compile\Mir\Block;
use Compile\Mir\CondOwn;
use Compile\Mir\LoadLocal;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;
use Compile\Mir\Unset_;
use Compile\Mir\Walk;

/**
 * A fresh container a read or a write goes through gets an owner.
 *
 * `f()->data`, `(new M())->name`, `$c->receive()->data`, `rows()[0]`: the call
 * hands back a +1 object or array, the read takes one word out of it — and the
 * container has no owner. For a scalar result the emitter drops the base right
 * there ({@see EmitLlvm::baseTempRelease}), because the word it keeps is a copy.
 * For a string, an array, an object or a cell it cannot: the value it hands out
 * is BORROWED from the base, so freeing the base would free the value the read
 * just returned. So nothing freed it: one object (and everything it held) per
 * read, ~96 B for `$c->receive()->data`.
 *
 * READS: the base is stored into a hidden local in place — `($__fb_N =
 * f())->data`, the shape {@see InsertMemoryOps} already handles for a
 * user-written `($m = f())->data` (release before the next store, and at scope
 * exit). An operand a consumer reads to a SCALAR — a comparison, instanceof,
 * `!`, a condition, a type predicate ({@see rewriteConsumed}) — is the same
 * orphan and gets the same owner; a condition's is released at the head of
 * the block it chose.
 *
 * WRITES and REFERENCES (`f()->arr[] = x`, `f()->n++`, `unset(f()->a[0])`,
 * `$r = &f()->arr`, `foreach (f()->arr as &$v)`, a by-ref argument) must not
 * get that in-place store: a write-back re-evaluates the base expression
 * ({@see EmitLlvmBuiltins::vecWriteBack}), so the store ran twice and the
 * second released the object the first write was still going through
 * (`mk()->arr[] = 3` aborted). Their chains are pinned structurally first
 * ({@see pinWrites}). When the chain is evaluated unconditionally by a
 * statement AND nothing the statement evaluates before that base has a side
 * effect, its fresh base is HOISTED instead — `$__fb_N = f();` before the
 * statement, `$__fb_N` in the chain — so any number of evaluations reads the
 * same object, and it is evaluated once, as php does. A base behind an
 * earlier effect, an erased callee's argument, a chain under a
 * conditional, or on a CELL-typed base, keeps the old behaviour (a leak, never
 * a double free).
 *
 * Every hidden local is `unset` right after the statement that made it, which
 * is where php has destroyed the temporary by the next statement; a statement
 * that leaves the block (`return`, `throw`, …) and a reference that outlives
 * the statement (`$r = &f()->arr`) leave it to the scope-exit release. php
 * frees a temporary right after the read, INSIDE the statement, so
 * `echo f()->name` still runs a `__destruct` after the echo, not before it.
 *
 * HELD PROPERTY READS: a read of a property slot hands out the slot's own
 * word, and a store to that slot always releases what it overwrites. So a read
 * that is still in use while something runs that may overwrite the slot or
 * suspend — a call argument or receiver ({@see EscapeSummaries::windowMeets}
 * on the call and every operand evaluated after it), an operand with a call to
 * its right, a `foreach` subject across its body — co-owns: it is spilled into
 * a hidden local in place (`f($__fb_N = $this->p)`), whose store retains it
 * and whose `unset` after the statement gives it back ({@see spillHeldReads}).
 *
 * Runs after the last type inference (the gate reads the result's type) and
 * before {@see InsertMemoryOps}, which must see the new stores.
 */
final class SpillFreshBases
{
    public const NAME = 'spill-fresh-bases';

    private int $counter = 0;

    /** Loops enclosing the node being visited; an Arena stamp inside one is
     *  reclaimed by that loop's reset (ApplyMemoryMode demoted every other). */
    private int $loopDepth = 0;

    /** @var array<string, bool> functions whose result is not a +1 (FFI, by-ref) */
    private array $notOwned = [];

    /** @var array<string, \Compile\Mir\ClassDef> */
    private array $classDefs = [];

    /** @var array<string, bool> classes whose instances are not rc-managed */
    private array $notRc = [];

    /** @var array<string, bool> classes that define a `__destruct`, or have a descendant that does */
    private array $dtorCls = [];

    /** @var array<string, array<int, bool>> fn name → per-param by-ref mask */
    private array $refMasks = [];

    /** @var array<string, bool> fn name → its LAST param is a by-ref variadic */
    private array $refVariadic = [];

    /**
     * Argument positions some function or closure of the module takes by reference (a by-ref variadic: every
     * position from its own on, up to {@see REF_ANY_MAX}): where an erased callee may bind its argument.
     * @var array<int, bool>
     */
    private array $refAnyAt = [];

    private const REF_ANY_MAX = 16;

    /** @var array<string, string> class → parent */
    private array $parents = [];

    /** @var array<string, int> closure fn name → capture count (its call args start after them) */
    private array $closureCaptures = [];

    /** @var array<int, bool> spl_object_id of every node on a write / reference chain */
    private array $pinned = [];

    /**
     * spl_object_id of every element read the emitter evaluates KEY FIRST: the
     * subject of `??` and an array-base `isset` target over a delayed-fetch
     * base ({@see \Compile\Mir\ArrayAccess_::keyBeforeBase}). Its base is read
     * after the key, so the key is not a window the base is held across.
     * @var array<int, bool>
     */
    private array $keyFirst = [];

    /** @var array<int, StoreLocal> read spills made in the statement being visited */
    private array $pending = [];

    /** @var array<int, StoreLocal> hoisted bases of the statement being visited */
    private array $hoisted = [];

    /** The statement {@see hoistIn} is working on — the order {@see effectBefore} walks. */
    private ?Node $stmtRoot = null;

    private bool $orderReached = false;
    private bool $orderEffect = false;

    /** @var array<string, bool> hoisted names a reference keeps alive past the statement */
    private array $keepAlive = [];

    private ?\Compile\Mir\EscapeSummaries $esc = null;

    private ?\Compile\Mir\Ownership $own = null;

    private ?\Compile\Mir\NothrowSummary $nothrow = null;

    /** `MANTICORE_OWN_TRACE` set: name every held read no local can co-own. */
    private bool $trace = false;

    private string $fnName = '';

    public function run(Module $module): Module
    {
        $this->notOwned = [];
        foreach (\Compile\Mir\AliasOwn::borrowingBuiltins() as $b) { $this->notOwned[$b] = true; }
        $this->refMasks = [];
        $this->refVariadic = [];
        $this->refAnyAt = [];
        foreach ($module->functions as $fn) {
            if ($fn->ffiSymbol !== null) { $this->notOwned[$fn->name] = true; }
            $mask = [];
            $lastVariadicRef = false;
            foreach ($fn->params as $p) {
                $mask[] = $p->byRef;
                $lastVariadicRef = $p->variadic && $p->byRef;
            }
            $this->refMasks[$fn->name] = $mask;
            $this->refVariadic[$fn->name] = $lastVariadicRef;
            $cap = $module->closureCaptures[$fn->name] ?? 0;
            foreach ($fn->params as $pi => $p) {
                if (!$p->byRef || $pi < $cap) { continue; }
                $to = $p->variadic ? self::REF_ANY_MAX : $pi - $cap;
                for ($q = $pi - $cap; $q <= $to; $q++) { $this->refAnyAt[$q] = true; }
            }
        }
        $this->notRc = ['Ffi\\Ptr' => true, 'Closure' => true];
        $this->parents = [];
        $this->classDefs = $module->classes;
        foreach ($module->classes as $name => $cd) {
            if ($cd->isStruct) { $this->notRc[$name] = true; }
            $this->parents[$name] = $cd->parent;
        }
        foreach ($module->enums as $name => $unused) { $this->notRc[$name] = true; }
        foreach ($module->typeDefs as $name => $unused) { $this->notRc[$name] = true; }
        $this->dtorCls = [];
        foreach ($module->classes as $name => $cd) {
            if (!isset($cd->methodNames['__destruct'])) { continue; }
            $c = $name;
            $guard = 0;
            while ($c !== '' && isset($module->classes[$c]) && $guard < 256) {
                $this->markDtorClass($c);
                $c = $module->classes[$c]->parent;
                $guard = $guard + 1;
            }
        }
        $this->closureCaptures = $module->closureCaptures;
        $statT = \Compile\Stats::begin('  escape summaries');
        $this->esc = \Compile\Mir\EscapeSummaries::fromModule($module);
        $this->nothrow = \Compile\Mir\NothrowSummary::fromModule($module);
        \Compile\Stats::step('  escape summaries', $statT, -1, -1);
        $this->own = new \Compile\Mir\Ownership(\Compile\Mir\OwnershipContext::fromModule($module));
        $want = \getenv('MANTICORE_OWN_TRACE');
        $this->trace = $want !== false && $want !== '';
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $this->fnName = $fn->name;
            $this->own->fnName = $fn->name;
            $this->pinned = [];
            $this->keyFirst = [];
            $this->pinWrites($fn->body, $fn->returnsByRef);
            $this->pending = [];
            $this->hoisted = [];
            $fn->body->stmts = $this->stmtList($fn->body->stmts);
        }
        $this->pinned = [];
        $this->keyFirst = [];
        $this->esc = null;
        $this->nothrow = null;
        $this->own = null;
        return $module;
    }

    // ── Write / reference chains ────────────────────────────────────────────

    private function pinWrites(Node $n, bool $refReturn): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STORE_ELEMENT) {
            $this->pinChain($this->asStoreElement($n)->array);
        } elseif ($k === Node::KIND_STORE_PROPERTY) {
            $this->pinChain($this->asStoreProperty($n)->object);
        } elseif ($k === Node::KIND_STORE_DYN_PROP) {
            $this->pinChain($this->asStoreDynProp($n)->object);
        } elseif ($k === Node::KIND_UNSET) {
            foreach ($this->asUnset($n)->targets as $t) { $this->pinChain($t); }
        } elseif ($k === Node::KIND_REF_ADDR) {
            $this->pinChain($this->asRefAddr($n)->lvalue);
        } elseif ($k === Node::KIND_REF_CELL) {
            $this->pinChain($this->asRefCell($n)->refSource);
        } elseif ($k === Node::KIND_FOREACH) {
            $fe = $this->asForeach($n);
            if ($fe->byRef) { $this->pinChain($fe->array); }
        } elseif ($k === Node::KIND_RETURN) {
            $rv = $this->asReturn($n)->value;
            if ($refReturn && $rv !== null) { $this->pinChain($rv); }
        } else {
            $args = $this->callArgs($n);
            foreach ($this->refArgIndexes($n) as $i) { $this->pinChain($args[$i]); }
        }
        foreach (Walk::children($n) as $c) { $this->pinWrites($c, $refReturn); }
    }

    /** @return Node[] the argument list of a call-shaped node, else [] */
    private function callArgs(Node $n): array
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL) { return $this->asCall($n)->args; }
        if ($k === Node::KIND_STATIC_CALL) { return $this->asStaticCall($n)->args; }
        if ($k === Node::KIND_NEW_OBJ) { return $this->asNewObj($n)->args; }
        if ($k === Node::KIND_METHOD_CALL) { return $this->asMethodCall($n)->args; }
        if ($k === Node::KIND_INVOKE) { return $this->asInvoke($n)->args; }
        return [];
    }

    /** @param Node[] $args */
    private function withArgs(Node $n, array $args): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL) { $this->asCall($n)->args = $args; }
        elseif ($k === Node::KIND_STATIC_CALL) { $this->asStaticCall($n)->args = $args; }
        elseif ($k === Node::KIND_NEW_OBJ) { $this->asNewObj($n)->args = $args; }
        elseif ($k === Node::KIND_METHOD_CALL) { $this->asMethodCall($n)->args = $args; }
        elseif ($k === Node::KIND_INVOKE) { $this->asInvoke($n)->args = $args; }
    }

    /**
     * The argument positions a call takes by reference. A callee with no mask
     * — a method on an erased receiver, an erased closure — answers every
     * argument that could be one of php's by-ref arrays (an array, a cell, an
     * erased value): the cost of a false pin is a leak, of a miss a double free.
     *
     * @return int[]
     */
    private function refArgIndexes(Node $n, bool $forHoist = false): array
    {
        $k = $n->kind;
        $fn = '';
        $offset = 0;
        $args = [];
        $builtin = false;
        if ($k === Node::KIND_CALL) {
            $c = $this->asCall($n);
            $fn = \ltrim($c->function, '\\');
            $args = $c->args;
            $builtin = true;
        } elseif ($k === Node::KIND_STATIC_CALL) {
            $sc = $this->asStaticCall($n);
            $fn = $this->resolveMethod($sc->class, $sc->method);
            $args = $sc->args;
        } elseif ($k === Node::KIND_NEW_OBJ) {
            $no = $this->asNewObj($n);
            $fn = $this->resolveMethod($no->class, '__construct');
            $args = $no->args;
            $offset = 1;
        } elseif ($k === Node::KIND_METHOD_CALL) {
            $mc = $this->asMethodCall($n);
            $recv = $mc->object->type->class ?? '';
            $fn = $recv === '' ? '' : $this->resolveMethod($recv, $mc->method);
            $args = $mc->args;
            $offset = 1;
        } elseif ($k === Node::KIND_INVOKE) {
            $iv = $this->asInvoke($n);
            $fn = $iv->callee->type->class ?? '';
            $args = $iv->args;
            $offset = $this->closureCaptures[$fn] ?? 0;
        } else {
            return [];
        }
        $out = [];
        if (!isset($this->refMasks[$fn])) {
            if ($builtin) {
                // A codegen builtin: only the write-back ones take a reference.
                if ($this->writesBackFirstArg($fn) && \count($args) > 0) { $out[] = 0; }
                return $out;
            }
            // An erased callee: pinned conservatively, but its arguments are
            // never HOISTED — most are plain by-value reads, and lifting one
            // ahead of its siblings reorders their evaluation. A property read at
            // a position some function takes by reference stays the lvalue too
            // (#837): spilled into a hidden local, a by-ref target wrote the copy.
            if ($forHoist) { return $out; }
            $i = 0;
            foreach ($args as $a) {
                $ak = $a->type->kind;
                if ($ak === Type::KIND_ARRAY || $ak === Type::KIND_CELL || $ak === Type::KIND_UNKNOWN
                    || ($a->kind === Node::KIND_PROPERTY_ACCESS && isset($this->refAnyAt[$i]))) {
                    $out[] = $i;
                }
                $i = $i + 1;
            }
            return $out;
        }
        $mask = $this->refMasks[$fn];
        $cnt = \count($mask);
        $variadicRef = $this->refVariadic[$fn] ?? false;
        $i = 0;
        foreach ($args as $a) {
            $p = $i + $offset;
            $byRef = $p < $cnt ? $mask[$p] : false;
            if (!$byRef && $variadicRef && $p >= $cnt - 1) { $byRef = true; }
            if ($byRef) { $out[] = $i; }
            $i = $i + 1;
        }
        return $out;
    }

    /**
     * The codegen builtins that write their FIRST argument back
     * ({@see EmitLlvmBuiltins::biArrayCursor}, biArrayPop, biArrayShift,
     * biArrayUnshift). Every other by-ref callee is a module function with a
     * by-ref mask.
     */
    private function writesBackFirstArg(string $fn): bool
    {
        return $fn === 'current' || $fn === 'pos' || $fn === 'key' || $fn === 'next'
            || $fn === 'prev' || $fn === 'reset' || $fn === 'end' || $fn === 'array_pop'
            || $fn === 'array_shift' || $fn === 'array_unshift';
    }

    private function pinChain(Node $n): void
    {
        $cur = $n;
        while (true) {
            $this->pinned[\spl_object_id($cur)] = true;
            $k = $cur->kind;
            if ($k === Node::KIND_PROPERTY_ACCESS) {
                $cur = $this->asPropertyAccess($cur)->object;
            } elseif ($k === Node::KIND_ARRAY_ACCESS) {
                $cur = $this->asArrayAccess($cur)->array;
            } elseif ($k === Node::KIND_DYN_PROP) {
                $cur = $this->asDynProp($cur)->object;
            } else {
                return;
            }
        }
    }

    private function resolveMethod(string $class, string $method): string
    {
        $cur = $class;
        $guard = 0;
        while ($cur !== '' && $guard < 64) {
            $cand = $cur . '__' . $method;
            if (isset($this->refMasks[$cand])) { return $cand; }
            $cur = $this->parents[$cur] ?? '';
            $guard = $guard + 1;
        }
        return '';
    }

    // ── Hoisting the fresh base of an unconditional write chain ─────────────

    /**
     * Walk the part of a statement that runs unconditionally, hoisting the
     * fresh base of every write / reference chain rooted there. A conditional
     * (ternary, `??`, match) and a nested statement block are not entered.
     */
    private function yields(Node $n): bool
    {
        if ($n->kind === Node::KIND_YIELD) { return true; }
        foreach (Walk::children($n) as $c) {
            if ($this->yields($c)) { return true; }
        }
        return false;
    }

    private function hoistIn(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_TERNARY || $k === Node::KIND_NULLCOALESCE || $k === Node::KIND_MATCH
            || $k === Node::KIND_CLOSURE || $k === Node::KIND_BLOCK
            || $k === Node::KIND_IF || $k === Node::KIND_WHILE || $k === Node::KIND_DOWHILE
            || $k === Node::KIND_FOR || $k === Node::KIND_SWITCH || $k === Node::KIND_TRY_CATCH) {
            return;
        }
        if ($k === Node::KIND_FOREACH) {
            $fe = $this->asForeach($n);
            if ($fe->byRef) { $fe->array = $this->hoistBottom($fe->array, false); }
            // An erased base with a yielding body has one body and one resume
            // point per yield, so no runtime classify can pick an arm for it: it
            // walks a generator over whatever arrives.
            // ponytail: an extra resume per element; split the arms when a hot
            // template loop shows up in a profile.
            $bk = $fe->array->type->kind;
            if (!$fe->byRef && ($bk === Type::KIND_CELL || $bk === Type::KIND_UNKNOWN) && $this->yields($fe->body)) {
                $fe->array = new \Compile\Mir\Call('__mc_iter_any', [$fe->array], Type::obj('Generator'));
            }
            return;
        }
        if ($k === Node::KIND_STORE_ELEMENT) {
            $se = $this->asStoreElement($n);
            $se->array = $this->hoistBottom($se->array, false);
        } elseif ($k === Node::KIND_STORE_PROPERTY) {
            $sp = $this->asStoreProperty($n);
            $sp->object = $this->hoistBottom($sp->object, false);
        } elseif ($k === Node::KIND_STORE_DYN_PROP) {
            $sd = $this->asStoreDynProp($n);
            $sd->object = $this->hoistBottom($sd->object, false);
        } elseif ($k === Node::KIND_UNSET) {
            $u = $this->asUnset($n);
            $ts = [];
            foreach ($u->targets as $t) { $ts[] = $this->hoistBottom($t, false); }
            $u->targets = $ts;
        } elseif ($k === Node::KIND_REF_ADDR) {
            $ra = $this->asRefAddr($n);
            $ra->lvalue = $this->hoistBottom($ra->lvalue, true);
        } else {
            $idx = $this->refArgIndexes($n, true);
            if (\count($idx) > 0) {
                $args = $this->callArgs($n);
                foreach ($idx as $i) { $args[$i] = $this->hoistBottom($args[$i], false); }
                $this->withArgs($n, $args);
            }
        }
        foreach (Walk::children($n) as $c) { $this->hoistIn($c); }
    }

    /** Replace the fresh base at the bottom of an access chain by a hoisted local. */
    private function hoistBottom(Node $n, bool $keep): Node
    {
        $k = $n->kind;
        if ($k === Node::KIND_PROPERTY_ACCESS) {
            $pa = $this->asPropertyAccess($n);
            $pa->object = $this->hoistBottom($pa->object, $keep);
            return $n;
        }
        if ($k === Node::KIND_ARRAY_ACCESS) {
            $aa = $this->asArrayAccess($n);
            $aa->array = $this->hoistBottom($aa->array, $keep);
            return $n;
        }
        if ($k === Node::KIND_DYN_PROP) {
            $dp = $this->asDynProp($n);
            $dp->object = $this->hoistBottom($dp->object, $keep);
            return $n;
        }
        // Not a CELL: a write into an array property through a mixed-typed
        // LOCAL is itself miscompiled (a class drop handed a NaN-boxed word —
        // `$o = mo(); $o->arr[] = 1;` SIGSEGVs with no temporary involved), so
        // such a chain keeps evaluating its base in place, as before.
        if ($n->type->kind === Type::KIND_CELL || !$this->isFreshContainer($n, 2)) { return $n; }
        // Only when nothing the statement evaluates BEFORE it can have a side
        // effect: hoisting lifts it ahead of all of them.
        if ($this->effectBefore($this->stmtRoot, $n)) { return $n; }
        $name = $this->nextName();
        $this->hoisted[] = new StoreLocal($name, $n, $n->type);
        if ($keep) { $this->keepAlive[$name] = true; }
        return new LoadLocal($name, $n->type);
    }

    /**
     * Does anything the statement evaluates before `$target` have a side
     * effect? Evaluation order is the lowering's: operands left to right
     * ({@see Node::children}), each node after its own operands. `$target`'s own
     * operands move with it, so they do not count.
     */
    private function effectBefore(?Node $root, Node $target): bool
    {
        if ($root === null) { return true; }
        $this->orderReached = false;
        $this->orderEffect = false;
        $this->scanOrder($root, \spl_object_id($target));
        return $this->orderEffect || !$this->orderReached;
    }

    private function scanOrder(Node $n, int $target): void
    {
        if ($this->orderReached || $this->orderEffect) { return; }
        if (\spl_object_id($n) === $target) { $this->orderReached = true; return; }
        foreach (Walk::children($n) as $c) {
            $this->scanOrder($c, $target);
            if ($this->orderReached || $this->orderEffect) { return; }
        }
        if ($this->hasEffect($n)) { $this->orderEffect = true; }
    }

    /**
     * Can evaluating this node be observed? Conservative: only a node proven
     * never to reach user code or throw is pure. A read that can dispatch
     * (`$o[$k]` on an ArrayAccess object → offsetGet, `$o->p` undeclared →
     * __get, a string conversion → __toString, `/` by zero, a shift by a
     * negative count) is invisible at this stage, so it counts as an effect.
     * The node's operands are scanned on their own.
     */
    private function hasEffect(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST || $k === Node::KIND_STRING_CONST
            || $k === Node::KIND_BOOL_CONST || $k === Node::KIND_NULL_CONST || $k === Node::KIND_LOAD_LOCAL
            || $k === Node::KIND_NOT || $k === Node::KIND_TERNARY || $k === Node::KIND_NULLCOALESCE
            || $k === Node::KIND_INSTANCEOF || $k === Node::KIND_CLASS_NAME || $k === Node::KIND_CLOSURE
            || $k === Node::KIND_ISSET) {
            return false;
        }
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_NEG || $k === Node::KIND_BITNOT) {
            return !$this->operandsAre($n, false);
        }
        if ($k === Node::KIND_BITOP) {
            $op = $this->asBitOp($n)->op;
            return ($op !== 'and' && $op !== 'or' && $op !== 'xor') || !$this->operandsAre($n, false);
        }
        if ($k === Node::KIND_CMP || $k === Node::KIND_SPACESHIP) {
            return !$this->operandsAre($n, true);
        }
        if ($k === Node::KIND_ARRAY_ACCESS) {
            $aa = $this->asArrayAccess($n);
            $ik = $aa->index->type->kind;
            return $aa->array->type->kind !== Type::KIND_ARRAY || $aa->shapeCheck !== 0
                || ($ik !== Type::KIND_INT && $ik !== Type::KIND_STRING);
        }
        return true;
    }

    /** Every operand a plain int/float/bool/null (and string when `$str`): no conversion reaches user code. */
    private function operandsAre(Node $n, bool $str): bool
    {
        foreach (Walk::children($n) as $c) {
            $ck = $c->type->kind;
            if ($ck === Type::KIND_INT || $ck === Type::KIND_FLOAT || $ck === Type::KIND_BOOL || $ck === Type::KIND_NULL) { continue; }
            if ($str && $ck === Type::KIND_STRING) { continue; }
            return false;
        }
        return true;
    }

    // ── Rewrite, statement by statement ─────────────────────────────────────

    /**
     * @param Node[] $stmts
     * @return Node[]
     */
    private function stmtList(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            if ($s->kind === Node::KIND_BLOCK) {
                // A block IN a statement list is a statement group (a lowered
                // `[$a->x, $b->y] = …`), never a conditional's arm.
                $blk = $this->asBlock($s);
                $blk->stmts = $this->stmtList($blk->stmts);
                $out[] = $s;
                continue;
            }
            $savedPending = $this->pending;
            $savedHoisted = $this->hoisted;
            $this->pending = [];
            $this->hoisted = [];
            $this->stmtRoot = $s;
            $this->hoistIn($s);
            $pre = $this->hoisted;
            $this->hoisted = $savedHoisted;
            $this->visit($s);
            $mine = $this->pending;
            $this->pending = $savedPending;
            foreach ($pre as $h) { $out[] = $h; }
            $out[] = $s;
            if ($this->leavesBlock($s)) { continue; }
            $targets = [];
            foreach ($pre as $h) {
                if (isset($this->keepAlive[$h->name])) { continue; }
                $targets[] = new LoadLocal($h->name, $h->type);
            }
            foreach ($mine as $sl) { $targets[] = new LoadLocal($sl->name, $sl->type); }
            if (\count($targets) > 0) { $out[] = new Unset_($targets, Type::void()); }
        }
        return $out;
    }

    private function leavesBlock(Node $s): bool
    {
        $k = $s->kind;
        return $k === Node::KIND_RETURN || $k === Node::KIND_THROW || $k === Node::KIND_BREAK
            || $k === Node::KIND_CONTINUE || $k === Node::KIND_GOTO;
    }

    /** Statement blocks get their own statement-end releases; everything else is an expression. */
    private function visit(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_WHILE || $k === Node::KIND_DOWHILE
            || $k === Node::KIND_FOR || $k === Node::KIND_FOREACH) {
            $this->loopDepth = $this->loopDepth + 1;
            $this->visitNode($n);
            $this->loopDepth = $this->loopDepth - 1;
            return;
        }
        $this->visitNode($n);
    }

    private function visitNode(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_IF) {
            $i = $this->asIf($n);
            $mark = \count($this->pending);
            $this->visit($i->cond);
            $i->cond = $this->consume($i->cond);
            $made = $this->takeSince($mark);
            $i->then->stmts = $this->releasedFirst($made, $this->stmtList($i->then->stmts));
            $else = $i->else;
            if ($else !== null) {
                $else->stmts = $this->releasedFirst($made, $this->stmtList($else->stmts));
            } elseif (\count($made) > 0) {
                $i->else = new Block($this->releasedFirst($made, []), Type::void());
            }
            return;
        }
        if ($k === Node::KIND_WHILE) {
            $w = $this->asWhile($n);
            $mark = \count($this->pending);
            $this->visit($w->cond);
            $w->cond = $this->consume($w->cond);
            $made = \array_slice($this->pending, $mark);
            $w->body->stmts = $this->releasedFirst($made, $this->stmtList($w->body->stmts));
            return;
        }
        if ($k === Node::KIND_DOWHILE) {
            $d = $this->asDoWhile($n);
            $d->body->stmts = $this->stmtList($d->body->stmts);
            $mark = \count($this->pending);
            $this->visit($d->cond);
            $d->cond = $this->consume($d->cond);
            $made = \array_slice($this->pending, $mark);
            $d->body->stmts = $this->releasedFirst($made, $d->body->stmts);
            return;
        }
        if ($k === Node::KIND_FOR) {
            $fo = $this->asFor($n);
            if ($fo->init !== null) {
                $this->loopDepth = $this->loopDepth - 1;
                $this->visit($fo->init);
                $this->loopDepth = $this->loopDepth + 1;
            }
            $made = [];
            $cond = $fo->cond;
            if ($cond !== null) {
                $mark = \count($this->pending);
                $this->visit($cond);
                $fo->cond = $this->consume($cond);
                $made = \array_slice($this->pending, $mark);
            }
            if ($fo->step !== null) { $this->visit($fo->step); }
            $fo->body->stmts = $this->releasedFirst($made, $this->stmtList($fo->body->stmts));
            return;
        }
        if ($k === Node::KIND_FOREACH) {
            $fe = $this->asForeach($n);
            $this->loopDepth = $this->loopDepth - 1;
            $this->visit($fe->array);
            $this->loopDepth = $this->loopDepth + 1;
            if (!$fe->byRef && $fe->array->kind === Node::KIND_PROPERTY_ACCESS && $this->own !== null && $this->own->hookFreshRead($fe->array)) {
                // a fresh property read (a get hook's value, an erased receiver's cellified copy of a typed array) is
                // a +1 the loop never gave back — one copy leaked per loop: a spill owns it, released after the loop
                $fe->array = $this->spill($fe->array);
            } elseif (!$fe->byRef) {
                $held = $this->heldKeys($fe->array);
                if ($held !== [] && $this->esc->bodyMeets($fe->body, $held)) {
                    $fe->array = $this->coOwnHeld($fe->array);
                }
            }
            $fe->body->stmts = $this->stmtList($fe->body->stmts);
            return;
        }
        if ($k === Node::KIND_TRY_CATCH) {
            $tc = $this->asTryCatch($n);
            $tc->tryBody = $this->stmtList($tc->tryBody);
            foreach ($tc->catches as $c) {
                $mc = $this->asCatch($c);
                $mc->body = $this->stmtList($mc->body);
            }
            $tc->finallyBody = $this->stmtList($tc->finallyBody);
            return;
        }
        if ($k === Node::KIND_SWITCH) {
            $sw = $this->asSwitch($n);
            $this->visit($sw->subject);
            $sw->subject = $this->consume($sw->subject);
            foreach ($sw->arms as $a) {
                $arm = $this->asSwitchArm($a);
                if ($arm->value !== null) { $this->visit($arm->value); }
                $arm->body = $this->stmtList($arm->body);
            }
            return;
        }
        if ($k === Node::KIND_NULLCOALESCE) {
            $l = $this->asNullCoalesce($n)->left;
            if ($l->kind === Node::KIND_ARRAY_ACCESS
                && \Compile\Mir\ArrayAccess_::keyBeforeBase($this->asArrayAccess($l)->array)) {
                $this->keyFirst[\spl_object_id($l)] = true;
            }
        } elseif ($k === Node::KIND_ISSET) {
            // `isset` on an object (offsetExists) or a string reads the base first.
            foreach ($this->asIsset($n)->targets as $t) {
                if ($t->kind !== Node::KIND_ARRAY_ACCESS) { continue; }
                $b = $this->asArrayAccess($t)->array;
                $bk = $b->type->kind;
                if ($bk !== Type::KIND_OBJ && $bk !== Type::KIND_STRING
                    && \Compile\Mir\ArrayAccess_::keyBeforeBase($b)) {
                    $this->keyFirst[\spl_object_id($t)] = true;
                }
            }
        }
        // A nullsafe receiver temp (`__ns_N`, {@see LowerFromAst::lowerNullsafeProp}) is
        // dead once the statement is: release it there, as php destroys the temporary.
        if ($k === Node::KIND_STORE_LOCAL && \str_starts_with($this->asStoreLocal($n)->name, '__ns_')) {
            $this->pending[] = $this->asStoreLocal($n);
        }
        // Anything else — including a Block in EXPRESSION position (a
        // conditional's arm), whose spills belong to the enclosing statement.
        foreach (Walk::children($n) as $c) { $this->visit($c); }
        $this->rewriteRead($n);
        $this->rewriteConsumed($n);
        $this->spillHeldReads($n);
        $this->spillFreshArgs($n);
        $this->spillFreshPacks($n);
    }

    /**
     * `f(...[$c])`, `sprintf($f, ...g())`: the call reads its arguments out of
     * the pack — every reader borrows the elements — and nobody owned the pack
     * itself, so each call stranded it (#357). It is a fresh base like any
     * other: spilled in place, `unset` after the statement. A pack feeding a
     * KNOWN by-ref parameter stays (its write-back may re-evaluate the operand);
     * an erased callee reads a pack by value on every path, so its conservative
     * pin does not apply. An arena literal inside a loop is that loop's.
     */
    private function spillFreshPacks(Node $n): void
    {
        $args = $this->callArgs($n);
        if ($args === []) { return; }
        $byRef = [];
        foreach ($this->refArgIndexes($n, true) as $ri) { $byRef[$ri] = true; }
        $cnt = \count($args);
        for ($i = 0; $i < $cnt; $i = $i + 1) {
            if ($args[$i]->kind !== Node::KIND_SPREAD || isset($byRef[$i])) { continue; }
            $sp = $this->asSpread($args[$i]);
            $o = $sp->operand;
            if (isset($this->pinned[\spl_object_id($o)])) { continue; }
            if ($this->loopDepth > 0 && $o->allocKind === AllocationKind::ARENA) { continue; }
            $t = $o->type;
            if ($t->kind !== Type::KIND_ARRAY || $t->element === null || $t->element->kind === Type::KIND_ARRAY) { continue; }
            if ($o->kind !== Node::KIND_ARRAY_LIT && !$this->isFreshValue($o)) { continue; }
            $sp->operand = $this->spill($o);
        }
    }

    /**
     * A fresh string, array or closure argument of a call that may unwind
     * gets an owner: a temporary has no name, so no cleanup pad drops it, and
     * the call that throws (or a later argument that does) leaked it. The
     * hidden local is `unset` after the statement like any other spill.
     * An object whose class (and every subclass) has no destructor is spilled too;
     * one with a destructor keeps its temporary — it must run where php runs it.
     */
    private function spillFreshArgs(Node $n): void
    {
        $k = $n->kind;
        if ($k !== Node::KIND_CALL && $k !== Node::KIND_STATIC_CALL && $k !== Node::KIND_NEW_OBJ
            && $k !== Node::KIND_METHOD_CALL && $k !== Node::KIND_INVOKE) { return; }
        $args = $this->callArgs($n);
        $nothrow = $this->nothrow;
        if ($args === [] || $nothrow === null || !$nothrow->callMayThrow($n)) { return; }
        $byRef = [];
        foreach ($this->refArgIndexes($n) as $ri) { $byRef[$ri] = true; }
        $shift = ($k === Node::KIND_METHOD_CALL || $k === Node::KIND_INVOKE) ? 1 : 0;
        // Closure::bind / ->bindTo / ->call store the new `$this` in the copy WITHOUT a count when
        // the source env has no retain function (issue #262): an object spilled here would be freed
        // under the bound closure at the end of the statement.
        $rebind = ($k === Node::KIND_STATIC_CALL && \strtolower(\ltrim($this->asStaticCall($n)->class, '\\')) === 'closure')
            || ($k === Node::KIND_METHOD_CALL && ($this->asMethodCall($n)->method === 'bindTo' || $this->asMethodCall($n)->method === 'call'));
        $cnt = \count($args);
        for ($i = 0; $i < $cnt; $i = $i + 1) {
            $a = $args[$i];
            if (isset($byRef[$i]) || isset($this->pinned[\spl_object_id($a)])) { continue; }
            if ($this->loopDepth > 0 && $a->allocKind === AllocationKind::ARENA) { continue; }
            $t = $a->type->kind;
            $closure = $t === Type::KIND_CLOSURE || ($t === Type::KIND_OBJ && ($a->type->class ?? '') === 'Closure');
            $plainObj = !$rebind && $t === Type::KIND_OBJ && !$closure && $this->destructorFreeObj($a->type);
            if ($t !== Type::KIND_STRING && $t !== Type::KIND_ARRAY && !$closure && !$plainObj) { continue; }
            // A nested array's release helper exists only to the depth the runtime emits.
            if ($t === Type::KIND_ARRAY && ($a->type->element === null || $a->type->element->kind === Type::KIND_ARRAY)) { continue; }
            $ak = $a->kind;
            if ($ak !== Node::KIND_ARRAY_LIT && $ak !== Node::KIND_CONCAT && $ak !== Node::KIND_CLOSURE && $ak !== Node::KIND_NEW_OBJ
                && !$this->isFreshValue($a)
                // A string conditional is +1 from every arm; a builtin that only reads its argument gives
                // nothing back: `sprintf('%s', $c ? $c . '@' : '')` stranded it.
                && !($t === Type::KIND_STRING && \Compile\Mir\CondOwn::isConditional($a))) { continue; }
            $this->setOperand($n, $i + $shift, $this->spill($a));
        }
    }

    /** `$c` and every interface it implements, transitively, may hold an instance that runs a destructor. */
    private function markDtorClass(string $c): void
    {
        if (isset($this->dtorCls[$c])) { return; }
        $this->dtorCls[$c] = true;
        if (!isset($this->classDefs[$c])) { return; }
        $cd = $this->classDefs[$c];
        foreach ($cd->interfaces as $i) { $this->markDtorClass(\ltrim((string)$i, '\\')); }
        if ($cd->parent !== '') { $this->markDtorClass($cd->parent); }
    }

    /** An rc-managed class (or interface) none of whose instances runs a destructor: its temporary may live to the statement's end. */
    private function destructorFreeObj(Type $t): bool
    {
        $cls = $t->class ?? '';
        return $cls !== '' && !isset($this->notRc[$cls]) && !isset($this->dtorCls[$cls])
            && !\str_starts_with($cls, '__closure_');
    }

    private function rewriteRead(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_PROPERTY_ACCESS) {
            if (isset($this->pinned[\spl_object_id($n)])) { return; }
            $pa = $this->asPropertyAccess($n);
            if ($this->scalarResult($n) || !$this->isFreshContainer($pa->object, 0)) { return; }
            $pa->object = $this->spill($pa->object);
        } elseif ($k === Node::KIND_ARRAY_ACCESS) {
            if (isset($this->pinned[\spl_object_id($n)])) { return; }
            $aa = $this->asArrayAccess($n);
            if ($this->scalarResult($n) || !$this->isFreshContainer($aa->array, 1)) { return; }
            $aa->array = $this->spill($aa->array);
        }
    }

    /**
     * A property-read operand of `$n` still held while something evaluated
     * after it runs — the operands to its right, and `$n` itself when it is a
     * call — co-owns when that may overwrite the slot it came from or suspend
     * ({@see EscapeSummaries::windowMeets}). The receiver of a method call is an
     * operand like the arguments; so is the base of an element read.
     */
    private function spillHeldReads(Node $n): void
    {
        $ops = $this->heldOperands($n);
        $cnt = \count($ops);
        if ($cnt === 0) { return; }
        $k = $n->kind;
        // The node itself runs code after its operands: a call; a property
        // store (a `set` hook, `__set`); an element read or store on an
        // ArrayAccess object (`offsetGet` / `offsetSet`).
        $consumer = ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_INVOKE || $k === Node::KIND_STORE_PROPERTY
            || $k === Node::KIND_STORE_ELEMENT || $k === Node::KIND_ARRAY_ACCESS) ? $n : null;
        // A typed-array element read is done in place: no `offsetGet` runs
        // (and the one its error path runs writes no slot of the holder).
        if ($k === Node::KIND_ARRAY_ACCESS && !$this->asArrayAccess($n)->probe
            && \Compile\Mir\NbufInline::reads($this->asArrayAccess($n)->array, $this->asArrayAccess($n)->index)) { $consumer = null; }
        for ($i = 0; $i < $cnt; $i = $i + 1) {
            $op = $ops[$i];
            // A write / reference chain is the slot itself, not a value read
            // out of it — except a property store's receiver, evaluated before
            // the value and written through once.
            if (isset($this->pinned[\spl_object_id($op)])
                && !($k === Node::KIND_STORE_PROPERTY && $i === 0)) { continue; }
            $held = $this->heldKeys($op);
            if ($held === []) { continue; }
            $window = \array_slice($ops, $i + 1);
            if ($consumer === null && $window === []) { continue; }
            if (!$this->esc->windowMeets($window, $consumer, $held)) { continue; }
            $new = $this->coOwnHeld($op);
            if ($new !== $op) { $this->setOperand($n, $i, $new); }
        }
    }

    /**
     * The operands of `$n` in evaluation order, for the node kinds that hold
     * one while evaluating another; [] for any other kind.
     *
     * @return Node[]
     */
    private function heldOperands(Node $n): array
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_NEW_OBJ) {
            return $this->callArgs($n);
        }
        if ($k === Node::KIND_METHOD_CALL) {
            $mc = $this->asMethodCall($n);
            $out = [$mc->object];
            foreach ($mc->args as $a) { $out[] = $a; }
            return $out;
        }
        if ($k === Node::KIND_INVOKE) {
            $iv = $this->asInvoke($n);
            $out = [$iv->callee];
            foreach ($iv->args as $a) { $out[] = $a; }
            return $out;
        }
        if ($k === Node::KIND_CONCAT || $k === Node::KIND_CMP || $k === Node::KIND_SPACESHIP
            || $k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_DIV || $k === Node::KIND_MOD || $k === Node::KIND_BITOP) {
            return Walk::children($n);
        }
        if ($k === Node::KIND_ARRAY_ACCESS) {
            if (isset($this->pinned[\spl_object_id($n)])) { return []; }
            $aa = $this->asArrayAccess($n);
            if (isset($this->keyFirst[\spl_object_id($n)])) { return [$aa->index, $aa->array]; }
            return [$aa->array, $aa->index];
        }
        if ($k === Node::KIND_ARRAY_LIT) { return Walk::children($n); }
        if ($k === Node::KIND_STORE_PROPERTY) {
            $sp = $this->asStoreProperty($n);
            return [$sp->object, $sp->value];
        }
        if ($k === Node::KIND_STORE_ELEMENT) {
            $se = $this->asStoreElement($n);
            return [$se->index, $se->value];
        }
        return [];
    }

    /** Put `$v` in operand position `$i` of `$n` ({@see heldOperands}' order). */
    private function setOperand(Node $n, int $i, Node $v): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_NEW_OBJ) {
            $args = $this->callArgs($n);
            $args[$i] = $v;
            $this->withArgs($n, $args);
        } elseif ($k === Node::KIND_METHOD_CALL || $k === Node::KIND_INVOKE) {
            if ($i === 0) {
                if ($k === Node::KIND_METHOD_CALL) { $this->asMethodCall($n)->object = $v; }
                else { $this->asInvoke($n)->callee = $v; }
                return;
            }
            $args = $this->callArgs($n);
            $args[$i - 1] = $v;
            $this->withArgs($n, $args);
        } elseif ($k === Node::KIND_ARRAY_ACCESS) {
            $aa = $this->asArrayAccess($n);
            if (isset($this->keyFirst[\spl_object_id($n)])) { $i = 1 - $i; }
            if ($i === 0) { $aa->array = $v; } else { $aa->index = $v; }
        } elseif ($k === Node::KIND_STORE_PROPERTY) {
            $sp = $this->asStoreProperty($n);
            if ($i === 0) { $sp->object = $v; } else { $sp->value = $v; }
        } elseif ($k === Node::KIND_STORE_ELEMENT) {
            $se = $this->asStoreElement($n);
            if ($i === 0) { $se->index = $v; } else { $se->value = $v; }
        } elseif ($k === Node::KIND_ARRAY_LIT) {
            $j = 0;
            foreach ($this->asArrayLit($n)->elements as $el) {
                if ($el->key !== null) {
                    if ($j === $i) { $el->key = $v; return; }
                    $j = $j + 1;
                }
                if ($j === $i) { $el->value = $v; return; }
                $j = $j + 1;
            }
        } elseif ($k === Node::KIND_CONCAT) {
            $c = $this->asConcat($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_CMP) {
            $c = $this->asCmp($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_SPACESHIP) {
            $c = $this->asSpaceship($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_ADD) {
            $c = $this->asAdd($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_SUB) {
            $c = $this->asSub($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_MUL) {
            $c = $this->asMul($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_DIV) {
            $c = $this->asDiv($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_MOD) {
            $c = $this->asMod($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        } elseif ($k === Node::KIND_BITOP) {
            $c = $this->asBitOp($n);
            if ($i === 0) { $c->left = $v; } else { $c->right = $v; }
        }
    }

    /**
     * The property slots the value of `$v` hangs from, when it is a read out
     * of one — `$this->a->b[$k]` is held by `b`, and by `a`, whose release
     * frees the object holding `b`; `C::$s[$k]` by the static slot `C::$s`.
     * [] for anything else, and for a scalar,
     * which is a copy of the word.
     *
     * @return array<string, bool>
     */
    private function heldKeys(Node $v): array
    {
        $rk = $v->type->kind;
        if ($rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_BOOL
            || $rk === Type::KIND_NULL || $rk === Type::KIND_VOID) {
            return [];
        }
        /** @var array<string, bool> $keys */
        $keys = [];
        $this->collectHeld($v, $keys);
        return $keys;
    }

    /**
     * {@see heldKeys} through every node that hands its operand's word on
     * unchanged: a same-kind cast (`(string)` of a string, `(array)` of an
     * array), a spread's array, and a conditional the emitter does NOT
     * normalize to +1 ({@see \Compile\Mir\Ownership::condOwnedTemp}) — each of
     * its arms may be the value.
     * @param array<string, bool> $keys
     */
    private function collectHeld(Node $v, array &$keys): void
    {
        $k = $v->kind;
        if ($k === Node::KIND_PROPERTY_ACCESS) {
            $pa = $this->asPropertyAccess($v);
            $keys[\Compile\Mir\EscapeSummaries::propKey($pa->object, $pa->property)] = true;
            $this->collectHeld($pa->object, $keys);
        } elseif ($k === Node::KIND_STATIC_PROP) {
            $keys[\Compile\Mir\EscapeSummaries::staticKey($this->asStaticProp($v)->global)] = true;
        } elseif ($k === Node::KIND_ARRAY_ACCESS) {
            $aa = $this->asArrayAccess($v);
            if ($aa->array->type->kind === Type::KIND_STRING) { return; }
            $this->collectHeld($aa->array, $keys);
        } elseif ($k === Node::KIND_CAST) {
            if ($this->passThroughCast($v)) { $this->collectHeld($this->asCast($v)->operand, $keys); }
        } elseif ($k === Node::KIND_SPREAD) {
            $this->collectHeld($this->asSpread($v)->operand, $keys);
        } elseif (CondOwn::isConditional($v) && !$this->own->condOwnedTemp($v)) {
            foreach (CondOwn::arms($v) as $arm) { $this->collectHeld($arm, $keys); }
        }
    }

    /** A cast that returns its operand's pointer ({@see EmitLlvmExpr::emitCast}). */
    private function passThroughCast(Node $v): bool
    {
        $c = $this->asCast($v);
        $ok = $c->operand->type->kind;
        return ($c->target === 'string' && $ok === Type::KIND_STRING)
            || ($c->target === 'array' && $ok === Type::KIND_ARRAY);
    }
    /**
     * `$v` made to co-own what it reads: spilled whole when the local that
     * stores it owns it ({@see \Compile\Mir\Ownership::classifyStored}),
     * otherwise its nearest owned container read along the chain.
     */
    private function coOwnHeld(Node $v): Node
    {
        // A wrapper that hands its operand's word on: co-own what it wraps,
        // where the co-owning local's store and release agree on the kind.
        $k = $v->kind;
        if ($k === Node::KIND_CAST && $this->passThroughCast($v)) {
            $c = $this->asCast($v);
            $c->operand = $this->coOwnHeld($c->operand);
            return $v;
        }
        if ($k === Node::KIND_SPREAD) {
            $sp = $this->asSpread($v);
            $sp->operand = $this->coOwnHeld($sp->operand);
            return $v;
        }
        if (CondOwn::isConditional($v) && !$this->own->condOwnedTemp($v)) {
            $this->coOwnArms($v);
            return $v;
        }
        if ($this->own->classifyStored($v) > 0) {
            if (\Compile\Stats::$on) { \Compile\Stats::bump('own.prop.coOwned', 1); }
            return $this->coOwnSpill($v);
        }
        // Nothing takes a count on the value itself (an erased or probed
        // element): hold the container it lives in. For an ELEMENT that is the
        // whole answer — while the buffer is shared, a write through the slot
        // copies it (copy-on-write) and a release of the slot only drops the
        // slot's own reference, so the held buffer keeps its elements. Past a
        // PROPERTY whose value nothing co-owns, holding the object does not
        // stop that property from being overwritten: that is the residual.
        $crossed = false;
        $cur = $v;
        while (true) {
            $k = $cur->kind;
            $b = null;
            if ($k === Node::KIND_PROPERTY_ACCESS) {
                $b = $this->asPropertyAccess($cur)->object;
            } elseif ($k === Node::KIND_ARRAY_ACCESS) {
                $b = $this->asArrayAccess($cur)->array;
            } else {
                break;
            }
            if (!isset($this->pinned[\spl_object_id($b)]) && $this->heldKeys($b) !== []
                && $this->own->classifyStored($b) > 0) {
                if ($k === Node::KIND_PROPERTY_ACCESS) { $this->asPropertyAccess($cur)->object = $this->coOwnSpill($b); }
                else { $this->asArrayAccess($cur)->array = $this->coOwnSpill($b); }
                if ($k === Node::KIND_PROPERTY_ACCESS) { $crossed = true; }
                if (!$crossed) {
                    if (\Compile\Stats::$on) { \Compile\Stats::bump('own.prop.coOwned', 1); }
                    return $v;
                }
                break;
            }
            if ($k === Node::KIND_PROPERTY_ACCESS) { $crossed = true; }
            $cur = $b;
        }
        if (\Compile\Stats::$on) { \Compile\Stats::bump('own.residual.prop-held', 1); }
        if ($this->trace) {
            \error_log('OWN residual prop-held ' . $this->fnName . ' ' . $v->kind . ' ' . $v->type->toString()
                . ' line ' . (string)$v->line);
        }
        return $v;
    }

    /** Co-own every held arm of a conditional that hands an arm's word on. */
    private function coOwnArms(Node $v): void
    {
        $k = $v->kind;
        if ($k === Node::KIND_TERNARY) {
            $t = $this->asTernary($v);
            if ($t->then === null) {
                if ($this->heldKeys($t->cond) !== []) { $t->cond = $this->coOwnHeld($t->cond); }
            } elseif ($this->heldKeys($t->then) !== []) {
                $t->then = $this->coOwnHeld($t->then);
            }
            if ($this->heldKeys($t->else_) !== []) { $t->else_ = $this->coOwnHeld($t->else_); }
        } elseif ($k === Node::KIND_NULLCOALESCE) {
            $nc = $this->asNullCoalesce($v);
            if ($this->heldKeys($nc->left) !== []) { $nc->left = $this->coOwnHeld($nc->left); }
            if ($this->heldKeys($nc->right) !== []) { $nc->right = $this->coOwnHeld($nc->right); }
        } elseif ($k === Node::KIND_MATCH) {
            foreach ($this->asMatch($v)->arms as $arm) {
                $ma = $this->asMatchArm($arm);
                if ($this->heldKeys($ma->body) !== []) { $ma->body = $this->coOwnHeld($ma->body); }
            }
        }
    }

    /** A hidden local that co-owns a property read by a retain ({@see StoreLocal::$coOwnRead}). */
    private function coOwnSpill(Node $v): StoreLocal
    {
        $sl = $this->spill($v);
        $sl->coOwnRead = true;
        return $sl;
    }

    /** The emitter already drops the base of a scalar read ({@see EmitLlvm::baseTempRelease}). */
    private function scalarResult(Node $n): bool
    {
        $rk = $n->type->kind;
        return $rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_BOOL
            || $rk === Type::KIND_NULL;
    }

    /**
     * Operands a consumer reads to a SCALAR and then drops: `f() !== null`,
     * `f() <=> $x`, `f() instanceof C`, `!f()`, `(bool)f()`, `is_object(f())`,
     * the condition of an `if` / loop / ternary, the left of `??`, a `match` /
     * `switch` subject. A fresh +1 there had no taker — the emitter drops a
     * fresh STRING in some compare paths ({@see EmitLlvm::freeStrTemp}) and
     * nothing else — so `while ($c->receive() !== null)` lost every Message.
     * The operand gets the same in-place owner as a read's base. A spilled
     * string is a StoreLocal, which no fresh-temp predicate names, so the
     * emitter's own release of it goes quiet instead of doubling.
     */
    private function rewriteConsumed(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_CMP) {
            $c = $this->asCmp($n);
            $l = $c->left;
            $c->left = $this->consumeCompared($l, $c->right);
            $c->right = $this->consumeCompared($c->right, $l);
        } elseif ($k === Node::KIND_SPACESHIP) {
            $sp = $this->asSpaceship($n);
            $l = $sp->left;
            $sp->left = $this->consumeCompared($l, $sp->right);
            $sp->right = $this->consumeCompared($sp->right, $l);
        } elseif ($k === Node::KIND_INSTANCEOF) {
            $io = $this->asInstanceof($n);
            $io->operand = $this->consume($io->operand);
        } elseif ($k === Node::KIND_NOT) {
            $no = $this->asNot($n);
            $no->operand = $this->consume($no->operand);
        } elseif ($k === Node::KIND_CAST) {
            $ca = $this->asCast($n);
            if ($ca->target === 'bool') { $ca->operand = $this->consume($ca->operand); }
        } elseif ($k === Node::KIND_TERNARY) {
            $te = $this->asTernary($n);
            $te->cond = $this->consume($te->cond);
        } elseif ($k === Node::KIND_NULLCOALESCE) {
            $nc = $this->asNullCoalesce($n);
            $nc->left = $this->consume($nc->left);
        } elseif ($k === Node::KIND_MATCH) {
            $ma = $this->asMatch($n);
            $ma->subject = $this->consume($ma->subject);
        } elseif ($k === Node::KIND_CALL) {
            $call = $this->asCall($n);
            if ($this->isTypePredicate($call->function) && \count($call->args) === 1
                && !$this->emitterReleasesObjArg($call->function, $call->args[0])) {
                $call->args = [$this->consume($call->args[0])];
            }
        }
    }

    /** `is_object(mk())` / `is_null(mk())` / `gettype(mk())`: the emitter gives the fresh object back right after the test. */
    private function emitterReleasesObjArg(string $fn, Node $arg): bool
    {
        $p = \strrpos($fn, chr(92));
        $bare = $p === false ? $fn : \substr($fn, $p + 1);
        $k = $arg->type->kind;
        return ($bare === 'is_object' && ($k === Type::KIND_OBJ || $k === Type::KIND_CELL))
            || (($bare === 'is_null' || $bare === 'gettype' || $bare === 'get_debug_type') && $k === Type::KIND_OBJ);
    }

    private function isTypePredicate(string $fn): bool
    {
        $p = \strrpos($fn, chr(92));
        $bare = $p === false ? $fn : \substr($fn, $p + 1);
        foreach ([
            'is_null', 'is_object', 'is_array', 'is_string', 'is_int', 'is_integer', 'is_long',
            'is_float', 'is_double', 'is_bool', 'is_scalar', 'is_numeric', 'is_iterable',
            'is_countable', 'is_callable', 'is_resource', 'boolval', 'gettype', 'get_debug_type',
        ] as $name) {
            if ($name === $bare) { return true; }
        }
        return false;
    }

    /**
     * {@see consume} for one side of a comparison against `$other`. A string a
     * cast MINTS (`(string)$int`, on the heap unless ApplyMemoryMode stamped it
     * Arena, which the loop's reset reclaims and a local must not hold) is the emitter's to free
     * when both sides are strings; against a cell or an erased value the compare
     * runs through the tagged table, which frees nothing — `(string)$i == $key`
     * over an `int|string` key kept the buffer. A local owns it there. A concat
     * is left alone: its buffer is the arena's, and this pass runs after
     * ApplyMemoryMode settled which loops reset theirs.
     */
    private function consumeCompared(Node $v, Node $other): Node
    {
        $ok = $other->type->kind;
        if ($v->type->kind === Type::KIND_STRING && ($ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN)) {
            if ($v->kind === Node::KIND_CAST && !($this->loopDepth > 0 && $v->allocKind === AllocationKind::ARENA)
                && $this->asCast($v)->operand->type->kind !== Type::KIND_STRING) {
                return $this->spill($v);
            }
        }
        return $this->consume($v);
    }

    private function consume(Node $v): Node
    {
        if (!$this->isFreshValue($v)) { return $v; }
        return $this->spill($v);
    }

    /**
     * A +1 value nobody else holds, of a kind whose local {@see InsertMemoryOps}
     * releases: a fresh container ({@see isFreshContainer}), a string a call
     * returned, or a conditional every arm of which is normalized to +1
     * ({@see CondOwn}; the arms are the emitter's to settle, the result is not).
     */
    private function isFreshValue(Node $v): bool
    {
        $t = $v->type;
        $k = $v->kind;
        $callee = $k === Node::KIND_CALL ? \ltrim($this->asCall($v)->function, '\\') : '';
        if ($t->kind === Type::KIND_CELL) {
            if (!$this->cellMayHoldRc($t)) { return false; }
            // A codegen builtin's cell result may be an element it BORROWED
            // (`current`, `end`); only a body's +1 return is owned — and the
            // element array_pop / array_shift MOVE out of the array.
            if ($k === Node::KIND_CALL && !isset($this->refMasks[$callee])
                && $callee !== 'array_shift' && $callee !== 'array_pop') { return false; }
        }
        if ($this->isFreshContainer($v, 2)) { return true; }
        // A closure a body returned is +1 like any object, and a closure local
        // releases its env ({@see EmitLlvm::freshRcArgFlavor}'s closure arm).
        // A read base is never one, which is why isFreshContainer refuses it.
        $cls = $t->kind === Type::KIND_OBJ ? ($t->class ?? '') : '';
        if ($t->kind === Type::KIND_CLOSURE || $cls === 'Closure' || \str_starts_with($cls, '__closure_')) {
            if ($k === Node::KIND_CALL) { return isset($this->refMasks[$callee]) && !isset($this->notOwned[$callee]); }
            return $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE;
        }
        if ($t->kind === Type::KIND_STRING) {
            if ($k === Node::KIND_CALL) { return !isset($this->notOwned[$callee]); }
            return $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE;
        }
        if (!CondOwn::isConditional($v) || !CondOwn::armsCoverable($v)) { return false; }
        if (CondOwn::shapeIsRc($t)) { return $this->cellMayHoldRc($t); }
        if ($t->kind !== Type::KIND_OBJ) { return false; }
        $cls = $t->class ?? '';
        return $cls !== '' && !isset($this->notRc[$cls]) && !\str_starts_with($cls, '__closure_');
    }

    /** A cell whose atoms are all scalars (`int|false`, a numeric cell) owns nothing to drop. */
    private function cellMayHoldRc(Type $t): bool
    {
        if ($t->kind !== Type::KIND_CELL) { return true; }
        if ($t->isNumericCell()) { return false; }
        $atoms = $t->atoms;
        if (\count($atoms) === 0) { return true; }
        foreach ($atoms as $a) {
            $ak = $a->kind;
            if ($ak !== Type::KIND_INT && $ak !== Type::KIND_FLOAT && $ak !== Type::KIND_BOOL && $ak !== Type::KIND_NULL) { return true; }
        }
        return false;
    }

    /**
     * The spills made since `$mark`, taken off the statement's list: the caller
     * releases them on every path itself.
     *
     * @return StoreLocal[]
     */
    private function takeSince(int $mark): array
    {
        $made = \array_slice($this->pending, $mark);
        $this->pending = \array_slice($this->pending, 0, $mark);
        return $made;
    }

    /**
     * A condition is spent once it has answered: its spills are released at
     * the head of the block it chose, where php has destroyed the temporary,
     * instead of after the whole statement.
     *
     * @param StoreLocal[] $made
     * @param Node[] $stmts
     * @return Node[]
     */
    private function releasedFirst(array $made, array $stmts): array
    {
        if (\count($made) === 0) { return $stmts; }
        $targets = [];
        foreach ($made as $sl) { $targets[] = new LoadLocal($sl->name, $sl->type); }
        $out = [new Unset_($targets, Type::void())];
        foreach ($stmts as $s) { $out[] = $s; }
        return $out;
    }

    private function spill(Node $base): StoreLocal
    {
        $sl = new StoreLocal($this->nextName(), $base, $base->type);
        $this->pending[] = $sl;
        return $sl;
    }

    private function nextName(): string
    {
        $name = '__fb_' . (string)$this->counter;
        $this->counter = $this->counter + 1;
        return $name;
    }

    /**
     * A +1 container nobody else holds: a call's result (an object, an array,
     * or a cell carrying one), `new`, `clone`. `$want`: 0 an object (a
     * property read's base), 1 an array (an element read's), 2 either.
     */
    private function isFreshContainer(Node $b, int $want): bool
    {
        $t = $b->type;
        if ($t->kind === Type::KIND_OBJ && $want !== 1) {
            $cls = $t->class ?? '';
            if ($cls === '' || isset($this->notRc[$cls]) || \str_starts_with($cls, '__closure_')) { return false; }
        } elseif ($t->kind === Type::KIND_ARRAY && $want !== 0) {
            if (!$t->isVec() && !$t->isAssoc()) { return false; }
        } elseif ($t->kind !== Type::KIND_CELL) {
            return false;
        }
        $k = $b->kind;
        if ($k === Node::KIND_CALL) { return !isset($this->notOwned[\ltrim($this->asCall($b)->function, '\\')]); }
        if ($k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE) { return true; }
        if ($k === Node::KIND_ARRAY_ACCESS) {
            $aa = $this->asArrayAccess($b);
            return !$aa->probe && \Compile\Mir\Ownership::userOffsetGetBase($aa->array->type, $this->classDefs);
        }
        if ($k === Node::KIND_NEW_DYN_OBJ) { return true; }
        // `[new A, new B][$i]`: the literal is as fresh as a call's array, and nothing else owns it (#591).
        if ($k === Node::KIND_ARRAY_LIT && $want === 1 && $t->kind === Type::KIND_ARRAY) { return true; }
        if ($t->kind !== Type::KIND_OBJ) { return false; }
        return $k === Node::KIND_NEW_OBJ || $k === Node::KIND_CLONE;
    }

    // Typed reads — a base-typed `$n` resolves fields by OFFSET under
    // self-host and would pick the wrong slot ({@see VivifyRefArgs}).
    private function asStoreLocal(Node $n): StoreLocal { return $n; }
    private function asStoreElement(Node $n): \Compile\Mir\StoreElement { return $n; }
    private function asStoreProperty(Node $n): \Compile\Mir\StoreProperty { return $n; }
    private function asStoreDynProp(Node $n): \Compile\Mir\StoreDynProp_ { return $n; }
    private function asUnset(Node $n): \Compile\Mir\Unset_ { return $n; }
    private function asRefAddr(Node $n): \Compile\Mir\RefAddr_ { return $n; }
    private function asRefCell(Node $n): \Compile\Mir\RefCell_ { return $n; }
    private function asForeach(Node $n): \Compile\Mir\Foreach_ { return $n; }
    private function asReturn(Node $n): \Compile\Mir\Return_ { return $n; }
    private function asCall(Node $n): \Compile\Mir\Call { return $n; }
    private function asStaticCall(Node $n): \Compile\Mir\StaticCall_ { return $n; }
    private function asNewObj(Node $n): \Compile\Mir\NewObj { return $n; }
    private function asMethodCall(Node $n): \Compile\Mir\MethodCall_ { return $n; }
    private function asInvoke(Node $n): \Compile\Mir\Invoke_ { return $n; }
    private function asPropertyAccess(Node $n): \Compile\Mir\PropertyAccess_ { return $n; }
    private function asStaticProp(Node $n): \Compile\Mir\StaticProp_ { return $n; }
    private function asArrayAccess(Node $n): \Compile\Mir\ArrayAccess_ { return $n; }
    private function asBitOp(Node $n): \Compile\Mir\BitOp { return $n; }
    private function asDynProp(Node $n): \Compile\Mir\DynProp_ { return $n; }
    private function asIf(Node $n): \Compile\Mir\If_ { return $n; }
    private function asWhile(Node $n): \Compile\Mir\While_ { return $n; }
    private function asDoWhile(Node $n): \Compile\Mir\DoWhile_ { return $n; }
    private function asFor(Node $n): \Compile\Mir\For_ { return $n; }
    private function asTryCatch(Node $n): \Compile\Mir\TryCatch_ { return $n; }
    private function asSwitch(Node $n): \Compile\Mir\Switch_ { return $n; }
    private function asCatch(mixed $n): \Compile\Mir\MirCatch { return $n; }
    private function asSwitchArm(mixed $n): \Compile\Mir\SwitchArm_ { return $n; }
    private function asBlock(Node $n): \Compile\Mir\Block { return $n; }
    private function asCmp(Node $n): \Compile\Mir\Cmp { return $n; }
    private function asSpaceship(Node $n): \Compile\Mir\Spaceship { return $n; }
    private function asInstanceof(Node $n): \Compile\Mir\Instanceof_ { return $n; }
    private function asNot(Node $n): \Compile\Mir\Not_ { return $n; }
    private function asCast(Node $n): \Compile\Mir\Cast { return $n; }
    private function asTernary(Node $n): \Compile\Mir\Ternary { return $n; }
    private function asNullCoalesce(Node $n): \Compile\Mir\NullCoalesce_ { return $n; }
    private function asIsset(Node $n): \Compile\Mir\Isset_ { return $n; }
    private function asMatch(Node $n): \Compile\Mir\Match_ { return $n; }
    private function asMatchArm(mixed $n): \Compile\Mir\MatchArm_ { return $n; }
    private function asSpread(Node $n): \Compile\Mir\Spread_ { return $n; }
    private function asArrayLit(Node $n): \Compile\Mir\ArrayLit { return $n; }
    private function asConcat(Node $n): \Compile\Mir\Concat { return $n; }
    private function asAdd(Node $n): \Compile\Mir\Add { return $n; }
    private function asSub(Node $n): \Compile\Mir\Sub { return $n; }
    private function asMul(Node $n): \Compile\Mir\Mul { return $n; }
    private function asDiv(Node $n): \Compile\Mir\Div { return $n; }
    private function asMod(Node $n): \Compile\Mir\Mod { return $n; }
}
