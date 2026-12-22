<?php

namespace Compile\Mir;

/**
 * Where each local of the function being emitted lives.
 *
 * The common case is an `alloca` slot ({@see $slots}). Three kinds of local are
 * indirected instead:
 *  - a by-ref param ({@see $refLocals}) holds the CALLER's address — loads and
 *    stores deref it;
 *  - a static local, or a `global $x` name in `__main`, is backed by a module
 *    global cell ({@see $globalBacked}) so its value survives the frame;
 *  - a local captured by-ref by a closure ({@see $byRefCaptured}) is heap-boxed
 *    so the closure and the frame see the same cell.
 *
 * One instance per {@see EmitLlvm::emit()}; refilled per function.
 */
final class LocalSlots
{
    /** @var array<string, string> local name → alloca SSA id */
    public array $slots = [];
    /** @var array<string, true> the unboxed `int|float` locals of the current fn ({@see NumLocals}) */
    public array $numLocals = [];
    /** @var array<string, string[]> num local → [payload alloca, subtype-bit alloca] */
    public array $numSlots = [];
    /** @var array<string, true> by-ref param names in the current fn */
    public array $refLocals = [];
    /** @var array<string, Type> by-ref param name → its DECLARED type.
     *  A store through the reference must match what the CALLER's slot reads,
     *  and the declared param type is the only statement of that contract —
     *  {@see Passes\Monomorphize} specializes a by-ref param to the caller's
     *  actual slot type precisely so this is knowable here. */
    public array $refParamTypes = [];
    /** @var array<string, bool> by-ref param names retyped to a cell from a typed scalar ({@see \Compile\Mir\Param::$retypedByRef}) */
    public array $refParamRetyped = [];
    /** @var array<string, true> a closure's BY-REF CAPTURE params: each slot holds
     *  the enclosing frame's reference box for that local, so the box holds the
     *  local's representation — unlike a declared `&$v` param, which may point
     *  at an array element of any representation. */
    public array $captureRefs = [];
    /** @var array<string, string> static-local / `global $x` name → global cell */
    public array $globalBacked = [];
    /** @var array<string, Type> locals captured by-ref by a closure (heap-boxed)
     *  → the captured value's type, which is what the box's last release drops
     *  it by. A name captured at two different kinds reads `cell`: a raw word
     *  there is a no-op to `__mir_cell_drop`, a leak rather than a misroute. */
    public array $byRefCaptured = [];

    /** @var array<string, true> locals this function `unset()`s anywhere — the
     *  one thing that can make a raw scalar slot mean "not set" rather than
     *  "holds zero" ({@see \Compile\Mir\Passes\EmitLlvmObjects::emitIssetTarget}) */
    public array $unsetNames = [];

    /** @var array<string, true> the subset an `unset()` actually NAMES. The set
     *  above is wider — it also holds null-initialised statics, which block the
     *  isset() fold for a different reason and must NOT get a binding flag. */
    public array $unsetTargets = [];

    /** @var array<string, string> a global-backed name this function `unset()`s
     *  → the i1 slot holding whether the NAME is still bound in this call.
     *  `unset($static)` breaks the binding, it does not destroy the storage. */
    public array $unsetBound = [];
    /** @var array<string, string> name → the slot it owned BEFORE `$name = &$src`
     *  rebound it to `$src`'s slot ('' when it owned none). Presence means the
     *  name is currently an ALIAS, which `unset($name)` has to know: php's
     *  `unset` on a reference breaks that one binding and leaves the aliased
     *  storage alone, while zeroing the shared slot wipes the source. Restoring
     *  the saved slot (rather than allocating a new one) keeps the unbind free
     *  of an alloca inside a loop.
     *  Declared LAST — a field added mid-struct shifts every later offset. */
    public array $aliasLocals = [];
    /** @var array<string, true> locals a `&` in a STORING position points at —
     *  a `[&$a]` element today. Heap-boxed on entry exactly like
     *  {@see $byRefCaptured}, for the same reason: the reference outlives the
     *  frame's stack slot. Appended LAST for the same offset reason as above. */
    public array $refCellTargets = [];

    /**
     * True when this function contains a `try` (only a try emits a catch pad).
     * Declared AFTER the arrays above — a field
     * added mid-struct shifts every later offset; the map that follows was
     * appended later still.
     */
    public bool $hasTry = false;

