<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\LoadLocal;
use Compile\Mir\Node;
use Compile\Mir\Param;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;
use Compile\Mir\VecCopyOnAssign;

/**
 * References for {@see Lower} (docs/design/native/references.md): the storage classes of {@see RefPlan}.
 *
 * An A name is `addr` (a vreg pointing at its value word) plus, when it can own its binding, `own` (the box
 * this frame holds a count on, 0 = none; invariant: own ≠ 0 ⇒ addr = own). Every read is a load through
 * `addr`, every store the container-slot store of §4 (retain the new value unless fresh, store, release the
 * old one by {@see \Compile\Mir\Ownership::refSlotDropFlavor}). An S name stays a vreg and is copied into a
 * frame slot (`fslot`) across the one call that takes its address, copied back right after the call and
 * before its exception check. Every exit, normal or exceptional, releases the `own` boxes.
 */
trait LowerRefs
{
    private RefPlan $rp;
    /** @var array<string, int> A name → address vreg */
    private array $refAddr = [];
    /** @var array<string, int> owning A name → box vreg (0 = none) */
    private array $refOwn = [];
    /** @var array<string, string> frame-boxed name → value class: its box is allocated at the first access that needs one ({@see boxAt}) */
    private array $lazyBox = [];
    /** frame slots in use by the call being lowered (a nested call allocates above) */
    private int $slotTop = 0;
    /** @var string[] copy-backs owed after the current call: local name */
    private array $postName = [];
    /** @var int[] the frame slot each copies back from */
    private array $postSlot = [];
    /** @var bool[] an element of it was handed out (its buffer is pinned for the call) */
    private array $postElem = [];

    private function isRef(string $name): bool
    {
        return isset($this->rp->addressed[$name]);
    }

    private function resetRefs(FunctionDef $fd): void
    {
        $this->rp = new RefPlan($fd, $this->callees, $this->refTargets(...));
        $this->refAddr = [];
        $this->refOwn = [];
        $this->lazyBox = [];
        $this->slotTop = 0;
        $this->postName = [];
        $this->postSlot = [];
        $this->postElem = [];
    }

    /**
     * The bodies a method / static / constructor call can reach (a superset of what {@see methodCall} arms):
     * {@see RefPlan} checks their by-ref parameters. A cell receiver's targets are {@see cellMethodCall}'s.
     * @return FunctionDef[]
     */
    private function refTargets(Node $n): array
    {
        /** @var string[] $fns */
        $fns = [];
        if ($n instanceof \Compile\Mir\NewObj) {
            if (!$n->bare && $this->ct->has($n->class)) {
                $fns[] = $this->ct->methodFn($n->class, '__construct');
            }
        } elseif ($n instanceof \Compile\Mir\MethodCall_) {
            if ($n->direct !== '') {
                $fns[] = $n->direct;
            } elseif (self::kind($n->object->type) !== 'c') {
                foreach ($this->ct->concreteOf($n->object->type) ?? [] as $c) {
                    $fns[] = $this->ct->methodFn($c, $n->method);
                }
            }
        } elseif ($n instanceof \Compile\Mir\StaticCall_ && $this->ct->has($n->class)) {
            $fns[] = $this->ct->methodFn($n->class, $n->method, $n->staticClass);
        }
        /** @var FunctionDef[] $out */
        $out = [];
        foreach (\array_unique($fns) as $fn) {
            if ($fn !== '' && isset($this->callees[$fn])) {
                $out[] = $this->callees[$fn];
            }
        }
        return $out;
    }