    /** @var array<string, Type> static-local / superglobal name → the DECL's
     *  unified type, which is what the cell's release-before-overwrite dispatches
     *  on ({@see \Compile\Mir\Passes\EmitLlvmLocals::emitStoreLocal}): the
     *  store node carries the VALUE's type, and the old value need not share it.
     *  Declared LAST — a field added mid-struct shifts every later offset. */
    public array $globalBackedType = [];

    /** @var array<string, string> a local whose reference BOX this frame made
     *  ({@see $byRefCaptured}, {@see $refCellTargets}) → the alloca holding
     *  that box. The frame owns one count on it and gives it back on every
     *  exit. Kept apart from the slot, which `$name = &$src` may rebind.
     *  Declared LAST — a field added mid-struct shifts every later offset. */
    public array $ownedBoxes = [];

    /** @var array<string, string[]> a by-ref PARAMETER a closure captures by
     *  reference, moved into a frame box ({@see \Compile\Mir\Passes\EmitLlvmModule::
     *  boxCapturedByRefParamIr}) → [alloca of the caller's address, alloca of the
     *  box] the exit writes back through; both null when the caller's storage
     *  already was a box. Declared LAST. */
    public array $byRefParamWb = [];

    /**
     * Locals a reference CELL points at ({@see \Compile\Mir\RefCell_}). Only a
     * plain local is collected here — a property / element / static-prop source
     * is addressed through its container and needs no per-frame box.
     */
    /** Narrow to the concrete class so a field read uses ITS offsets. */
    private static function asRefCell(Node $n): RefCell_ { return $n; }

    /**
     * `$a = &$b` makes the two names ONE reference, so they have to share one
     * representation: when either is a ref-cell target (boxed, cell-typed) the
     * other becomes one too. Aliasing a boxed name onto a plain slot left the
     * name reading that slot's raw value as a box address — `$o = 1; $r =
     * [&$o]; $o = &$x;` then dereferenced 2 and faulted. Both collectors
     * ({@see collectRefCellTargets}, InferNodes::collectRefCellLocals) close
     * over this, so the emitter and the retype agree on every name.
     *
     * @param array<string, true> $set
     * @return array<string, true>
     */
    public static function closeRefCellsOverAliases(Node $body, array $set): array
    {
        if ($set === []) { return $set; }
        /** @var array<int, array<int, string>> $pairs */
        $pairs = [];
        self::collectAliasPairs($body, $pairs);
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($pairs as $p) {
                $a = $p[0];
                $b = $p[1];
                if (isset($set[$a]) && !isset($set[$b])) { $set[$b] = true; $grew = true; }
                if (isset($set[$b]) && !isset($set[$a])) { $set[$a] = true; $grew = true; }
            }
        }
        return $set;
    }

    /** @param array<int, array<int, string>> $pairs */
    private static function collectAliasPairs(Node $n, array &$pairs): void
    {
        if ($n->kind === Node::KIND_REF_ALIAS) {
            $ra = self::asRefAlias($n);
            $pairs[] = [$ra->target, $ra->source];
            return;
        }
        foreach (Walk::children($n) as $c) {
            self::collectAliasPairs($c, $pairs);
        }
    }

    private static function asRefAlias(Node $n): RefAlias_ { return $n; }

    /**
     * The locals a `$a = &$b` binds through a shared BOX rather than a shared
     * alloca. Sharing the alloca is decided once, at emit time, so it cannot
     * follow control flow: `if ($c) { $p = &$x; } $p = 5;` wrote `$x` on the
     * path that never bound it, and `$w = &$a[0]; $w = &$x;` kept the element
     * box's tag in `$x`. A box makes the binding a run-time value: both names
     * are ref-cell targets (cell-typed, frame-boxed) and the alias copies the
     * box pointer. Both collectors (the emitter, InferNodes) call this, so they
     * agree on every name.
     *
     * Left to the shared alloca: a by-ref parameter (its slot is the caller's
     * address, whose representation the caller chose), a `static` / `global`
     * name and a superglobal (a module cell), `$this`, and every name of a
     * generator or a by-ref-returning frame (neither releases frame boxes).
     *
     * @param string[] $globalNames
     * @return array<string, true>
     */
    public static function aliasBoxNames(FunctionDef $fn, array $globalNames): array
    {
        if ($fn->returnsByRef || $fn->isGenerator) { return []; }
        /** @var array<int, array<int, string>> $pairs */
        $pairs = [];
        self::collectAliasPairs($fn->body, $pairs);
        if ($pairs === []) { return []; }
        /** @var array<string, true> $skip */
        $skip = ['this' => true, 'GLOBALS' => true, '_SERVER' => true, '_GET' => true, '_POST' => true,
            '_FILES' => true, '_COOKIE' => true, '_SESSION' => true, '_REQUEST' => true, '_ENV' => true];
        foreach ($fn->params as $p) {
            if ($p->byRef) { $skip[$p->name] = true; }
        }
        if ($fn->name === '__main') {
            foreach ($globalNames as $g) { $skip[$g] = true; }
        }
        self::collectStaticDeclNames($fn->body, $skip);
        // One binding, one representation: a chain through a left-alone name
        // (`$s = &$_SESSION; $t = &$s;`) is left alone as a whole.
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($pairs as $p) {
                if (isset($skip[$p[0]]) !== isset($skip[$p[1]])) {
                    $skip[$p[0]] = true;
                    $skip[$p[1]] = true;
                    $grew = true;
                }
            }
        }
        /** @var array<string, true> $out */
        $out = [];
        foreach ($pairs as $p) {
            $a = $p[0];
            $b = $p[1];
            if ($a === $b || isset($skip[$a]) || isset($skip[$b])) { continue; }
            $out[$a] = true;
            $out[$b] = true;
        }
        return $out;
    }

    /** @param array<string, true> $out */
    private static function collectStaticDeclNames(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) {
            $out[$n->name] = true;
            return;
        }
        if ($n->kind === Node::KIND_CLOSURE) { return; }
        foreach (Walk::children($n) as $c) {
            self::collectStaticDeclNames($c, $out);
        }
    }

    public function collectRefCellTargets(Node $n): void
    {
        if ($n->kind === Node::KIND_REF_CELL) {
            $rc = self::asRefCell($n);
            $lv = $rc->refSource;
            if ($lv->kind === Node::KIND_LOAD_LOCAL) {
                $this->refCellTargets[$lv->name] = true;
            }
            return;
        }
        foreach (Walk::children($n) as $c) {
            $this->collectRefCellTargets($c);
        }
    }

    /**
     * Every local name whose raw slot can mean "not set" rather than "holds
     * zero": one this function `unset()`s, and a `static` declared with no
     * initialiser or a null one.
     *
     * The static half is a TYPE LIE the emitter has to work around —
     * `static $d = null` is typed `int` in MIR (the null rides the slot's zero),
     * so its kind cannot be asked. The decl node can: no init child, or a
     * null-const one.
     */
    public function collectUnsetNames(Node $n): void
    {
        if ($n->kind === Node::KIND_UNSET) {
            foreach (Walk::children($n) as $t) {
                if ($t->kind === Node::KIND_LOAD_LOCAL) {
                    $this->unsetNames[$t->name] = true;
                    $this->unsetTargets[$t->name] = true;
                }
            }
            return;
        }
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) {
            $kids = Walk::children($n);
            if (\count($kids) === 0 || $kids[0]->kind === Node::KIND_NULL_CONST) {
                $this->unsetNames[$n->name] = true;
            }
            return;
        }
        foreach (Walk::children($n) as $c) {
            $this->collectUnsetNames($c);
        }
    }

    /** The `$v = &$xs[$k]` heading a by-ref foreach bound per element, else null. */
    private static function boundForeachRef(Node $n): ?RefAddr_
    {
        if (!$n instanceof Foreach_ || !$n->bindRef || !$n->body instanceof Block) {
            return null;
        }
        $first = $n->body->stmts[0] ?? null;
        return $first instanceof RefAddr_ ? $first : null;
    }

    /**
     * Each local under `$n` that a reference binding rebinds on some paths only (a closure's body is its own
     * frame): a by-ref foreach bound per element, or a `=&` that is not a direct statement of the body. The
     * emitter's ref-local model is textual, so such a name must be a reference on every path.
     *
     * @param array<string, Type> $out
     */
    public static function boundRefTypes(Node $n, array &$out, bool $direct = true): void
    {
        $bound = self::boundForeachRef($n);
        if ($bound !== null) {
            $out[$bound->target] = $bound->lvalue->type;
        } elseif (!$direct && $n instanceof RefAddr_) {
            $out[$n->target] = $n->erased ? Type::unknown() : $n->lvalue->type;
        } elseif (!$direct && $n instanceof RefBind_) {
            $out[$n->target] = $n->call->type;
        }
        $direct = $direct && $n instanceof Block;
        foreach (Walk::children($n) as $c) {
            self::boundRefTypes($c, $out, $direct);
        }
    }

    public function noteByRefCaptured(string $name, Type $type): void
    {
        $prev = $this->byRefCaptured[$name] ?? null;
        $this->byRefCaptured[$name] = ($prev === null || $prev->kind === $type->kind) ? $type : Type::cell();
    }

    public function collectByRefCaptured(Node $n): void
    {
        // A by-ref foreach bound per element makes `$v` a reference on whichever path reaches it, or on none
        // (an empty array, a branch not taken): `$v` lives in a box from entry, as a by-ref captured local does.
        $bound = self::boundForeachRef($n);
        if ($bound !== null) {
            $this->noteByRefCaptured($bound->target, $bound->lvalue->type);
        }
        if ($n->kind === Node::KIND_CLOSURE) {
            $cl = $n;
            $i = 0;
            foreach ($cl->captures as $c) {
                if (($cl->captureByRef[$i] ?? false) && $c->kind === Node::KIND_LOAD_LOCAL) {
                    $this->noteByRefCaptured($c->name, $c->type);
                }
                $i = $i + 1;
            }
            return;
        }
        foreach (Walk::children($n) as $c) {
            $this->collectByRefCaptured($c);
        }
    }

    /**
     * Pre-scan: register every static-local name → its global cell so
     * Load/StoreLocal route to the cell and preallocateLocals skips an
     * alloca. Recurses through structured control flow.
     */
    public function collectStatics(Node $n): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_STATIC_LOCAL_DECL) {
            $this->globalBacked[$n->name] = $n->cell;
            $this->globalBackedType[$n->name] = $n->type;
            return;
        }
        if ($k === Node::KIND_BLOCK) {
            foreach ($n->stmts as $s) { $this->collectStatics($s); }
            return;
        }
        if ($k === Node::KIND_IF) {
            $this->collectStatics($n->then);
            if ($n->else !== null) { $this->collectStatics($n->else); }
            return;
        }
        if ($k === Node::KIND_WHILE) {
            $this->collectStatics($n->body);
            return;
        }
        if ($k === Node::KIND_FOR) {
            $this->collectStatics($n->body);
            return;
        }
        if ($k === Node::KIND_DOWHILE) {
            $this->collectStatics($n->body);
            return;
        }
        if ($k === Node::KIND_FOREACH) {
            $this->collectStatics($n->body);
            return;
        }
        if ($k === Node::KIND_SWITCH) {
            foreach ($n->arms as $arm) {
                foreach ($arm->body as $s) { $this->collectStatics($s); }
            }
            return;
        }
    }
    /** Set {@see $hasTry} from one function body: any `try` anywhere in the tree. */
    public function collectHasTry(Node $n): void
    {
        if ($this->hasTry) { return; }
        if ($n->kind === Node::KIND_TRY_CATCH) { $this->hasTry = true; return; }
        foreach (Walk::children($n) as $c) { $this->collectHasTry($c); }
    }

    /** @var array<string, bool> locals some `$name = &$a[$k]` binds (collected
     *  per body by {@see collectElemRefTargets}). Declared LAST. */
    public array $elemRefTargets = [];

    /** @var array<string, string> name → `alloca ptr` holding the element's
     *  reference BOX this frame co-owns while `$name` is bound to it (null
     *  when unbound). Declared LAST. */
    public array $elemRefBoxes = [];

    public function collectElemRefTargets(Node $n): void
    {
        if ($n instanceof \Compile\Mir\RefAddr_ && $n->lvalue->kind === Node::KIND_ARRAY_ACCESS) {
            $this->elemRefTargets[$n->target] = true;
        }
        foreach (Walk::children($n) as $c) { $this->collectElemRefTargets($c); }
    }

    /** @var array<string, true> {@see aliasBoxNames} of the function being
     *  emitted. Declared LAST. */
    public array $aliasBoxNames = [];

    /** {@see collectRefCellTargets} plus {@see $aliasBoxNames}, closed over aliases. */
    public function collectRefCellSet(Node $body): void
    {
        $this->refCellTargets = [];
        $this->collectRefCellTargets($body);
        foreach ($this->aliasBoxNames as $an => $_) { $this->refCellTargets[$an] = true; }
        $this->refCellTargets = self::closeRefCellsOverAliases($body, $this->refCellTargets);
    }
}