    /** `$x` ⇄ `$y` alias pairs agree on one value class (the box holds one representation, never converted). */
    private function refKinds(): void
    {
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($this->rp->aliases as $pr) {
                $a = $this->localKind[$pr[0]] ?? '';
                $b = $this->localKind[$pr[1]] ?? '';
                if ($a === '' && $b !== '') {
                    $this->localKind[$pr[0]] = $b;
                    $grew = true;
                } elseif ($b === '' && $a !== '') {
                    $this->localKind[$pr[1]] = $a;
                    $grew = true;
                } elseif ($a !== $b) {
                    $this->reject('reference $' . $pr[0] . ' = &$' . $pr[1] . ' across value classes', $a . '/' . $b);
                }
            }
        }
        foreach ($this->rp->addressed as $name => $_) {
            if (!isset($this->localKind[$name])) {
                $t = $this->rp->binding[$name] ?? null;
                $k = $t === null ? '' : self::kind($t);
                if ($k !== '') {
                    $this->localKind[$name] = $k;
                }
            }
            // a box of a cell is no REF cell: its value word holds a plain (non-REF) cell, dropped by `ref_rel_c`
            if (($this->localKind[$name] ?? '') === '') {
                $this->reject('reference $' . $name, ($this->rp->binding[$name] ?? Type::unknown())->toString());
            }
        }
    }

    /** Function entry, after the parameters: module cells, frame boxes, the `own` vregs. */
    private function refEntry(): void
    {
        foreach ($this->rp->addressed as $name => $_) {
            $k = $this->localKind[$name];
            if (isset($this->rp->cell[$name])) {
                $a = $this->f->newVreg();
                $this->emit(new LirOp('adr', $a, [], -MemoryAbi::REF_MAGIC_OFFSET, false, $this->cellSym($this->rp->cell[$name], $k === 'c')));
                $this->refAddr[$name] = $a;
                if (isset($this->rp->owning[$name])) {
                    $o = $this->f->newVreg();
                    $this->emit(new LirOp('mov', $o, [$a]));
                    $this->refOwn[$name] = $o;
                }
            } elseif (isset($this->rp->boxed[$name])) {
                // lazy (references.md lead decision 4): a name bound by `=&` / `&f()` before any access never allocates
                $this->refAddr[$name] = $this->kInt(0);
                $this->refOwn[$name] = $this->kInt(0);
                $this->lazyBox[$name] = $k;
            } elseif (isset($this->rp->owning[$name])) {
                $this->refOwn[$name] = $this->kInt(0);
            }
            if (isset($this->rp->scopedVar[$name]) && !isset($this->refAddr[$name])) {
                $this->refAddr[$name] = $this->kInt(0);
            }
        }
    }

    /**
     * The address of `$name`'s value word. A lazily boxed name with no box yet (address 0) gets a fresh one
     * here, at run time: the first access before any binding.
     */
    private function boxAt(string $name): int
    {
        $a = $this->refAddr[$name];
        if (!isset($this->lazyBox[$name])) {
            return $a;
        }
        $alloc = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $alloc->id, $join->id));
        $this->start($alloc);
        $b = $this->newBox($this->lazyBox[$name]);
        $this->emit(new LirOp('mov', $a, [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$name], [$b]));
        $this->start($join);
        return $a;
    }

    /** A fresh box holding the null of value class `$k` ('' for a string: the immortal empty literal). */
    private function newBox(string $k): int
    {
        return $this->call(RefRuntime::NEW, [$this->nullOf($k)], 'i');
    }

    /** The word a fresh slot of value class `$k` starts as: '' for a string, `CELL_NULL` for a cell, else 0. */
    private function nullOf(string $k): int
    {
        return $k === 's' ? $this->lit('') : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
    }

    /**
     * A module cell as a static box in `__DATA,__data`: `[magic, 0, REF_RC_STATIC]` (§2.2, lead decision 1).
     * `$cell` is the MIR global (`@g_x`, `@f__sl_x`); the address of its value word is the symbol + 8.
     */
    private function cellSym(string $cell, bool $cellKind = false): string
    {
        $sym = 'nrt_g_' . \substr(self::symbol(\ltrim($cell, '@')), 4);
        $this->rwData[$sym] ??= \pack('P', MemoryAbi::REF_TAG_MAGIC) . \pack('P', $cellKind ? MemoryAbi::CELL_NULL : 0) . \pack('P', MemoryAbi::REF_RC_STATIC);
        return $sym;
    }

    private function boxRel(string $name): string
    {
        $t = $this->rp->binding[$name] ?? Type::unknown();
        $sym = RefRuntime::relFor($this->own->boxValueFlavor($t));
        if ($sym === null) {
            $this->reject('reference box of $' . $name, $t->toString());
        }
        return $sym;
    }

    /** Every exit: give back the boxes this frame holds. */
    private function refExit(): void
    {
        foreach ($this->refOwn as $name => $o) {
            $this->call($this->boxRel($name), [$o], '');
        }
    }

    // ── reads and stores ──────────────────────────────────────────────

    private function refLoad(string $name): int
    {
        $a = $this->boxAt($name);
        if ($this->localKind[$name] === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $d, [$a], 0));
            return $d;
        }
        if ($this->localKind[$name] === 'c') {
            return $this->cellElemRead($this->ldw($a, 0));
        }
        return $this->ldw($a, 0);
    }

    /** Raw store of `$v` into the value word (no counts move). */
    private function refPut(string $name, int $v): void
    {
        $this->emit(new LirOp($this->localKind[$name] === 'f' ? 'stf' : 'st', -1, [$v, $this->boxAt($name)], 0));
    }

    /** `$name = value` through `addr` (§4): the new value co-owned unless fresh, the displaced one released after the store. */
    private function refStore(StoreLocal $n): int
    {
        $name = $n->name;
        $k = $this->localKind[$name];
        $val = $n->value;
        if ($val instanceof LoadLocal && $val->name === $name) {
            return $this->refLoad($name);
        }
        if ($k === 's') {
            $app = $this->selfAppend($n);
            if ($app >= 0) {
                return $app;
            }
        }
        if ($k === 'f') {
            $v = $this->asF($val);
        } elseif ($k === 'o') {
            $v = $this->argFor('o', $val);
        } elseif ($k === 'c') {
            $v = $this->cellElemWord($val);
        } else {
            if (self::kind($val->type) !== $k) {
                $this->rejectNode($n);
            }
            $v = $this->expr($val);
        }
        if ($k !== 'c') {
            $this->refCoOwn($val, $v, $k);
        }
        $drop = $this->own->refSlotDropFlavor($this->rp->binding[$name] ?? $n->type, isset($this->rp->cell[$name]));
        $old = $drop !== '' ? $this->ldw($this->boxAt($name), 0) : -1;
        $this->refPut($name, $v);
        if ($old >= 0) {
            $this->releaseFlavor($drop, $old, '$' . $name);
        }
        return $v;
    }

    /** The co-owner retain of a value a reference slot now holds: a fresh string / array / object moves in. */
    private function refCoOwn(Node $v, int $r, string $k): void
    {
        if ($k === 's' || $k === 'a') {
            $this->coOwn($v, $r);
        } elseif ($k === 'o' && !$this->freshObj($v) && $v->kind !== Node::KIND_NULL_CONST) {
            $this->call(ObjectRuntime::RETAIN, [$r], '');
        }
    }

    private function refIncDec(IncDec $n, bool $value): int
    {
        if ($this->localKind[$n->name] === 'c') {
            if ($value && !$n->prefix) {
                $this->reject('postfix ' . $n->op . $n->op . ' of reference $' . $n->name . ' in value context', 'cell');
            }
            // the step's result is fresh (+1 for a string / big step); the slot drops what it displaced
            $old = $this->refLoad($n->name);
            $this->raiseUsed['TypeError'] = true;
            $d = $this->call(CellRuntime::INCDEC, [$old, $this->kInt($n->op === '-' ? 1 : 0)], 'c');
            $this->refPut($n->name, $d);
            $this->cellDrop($old);
            return $d;
        }
        $old = $this->refLoad($n->name);
        $d = $this->checkedInt($n->op === '+' ? 'add' : 'sub', $old, $this->kInt(1));
        $this->refPut($n->name, $d);
        return $value && !$n->prefix ? $old : $d;
    }

    // ── bindings ──────────────────────────────────────────────────────

    /** The count `$name`'s binding can hand to a new holder: its `own`, a static box, or none (-1). */
    private function ownExpr(string $name): int
    {
        if (isset($this->refOwn[$name])) {
            $this->boxAt($name);
            return $this->refOwn[$name];
        }
        return isset($this->rp->cell[$name]) ? $this->refAddr[$name] : -1;
    }

    /** `$y = &$x` (§3.3): retain the source's box, release the target's, share the address. */
    private function refAlias(RefAlias_ $n): void
    {
        $t = $n->target;
        $s = $n->source;
        if ($t === $s) {
            return;
        }
        $src = $this->ownExpr($s);
        if ($src >= 0) {
            $this->call(RefRuntime::RETAIN, [$src], '');
        }
        $this->call($this->boxRel($t), [$this->refOwn[$t]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$t], [$this->refAddr[$s]]));
        if ($src >= 0) {
            $this->emit(new LirOp('mov', $this->refOwn[$t], [$src]));
        } else {
            $this->emit(new LirOp('const', $this->refOwn[$t], [], 0));
        }
    }

    /**
     * The value-word address of `C::$p` / `$GLOBALS['x']` as a static box (count-free: `REF_RC_STATIC`), read as
     * value class `$k`; a slot of another class (a `global` binding of another representation) is refused.
     */
    private function staticBox(\Compile\Mir\StaticProp_ $sp, string $k, Node $at): int
    {
        $bt = $this->globalBinding[$sp->global] ?? null;
        if ($this->staticKind($sp->type, $sp->global) !== $k || ($bt !== null && self::kind($bt) !== $k)) {
            $this->rejectNode($at);
        }
        return $this->staticSlot($sp->global, $k);
    }

    /** `$r = &C::$p` (`$r = &$GLOBALS['x']`): `$r` binds the static box (no count to take), releasing its old binding. */
    private function refAddr(\Compile\Mir\RefAddr_ $n): void
    {
        $lv = $n->lvalue;
        if (!($lv instanceof \Compile\Mir\StaticProp_)) {
            $this->rejectNode($n);
        }
        $t = $n->target;
        $a = $this->staticBox($lv, $this->localKind[$t], $n);
        $this->call($this->boxRel($t), [$this->refOwn[$t]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$t], [$a]));
        $this->emit(new LirOp('mov', $this->refOwn[$t], [$a]));
    }

    /** `$r = &f()`: the callee hands back an owned box (+1), which becomes `$r`'s binding. */
    private function refBind(RefBind_ $n): void
    {
        $call = $n->call;
        if (self::kind($call->type) !== $this->localKind[$n->target]) {
            $this->rejectNode($n);
        }
        if ($call instanceof Call) {
            $b = $this->userCall($call, true);
        } elseif ($call instanceof \Compile\Mir\MethodCall_ || $call instanceof \Compile\Mir\StaticCall_) {
            $this->refRaw = true;
            $b = $this->exprOf($call);
            if ($this->refRaw) {
                $this->rejectNode($n);
            }
        } else {
            $this->rejectNode($n);
        }
        $this->call($this->boxRel($n->target), [$this->refOwn[$n->target]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$n->target], [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$n->target], [$b]));
    }

    /**
     * The by-ref method call being lowered for `$r = &$o->m()` keeps its box: set by {@see refBind}, taken (and
     * cleared) by the first method / static call lowered after it ({@see takeRefRaw}).
     */
    private bool $refRaw = false;

    private function takeRefRaw(): bool
    {
        $r = $this->refRaw;
        $this->refRaw = false;
        return $r;
    }

    /** A by-ref function's box in value context: borrow the value, take a count on it, give the box back. */
    private function derefResult(Node $n, int $box): int
    {
        $k = self::kind($n->type);
        if ($k === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $d, [$box], 0));
        } else {
            $d = $this->ldw($box, 0);
            if ($k === 's') {
                $this->call(Runtime::RETAIN, [$d], '');
            } elseif ($k === 'a') {
                $this->call(ArrayRuntime::RETAIN, [$d], '');
            } elseif ($k === 'o') {
                $this->call(ObjectRuntime::RETAIN, [$d], '');
            } elseif ($k === 'c') {
                $d = $this->cellElemRead($d);
                $this->call(CellRuntime::RETAIN, [$d], '');
            } elseif ($k !== 'i') {
                $this->rejectNode($n);
            }
        }
        $sym = RefRuntime::relFor($this->own->boxValueFlavor($n->type));
        if ($sym === null) {
            $this->rejectNode($n);
        }
        $this->call($sym, [$box], '');
        return $d;
    }

    /**
     * `return $x` from a by-ref function: an owned box (+1). A module cell or a frame box is handed out
     * with a count; any other value goes into a fresh box (php: a reference to a dying local is a copy).
     */
    private function refReturnBox(Node $v): int
    {
        $k = self::kind($this->fd->returnType);
        if ($v instanceof LoadLocal && $this->isRef($v->name)) {
            $src = isset($this->rp->nonBox[$v->name]) ? -1 : $this->ownExpr($v->name);
            if ($src < 0) {
                $this->reject('return by reference of $' . $v->name . ' (a by-ref param / element binding: needs REF cells, step 7)', '');
            }
            $this->call(RefRuntime::RETAIN, [$src], '');
            return $src;
        }
        $u = self::under($v);
        if ($u instanceof \Compile\Mir\StaticProp_) {
            // the static box itself (its count is static: nothing to take)
            return $this->staticBox($u, $k, $v);
        }
        if ($u instanceof \Compile\Mir\PropertyAccess_ || $u instanceof ArrayAccess_) {
            // php hands out a reference to the slot itself: a fresh box would be a silent copy
            $this->reject('return by reference of ' . $u->kind . ' (a slot: needs its box, M6.6 / M6.8)', $v->type->toString());
        }
        if ($k === 'c') {
            // php: a reference to a dying local / temporary is a copy; the box co-owns the cell
            return $this->call(RefRuntime::NEW, [$this->cellElemWord($v)], 'i');
        }
        if ($k === '' || self::kind($v->type) !== $k) {
            $this->rejectNode($v);
        }
        $r = $k === 'f' ? $this->asF($v) : $this->expr($v);
        $this->refCoOwn($v, $r, $k);
        if ($k === 'f') {
            $w = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $w, [$r]));
            $r = $w;
        }
        return $this->call(RefRuntime::NEW, [$r], 'i');
    }

    /** `unset($x)` of an A name: the binding is broken, the name is a fresh variable (a scoped foreach var: nothing). */
    private function refUnset(string $name): void
    {
        if (isset($this->rp->scopedVar[$name]) && !isset($this->refOwn[$name])) {
            return;
        }
        if (isset($this->rp->cell[$name]) && $this->fn === '__main') {
            // the main scope's name IS the global: no frame holds it while main runs, so dropping the value is
            // the unset (a later `global $x` sees null). An alias in main would keep the value: refused
            if (isset($this->rp->mainAliased[$name])) {
                $this->reject('unset of module cell $' . $name . ' aliased in the main scope', '');
            }
            $k = $this->localKind[$name];
            $this->refStore(new StoreLocal($name, $k === 'c' ? new \Compile\Mir\NullConst(Type::null_())
                : ($k === 's' ? new \Compile\Mir\StringConst('', Type::string_()) : new \Compile\Mir\IntConst(0, Type::int_())), $this->rp->binding[$name] ?? Type::unknown()));
            return;
        }
        $this->call($this->boxRel($name), [$this->refOwn[$name]], '');
        if (isset($this->lazyBox[$name])) {
            $this->emit(new LirOp('const', $this->refAddr[$name], [], 0));
            $this->emit(new LirOp('const', $this->refOwn[$name], [], 0));
            return;
        }
        $b = $this->newBox($this->localKind[$name]);
        $this->emit(new LirOp('mov', $this->refAddr[$name], [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$name], [$b]));
    }

    /** `static $x = init;`: once, guarded by a writable word; a `global` decl binds at entry and emits nothing. */
    private function staticDecl(StaticLocalDecl_ $n): void
    {
        if ($n->guard === '' || $n->init === null) {
            return;
        }
        $g = $this->adrSym($this->cellSym($n->guard));
        $flag = $this->ldw($g, -MemoryAbi::REF_MAGIC_OFFSET);
        $init = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$flag], 0, true, '', 'ne', $done->id, $init->id));
        $this->start($init);
        $this->refStore(new StoreLocal($n->name, $n->init, $n->type));
        $this->emit(new LirOp('st', -1, [$this->kInt(1), $g], -MemoryAbi::REF_MAGIC_OFFSET));
        $this->start($done);
    }

    // ── by-ref arguments ──────────────────────────────────────────────

    /**
     * The address a by-ref parameter `$p` receives for argument `$a` (§3.3): an A name's `addr`; an S
     * local copied into a frame slot (copied back by {@see refCopyBack}); an element of a V/S local through
     * `a_ref_slot` chained per level, the base in a frame slot (pinned-base rule: nothing the callee can
     * reach relocates that buffer during the call).
     */
    private function refArg(Param $p, Node $a): int
    {
        $pk = self::kind($p->type);
        $root = $a;
        /** @var ArrayAccess_[] $levels */
        $levels = [];
        while ($root instanceof ArrayAccess_) {
            \array_unshift($levels, $root);
            $root = $root->array;
        }
        if ($root instanceof \Compile\Mir\StaticProp_ && $levels === []) {
            return $this->staticBox($root, $pk, $a);
        }
        if (($pk === 'i' || $pk === 'f') && $levels === []
            && ($a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\FloatConst)) {
            // an omitted optional by-ref scalar (a constant default): a scratch slot nobody reads back
            $slot = $this->slotTop++;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
            $fs = $this->fslot($slot);
            $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$pk === 'f' ? $this->asF($a) : $this->expr($a), $fs], 0));
            return $fs;
        }
        if ($levels === [] && $pk !== 'i' && $pk !== 'f' && $pk !== '' && self::constDefault($a)) {
            // an omitted optional by-ref (a constant default: `&$m = []`): a temp the call writes and drops after it
            $tmp = '__bd' . (string)$this->biTmp++;
            $this->localKind[$tmp] = $pk;
            $v = $pk === 'c' ? $this->cellElemWord($a) : ($pk === 's' ? $this->argFor('s', $a) : $this->kInt(0));
            $this->emit(new LirOp('mov', $this->local($tmp), [$v]));
            $root = new LoadLocal($tmp, $p->type);
        }
        if (!($root instanceof LoadLocal)) {
            $this->reject('by-ref argument ' . $a->kind . ' (property / temporary: objects step 8)', $a->type->toString());
        }
        $name = $root->name;
        if ($levels === [] && $this->isRef($name)) {
            if ($this->localKind[$name] !== $pk) {
                $this->reject('by-ref argument $' . $name . ' of another value class than $' . $p->name, $a->type->toString());
            }
            return $this->boxAt($name);
        }
        if ($this->isRef($name)) {
            $this->reject('by-ref element of reference $' . $name . ' (pinned-base rule: needs an element box, step 7)', '');
        }
        $bk = $levels === [] ? $pk : 'a';
        if (($this->localKind[$name] ?? '') !== $bk || !isset($this->locals[$name])) {
            $this->reject('by-ref argument $' . $name . ' for $' . $p->name, $root->type->toString());
        }
        if ($bk !== 'i' && $bk !== 'f' && !$this->ownsBuffer($name, $levels === [])) {
            $this->reject('by-ref argument of borrowed $' . $name, $root->type->toString());
        }
        foreach ($this->postName as $i => $pn) {
            if ($pn === $name) {
                if ($levels !== [] || $this->postElem[$i]) {
                    $this->reject('array $' . $name . ' and its element by reference in one call', '');
                }
                return $this->fslot($this->postSlot[$i]);
            }
        }
        $slot = $this->slotTop++;
        $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
        $this->postName[] = $name;
        $this->postSlot[] = $slot;
        $this->postElem[] = $levels !== [];
        $fs = $this->fslot($slot);
        $this->emit(new LirOp($bk === 'f' ? 'stf' : 'st', -1, [$this->locals[$name], $fs], 0));
        if ($levels === []) {
            return $fs;
        }
        $e = $this->fslot($slot);
        foreach ($levels as $lv) {
            $e = $this->refElem($e, $lv, $lv === $levels[\count($levels) - 1] ? $pk : 'a');
        }
        return $e;
    }

    /**
     * May `$name`'s buffer be separated in place (COW, §4)? A local: as for an element store into it. A
     * by-value parameter is the caller's buffer: a whole-value S copy (`$whole`) is legal once the flow's
     * by-ref-arg retain made it owned; an element or a scoped foreach only when it was copied on entry.
     */
    private function ownsBuffer(string $name, bool $whole): bool
    {
        if (!isset($this->paramNames[$name])) {
            return true;
        }
        if (VecCopyOnAssign::paramCopiedOnEntry($this->fd, $this->paramOf($name), false)) {
            return true;
        }
        return $whole && isset($this->ownLocals[$name]);
    }

    private function fslot(int $i): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('fslot', $d, [], $i));
        return $d;
    }

    /** One level of an element by-ref argument: separate the array at `*$slot`, vivify, the element's address; stamp the element hint. */
    private function refElem(int $slot, ArrayAccess_ $lv, string $ek): int
    {
        $this->pureKey($lv->index);
        $kk = $this->keyKind($lv->index);
        if (self::elemKind($lv->array->type) !== $ek) {
            $this->reject('by-ref element of ' . $lv->array->type->toString(), $lv->type->toString());
        }
        $key = $this->expr($lv->index);
        $null = $this->nullOf($ek);
        $e = $this->call($this->keyed($kk, RefRuntime::SLOT, RefRuntime::SLOT . '_s', RefRuntime::SLOT . '_c'), [$slot, $key, $null], 'i');
        $this->freshKey($lv->index, $kk, $key);
        $this->stamp($this->ldw($slot, 0), $this->storeHint($lv->array->type, $lv->type));
        return $e;
    }

    /**
     * The exception check of a call that took S addresses: every S local takes back what its slot holds on
     * BOTH edges — php keeps a write the callee made before throwing, and the pad's drops see the new value
     * (§5). The call stays directly before its `chkexc` (EhVerify, strip, Retarget rely on it): the landing
     * edge copies back in a cold block, then enters the pad. `$keep`: one arm of a dispatch, whose join
     * ends the copy-backs ({@see refCopyBack} with `$load = false`).
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function refCheck(int $mark, int $top, array $live, bool $keep = false): void
    {
        if (\count($this->postName) === $mark) {
            if (!$keep) {
                $this->slotTop = $top;
            }
            $this->checkExc($live);
            return;
        }
        $land = $this->f->newBlock();
        $cont = $this->f->newBlock();
        $pad = $this->pad($live);
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $land->id, $cont->id));
        $saved = $this->enterCold($land);
        $this->refLoadBack($mark);
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
        $this->cur = $saved;
        $this->start($cont);
        if ($keep) {
            $this->refLoadBack($mark);
            return;
        }
        $this->refCopyBack($mark, $top);
    }

    private function refLoadBack(int $mark): void
    {
        $n = \count($this->postName);
        for ($i = $mark; $i < $n; $i++) {
            $name = $this->postName[$i];
            $fs = $this->fslot($this->postSlot[$i]);
            $this->emit(new LirOp($this->localKind[$name] === 'f' ? 'ldf' : 'ld', $this->locals[$name], [$fs], 0));
            if (\str_starts_with($name, '__bd')) {
                // the omitted by-ref's temp ({@see refArg}): what the callee left in it is dropped
                $this->releaseKind($this->localKind[$name], $this->locals[$name]);
            }
        }
    }

    private function refCopyBack(int $mark, int $top, bool $load = true): void
    {
        if ($load) {
            $this->refLoadBack($mark);
        }
        \array_splice($this->postName, $mark);
        \array_splice($this->postSlot, $mark);
        \array_splice($this->postElem, $mark);
        $this->slotTop = $top;
    }
}
