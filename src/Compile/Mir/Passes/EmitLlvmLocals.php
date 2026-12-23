<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Block;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\BoolConst;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Clone_;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StaticCall_;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RuntimeFeatures;
use Compile\Mir\StringPool;
use Compile\Mir\SsaBuilder;
use Compile\Mir\GeneratorContext;
use Compile\Mir\ControlFlow;
use Compile\Mir\FunctionEmitFrame;
use Compile\Mir\FunctionSignatures;
use Compile\Mir\ArenaContext;
use Compile\Mir\LocalSlots;
use Compile\Mir\RuntimeLibrary;
use Compile\Mir\EmitVisitor;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Yield_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\RefCell_;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\While_;
use Compile\Runtime\BareHost;
use Compile\Runtime\UnifiedArrayRuntime;
use Codegen\Llvm\Module as LlvmModule;

/**
 * Locals: their alloca slots, loads and stores, by-ref aliasing, and the
 * static / global-backed indirections. Where a local LIVES is
 * {@see \Compile\Mir\LocalSlots}; this is how it is read and written.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmLocals
{
    /** One local's frame slot. */
    private function localSlotAlloca(string $slot): string
    {
        return '  ' . $slot . " = alloca i64\n";
    }

    /**
     * A PHP variable's slot, allocated at entry: it starts NULL (0), as a fresh
     * php variable does. A path that reads it before any store — the merge
     * box-back boxing `$a` on the arm that never assigned it — otherwise read
     * whatever the frame held: garbage under x86_64 -O2, which boxed `-128` as
     * an object and crashed every compile that named `Http\\`.
     */
    private function localVarSlot(string $slot): string
    {
        return $this->localSlotAlloca($slot) . '  store i64 0, ptr ' . $slot . "\n";
    }

    private function preallocateRefAlias(RefAlias_ $n): string
    {
        $out = '';
        foreach ([$n->target, $n->source] as $an) {
            if (isset($this->locals->aliasBoxNames[$an]) && !isset($this->locals->globalBacked[$an])
                && !isset($this->locals->slots[$an])) {
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$an] = $slot;
                $out .= $this->localVarSlot($slot);
            }
        }
        return $out;
    }

    private function preallocateRefAddr(\Compile\Mir\RefAddr_ $n): string
    {
        $out = '';
        if (!isset($this->locals->globalBacked[$n->target]) && !isset($this->locals->slots[$n->target])) {
            $slot = $this->ssa->allocReg();
            $this->locals->slots[$n->target] = $slot;
            $out .= $this->localVarSlot($slot);
        }
        return $out . $this->preallocateLocals($n->lvalue);
    }

    private function preallocateLocals(Node $n): string
    {
        $k = $n->kind;
        if ($k === Node::KIND_STORE_LOCAL) {
            $out = '';
            if (!isset($this->locals->globalBacked[$n->name]) && !isset($this->locals->slots[$n->name])) {
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$n->name] = $slot;
                $out .= $this->localVarSlot($slot);
            }
            return $out . $this->preallocateLocals($n->value);
        }
        if ($k === Node::KIND_REF_CELL) {
            // Taking a reference VIVIFIES its target, exactly as php does:
            // `$r = [&$undef];` leaves `$undef` defined and null rather than
            // undefined. Without the slot the promotion below has nothing to
            // box and byRefAddrOf would answer "not addressable", which degrades
            // to a value copy — silently, which is the failure this epic exists
            // to remove. Zeroed, because a fresh php variable is null and not
            // whatever the frame happened to hold.
            // ⚠ Through {@see \Compile\Mir\Walk::children}, NOT a narrowing
            // helper of our own. A `private static function as…(Node): RefCell_`
            // resolves the field offset correctly in a CLASS (Walk, NodeClone,
            // DeadStore all rely on it) and NOT in a TRAIT — and every EmitLlvm*
            // file is a trait on one host. Read here off a trait-local helper,
            // `refSource` came back as garbage and faulted, natively only: Zend
            // resolves the field by NAME, so the whole class of bug is invisible
            // under the fast loop.
            $kids = \Compile\Mir\Walk::children($n);
            $lv = $kids[0];
            if ($lv->kind === Node::KIND_LOAD_LOCAL
                && !isset($this->locals->globalBacked[$lv->name])
                && !isset($this->locals->slots[$lv->name])) {
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$lv->name] = $slot;
                return $this->localSlotAlloca($slot)
                     . '  store i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ', ptr ' . $slot . "\n";
            }
            return $this->preallocateLocals($lv);
        }
        if ($k === Node::KIND_BLOCK) {
            $out = '';
            foreach ($n->stmts as $s) { $out .= $this->preallocateLocals($s); }
            return $out;
        }
        if ($k === Node::KIND_THROW) {
            return $this->preallocateLocals($n->value);
        }
        if ($k === Node::KIND_TRY_CATCH) {
            $tc = $n;
            $out = '';
            foreach ($tc->tryBody as $s) { $out .= $this->preallocateLocals($s); }
            foreach ($tc->catches as $c) {
                $cVar = $this->catchVar($c);
                if ($cVar !== null && !isset($this->locals->slots[$cVar])) {
                    $slot = $this->ssa->allocReg();
                    $this->locals->slots[$cVar] = $slot;
                    $out .= $this->localVarSlot($slot);
                }
                foreach ($this->catchBody($c) as $s) { $out .= $this->preallocateLocals($s); }
            }
            foreach ($tc->finallyBody as $s) { $out .= $this->preallocateLocals($s); }
            return $out;
        }
        if ($k === Node::KIND_IF) {
            $out = $this->preallocateLocals($n->cond);
            $out .= $this->preallocateLocals($n->then);
            if ($n->else !== null) { $out .= $this->preallocateLocals($n->else); }
            return $out;
        }
        if ($k === Node::KIND_WHILE) {
            return $this->preallocateLocals($n->cond) . $this->preallocateLocals($n->body);
        }
        if ($k === Node::KIND_FOR) {
            $out = '';
            if ($n->init !== null) { $out .= $this->preallocateLocals($n->init); }
            if ($n->cond !== null) { $out .= $this->preallocateLocals($n->cond); }
            if ($n->step !== null) { $out .= $this->preallocateLocals($n->step); }
            return $out . $this->preallocateLocals($n->body);
        }
        if ($k === Node::KIND_DOWHILE) {
            return $this->preallocateLocals($n->body) . $this->preallocateLocals($n->cond);
        }
        if ($k === Node::KIND_FOREACH) {
            $out = $this->preallocateLocals($n->array);
            // Hoist the value/key slots to entry so a foreach nested in a
            // branch doesn't leave its slot alloca dominating only that
            // branch (two sibling foreaches reusing `$val` then break LLVM).
            if (!isset($this->locals->slots[$n->valueVar])) {
                $vs = $this->ssa->allocReg();
                $this->locals->slots[$n->valueVar] = $vs;
                $out .= $this->localVarSlot($vs);
            }
            if ($n->keyVar !== null && !isset($this->locals->slots[$n->keyVar])) {
                $ks = $this->ssa->allocReg();
                $this->locals->slots[$n->keyVar] = $ks;
                $out .= $this->localVarSlot($ks);
            }
            // The OBJECT path also holds the iterator in a synthetic local, and
            // that slot needs hoisting for the very same reason — more sharply,
            // in fact: inside a generator the resume switch jumps back into the
            // loop from `entry`, bypassing whatever branch the foreach sits in,
            // so an alloca left there dominates none of the loop's own blocks.
            // Named HERE so emission and preallocation cannot drift apart.
            // Unconditionally, NOT gated on iterClass: InferTypes and the
            // emitter reach the object path through two different predicates
            // and can disagree, so a foreach can take it with iterClass still
            // ''. An unused 8-byte slot costs nothing — LLVM drops it — while a
            // missed hoist is an invalid-IR build failure.
            // OwnershipFlow names the ones it owns ({@see Foreach_::$ownDropIter}).
            if ($n->iterName === '') {
                $n->iterName = '@it.' . (string)$this->iterCounter;
                $this->iterCounter = $this->iterCounter + 1;
            }
            if (!isset($this->locals->slots[$n->iterName])) {
                $is = $this->ssa->allocReg();
                $this->locals->slots[$n->iterName] = $is;
                $out .= $this->localSlotAlloca($is);
            }
            return $out . $this->preallocateLocals($n->body);
        }
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_MOD || $k === Node::KIND_CMP
            || $k === Node::KIND_SPACESHIP) {
            return $this->preallocateLocals($this->binLeft($n))
                 . $this->preallocateLocals($this->binRight($n));
        }
        if ($k === Node::KIND_NEG) { return $this->preallocateLocals($n->operand); }
        if ($k === Node::KIND_NOT) { return $this->preallocateLocals($n->operand); }
        if ($k === Node::KIND_BITOP) {
            return $this->preallocateLocals($n->left) . $this->preallocateLocals($n->right);
        }
        if ($k === Node::KIND_BITNOT) { return $this->preallocateLocals($n->operand); }
        if ($k === Node::KIND_CONCAT) {
            return $this->preallocateLocals($n->left) . $this->preallocateLocals($n->right);
        }
        if ($k === Node::KIND_CAST) {
            return $this->preallocateLocals($n->operand);
        }
        if ($k === Node::KIND_NULLCOALESCE) {
            return $this->preallocateLocals($n->left) . $this->preallocateLocals($n->right);
        }
        if ($k === Node::KIND_INVOKE) {
            $out = $this->preallocateLocals($n->callee);
            foreach ($n->args as $a) { $out .= $this->preallocateLocals($a); }
            return $out;
        }
        if ($k === Node::KIND_TERNARY) {
            $out = $this->preallocateLocals($n->cond);
            if ($n->then !== null) { $out .= $this->preallocateLocals($n->then); }
            return $out . $this->preallocateLocals($n->else_);
        }
        if ($k === Node::KIND_SWITCH) {
            $out = $this->preallocateLocals($n->subject);
            foreach ($n->arms as $arm) {
                if ($arm->value !== null) { $out .= $this->preallocateLocals($arm->value); }
                foreach ($arm->body as $s) { $out .= $this->preallocateLocals($s); }
            }
            return $out;
        }
        if ($k === Node::KIND_MATCH) {
            $out = $this->preallocateLocals($n->subject);
            foreach ($n->arms as $arm) {
                $conds = $arm->conds;
                if ($conds !== null) {
                    foreach ($conds as $c) { $out .= $this->preallocateLocals($c); }
                }
                $out .= $this->preallocateLocals($arm->body);
            }
            return $out;
        }
        if ($k === Node::KIND_ECHO) {
            $out = '';
            foreach ($n->exprs as $e) { $out .= $this->preallocateLocals($e); }
            return $out;
        }
        if ($k === Node::KIND_RETURN) {
            $v = $n->value;
            return $v === null ? '' : $this->preallocateLocals($v);
        }
        if ($k === Node::KIND_CALL) {
            $out = '';
            foreach ($n->args as $a) { $out .= $this->preallocateLocals($a); }
            return $out;
        }
        if ($k === Node::KIND_ARRAY_LIT) {
            $out = '';
            foreach ($n->elements as $el) {
                if ($el->key !== null) { $out .= $this->preallocateLocals($el->key); }
                $out .= $this->preallocateLocals($el->value);
            }
            return $out;
        }
        if ($k === Node::KIND_ARRAY_ACCESS) {
            return $this->preallocateLocals($n->array) . $this->preallocateLocals($n->index);
        }
        if ($k === Node::KIND_STORE_ELEMENT) {
            return $this->preallocateLocals($n->array)
                 . $this->preallocateLocals($n->index)
                 . $this->preallocateLocals($n->value);
        }
        if ($k === Node::KIND_NEW_OBJ) {
            $out = '';
            foreach ($n->args as $a) { $out .= $this->preallocateLocals($a); }
            return $out;
        }
        if ($k === Node::KIND_CLONE) {
            $out = $this->preallocateLocals($n->object);
            foreach ($n->withProps as $pair) { $out .= $this->preallocateLocals($pair->value); }
            return $out;
        }
        if ($k === Node::KIND_PROPERTY_ACCESS) {
            return $this->preallocateLocals($n->object);
        }
        if ($k === Node::KIND_STORE_PROPERTY) {
            return $this->preallocateLocals($n->object) . $this->preallocateLocals($n->value);
        }
        if ($k === Node::KIND_METHOD_CALL) {
            $out = $this->preallocateLocals($n->object);
            foreach ($n->args as $a) { $out .= $this->preallocateLocals($a); }
            return $out;
        }
        // A static call's args can hold an assignment (`Helper::x($f = $o->m())`) —
        // recurse so a local FIRST bound inside a static-call arg gets its entry
        // slot (without this its StoreLocal emits `store …, ptr ` with no slot).
        if ($k === Node::KIND_STATIC_CALL) {
            $out = '';
            foreach ($n->args as $a) { $out .= $this->preallocateLocals($a); }
            return $out;
        }
        // `$r = &$a[$k]` binds `$r` like an assignment does: its slot belongs to
        // the frame from entry. Without one the prologue skipped `$r` — no element
        // box co-owned by the frame ({@see emitElemRefBoxSlots}), no heap box for
        // a by-ref capture — so the binding fell back to the element's ADDRESS
        // inside the buffer, and a closure capturing `&$r` kept that address past
        // the array's death and read freed memory.
        if ($k === Node::KIND_REF_ADDR) {
            return $this->preallocateRefAddr($n);
        }
        // A boxed alias pair needs both slots to box ({@see LocalSlots::aliasBoxNames}):
        // `$p = &$x` vivifies `$x`, and `$p` may have no store of its own.
        if ($k === Node::KIND_REF_ALIAS) {
            return $this->preallocateRefAlias($n);
        }
        // Every kind NOT special-cased above recurses over its children
        // generically, so the walk is exhaustive by construction. It was a
        // hand-written list of kinds, and a kind missing from it is not a missed
        // optimisation — it is INVALID IR: the local's StoreLocal emits
        // `store …, ptr ` with an empty operand and clang rejects the module
        // with `expected instruction opcode`, pointing at the NEXT line. The
        // static-call arm right above was one such patch; `isset($v[$param =
        // trim($t[0])])` in symfony/polyfill-intl-messageformatter was the next,
        // and enumerating kinds one bug at a time has no end.
        //
        // Safe against the one case that would be wrong: Walk::children of a
        // CLOSURE yields its CAPTURES, never its body, so a StoreLocal belonging
        // to a nested frame can never take a slot in this one.
        $out = '';
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            $out .= $this->preallocateLocals($c);
        }
        return $out;
    }

    /**
     * Is this global-backed slot the `$GLOBALS['x']` VIEW of a top-level variable?
     *
     * Three different things live in `globalBacked`: a superglobal, a STATIC
     * local, and a top-level variable that `$GLOBALS` also names. Only the last
     * one has a second reader that decodes the slot as a cell, so only it may be
     * boxed — boxing a static local instead broke `static $stdout` holding a
     * resource, which is neither a superglobal nor a $GLOBALS name.
     */
    /**
     * Whether a value of type `$t` is boxed into a `$GLOBALS`-viewed slot:
     * every scalar/string/cell ({@see isCellBoxableArg}) plus arrays and
     * tag-trustworthy objects, which {@see boxForViewSlot} boxes flat.
     */
    private function viewSlotBoxes(Type $t): bool
    {
        if ($this->isCellBoxableArg($t)) { return true; }
        // An ERASED word takes the runtime probe (`boxUnknownShallowIr`): a
        // guess, but a raw word under a cell claim is a wrong answer every time.
        if ($t->kind === Type::KIND_UNKNOWN) { return true; }
        if ($t->isArray()) { return true; }
        if ($t->kind !== Type::KIND_OBJ) { return false; }
        $cls = $t->class ?? '';
        if ($cls === '') { return false; }
        if ($this->isClosureClass($cls) || $this->isEnumClass($cls)) { return false; }
        if (isset($this->classes[$cls]) && $this->classes[$cls]->isStruct) { return false; }
        return true;
    }

    /** Box lastValue for a `$GLOBALS`-viewed slot: arrays and objects FLAT by
     *  pointer (the buffer keeps its own element hint), everything else as
     *  {@see boxToCell} does. */
    private function boxForViewSlot(Type $t, Node $src): string
    {
        if ($t->isArray()) {
            $this->rt->needsTagged = true;
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $this->markCellBoxed($r);
            return $this->finishI64($out, $r);
        }
        if ($t->kind === Type::KIND_OBJ) {
            $this->rt->needsTagged = true;
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_object(ptr ' . $this->lastValue . ")\n";
            $this->markCellBoxed($r);
            return $this->finishI64($out, $r);
        }
        return $this->boxToCell($t, $src);
    }

    private function isGlobalsViewName(string $name): bool
    {
        if ($this->isSuperglobalName($name)) { return false; }
        // The names REACHED through `$GLOBALS['x']`, not every `global $x`.
        // A boxed slot has two readers by construction, and that is exactly
        // what a by-ref argument cannot hand over — it passes the slot ADDRESS
        // and the callee writes a raw word into it. Boxing every `global $x`
        // made `global $g; fill($g)` un-addressable, so it rode the by-VALUE
        // path and the callee dereferenced the array pointer as an address.
        foreach ($this->globalsViewNames as $g) {
            if ($g === $name) { return true; }
        }
        return false;
    }

    /**
     * A `$GLOBALS`-viewed global holding its value BOXED, named as a call argument: by reference it is a cell
     * slot, whatever the local's own type. Only inside a call, where the callee's parameter decides the decode.
     */
    private function isBoxedViewArg(Node $a): bool
    {
        return $this->dynCallDepth > 0 && $a instanceof LoadLocal && isset($this->locals->globalBacked[$a->name])
            && !isset($this->locals->refLocals[$a->name]) && $this->isGlobalsViewName($a->name)
            && $this->viewSlotBoxes($a->type);
    }

    private function emitLoadLocal(LoadLocal $n): string
    {
        $ll = $n;
        if ($this->isNumLocal($ll->name)) {
            // an unboxed int|float local read where a cell is wanted (EmitLlvmNum)
            return $this->emitNumBox($ll);
        }
        if (isset($this->locals->globalBacked[$ll->name])) {
            $reg = $this->ssa->allocReg();
            $out = '  ' . $reg . ' = load i64, ptr ' . $this->locals->globalBacked[$ll->name] . "\n";
            // The mirror of the box in emitStoreLocal: the slot is the
            // `$GLOBALS['x']` view's cell, so decode it by THIS local's type.
            if ($this->isGlobalsViewName($ll->name) && $this->viewSlotBoxes($ll->type)) {
                $this->lastValue = $reg;
                $this->lastValueType = 'i64';
                $out .= $this->unboxCellToType($ll->type);
                return $out;
            }
            if ($ll->type->kind === Type::KIND_FLOAT) {
                $regF = $this->ssa->allocReg();
                $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
                $this->lastValue = $regF;
                $this->lastValueType = 'double';
            } else {
                $this->lastValue = $reg;
                $this->lastValueType = 'i64';
                // A global-backed slot (static local, `global $x`) typed cell is
                // a slot read like any other: its stores are the checked sinks.
                if ($ll->type->kind === Type::KIND_CELL) { $this->markCellOpaque($reg); }
            }
            return $out;
        }
        if (!isset($this->locals->slots[$ll->name])) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return '';
        }
        $reg = $this->ssa->allocReg();
        if (isset($this->locals->refLocals[$ll->name])) {
            // By-ref: slot holds the address; deref to the value.
            $addr = $this->ssa->allocReg();
            $out = '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$ll->name] . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
            if ($this->isClosureValueType($ll->type)) {
                // A box holds the env as an object cell (see the store): the closure ABI
                // wants it raw. The mask leaves a raw env (a slot that is no box) as it is.
                $cw = $this->ssa->allocReg();
                $out .= '  ' . $cw . ' = load i64, ptr ' . $p . "\n";
                $out .= '  ' . $reg . ' = and i64 ' . $cw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            } else {
                $out .= '  ' . $reg . ' = load i64, ptr ' . $p . "\n";
            }
        } else {
            $out = '  ' . $reg . ' = load i64, ptr ' . $this->locals->slots[$ll->name] . "\n";
        }
        // Slots are uniform i64. Bitcast back to double when the
        // inferred type for this local says it carries a float —
        // gives downstream `fadd` / `fdiv` a usable operand.
        if ($ll->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        } else {
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            // An obj-typed load whose value flow-narrowed from a cell/`mixed`
            // (param, foreach value, or a cell-returning call's result) still
            // carries the NaN tag in its slot — strip it so `->prop` / dispatch
            // gets a clean ptr. The mask is IDENTITY on a real heap pointer
            // (< 2^48), so it's a safe no-op for a genuine object local too.
            if ($ll->type->kind === Type::KIND_OBJ) {
                $masked = $this->ssa->allocReg();
                $out .= '  ' . $masked . ' = and i64 ' . $reg . ", 281474976710655\n";
                $this->lastValue = $masked;
                // An ENUM-typed load travels as the case ORDINAL. A slot that
                // flow-narrowed from a cell (`$m instanceof Suit`) holds the
                // boxed case SINGLETON instead, and its masked address read as
                // an ordinal indexed the name table out of bounds (SIGBUS on
                // `$m->name`). A tagged word is the singleton: take its
                // ordinal ({@see emitEnumCellSingletons}: data+16). A genuine
                // enum local is a small int and passes through.
                if ($ll->type->class !== null && isset($this->enums[$ll->type->class])) {
                    $isBox = $this->ssa->allocReg();
                    $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $reg . ', '
                          . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n";
                    $sp = $this->ssa->allocReg();
                    $out .= '  ' . $sp . ' = inttoptr i64 ' . $masked . " to ptr\n";
                    $op = $this->ssa->allocReg();
                    $out .= '  ' . $op . ' = getelementptr i8, ptr ' . $sp . ", i64 16\n";
                    $safe = $this->ssa->allocReg();
                    $out .= '  ' . $safe . ' = select i1 ' . $isBox . ', ptr ' . $op . ", ptr @__mir_zero_word\n";
                    $ord = $this->ssa->allocReg();
                    $out .= '  ' . $ord . ' = load i64, ptr ' . $safe . "\n";
                    $sel = $this->ssa->allocReg();
                    $out .= '  ' . $sel . ' = select i1 ' . $isBox . ', i64 ' . $ord . ', i64 ' . $reg . "\n";
                    $this->lastValue = $sel;
                }
            }
        }
        if ($ll->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
            if ($this->cellAssert) {
                $out .= $this->emitCellAssert($this->lastValue, $ll->type->kind, '$' . $ll->name, $ll->type->toString());
            }
        }
        return $out;
    }


    /**
     * Retain what an ELEMENT READ hands a local, so the local's own release
     * has something to give back. Paired with the ownership verdict in
     * {@see \Compile\Mir\Passes\InsertMemoryOps::isOwnedObj} — both halves
     * ride {@see \Compile\Debug::$rcElemReadOwns}, and shipping one alone is
     * a leak or a double free.
     */
    private function elemReadCoOwn(Node $v, ?Type $slotType = null, string $dest = ''): string
    {
        if (!\Compile\Debug::$rcElemReadOwns) { return ''; }
        // Through a pass-through `(string)`: the release half follows the cast
        // to its operand ({@see InsertMemoryOps::isOwnedObj}), so
        // `$l = (string)$this->m['k'];` must retain as the bare read does.
        $v = \Compile\Mir\AliasOwn::peel($v);
        if ($v->kind !== Node::KIND_ARRAY_ACCESS) { return ''; }
        // THE PASS DECIDES: a plain local the plan does not own releases
        // nothing, so a retain here is one nobody gives back — php-cs-fixer's
        // UseTransformer rebinds its `Token $token` PARAM from `$tokens[++$i]`
        // (a cell into an object slot, which the plan refuses) and kept every
        // token of every file. A global-backed or reference slot owns what it
        // is handed by its own contract and keeps the retain.
        if ($dest !== '' && !isset($this->frame->ownLocals[$dest])
            && !isset($this->locals->globalBacked[$dest])
            && !isset($this->locals->refLocals[$dest])) { return ''; }
        // A real `offsetGet` call hands the reader its own +1: no retain on top.
        if ($v instanceof \Compile\Mir\ArrayAccess_
            && \Compile\Mir\Ownership::userOffsetGetBase($v->array->type, $this->classes)) { return ''; }
        if (InsertMemoryOps::cellElemReadCoOwns($v)) {
            $sv = $this->lastValue;
            $st = $this->lastValueType;
            $out = $this->coerceToI64();
            $this->rt->needsRc = true;
            $this->rt->needsStrRc = true;
            $out .= $this->eidxBorrowArmIr($v);
            $out .= '  call void @__mir_cell_retain(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $sv;
            $this->lastValueType = $st;
            return $out;
        }
        // The SAME predicate the pass half decides on — one condition, two halves.
        if (!InsertMemoryOps::elemReadCoOwns($v->type, $this->enums, $this->classes)) { return ''; }
        $sv = $this->lastValue;
        $st = $this->lastValueType;
        $out = $this->coerceToI64();
        // ⚠ DEPTH FOLLOWS THE DESTINATION, never the value — the rule
        // {@see EmitLlvmMemory::rcRetainByType} states for the property case.
        // The release this pairs with reads the SLOT's type, so a retain taken
        // at the value's depth frees element refs it never took.
        $out .= $this->rcRetainByType($v, $this->lastValue, $slotType);
        $this->lastValue = $sv;
        $this->lastValueType = $st;
        return $out;
    }

    /**
     * Sets lastValue to the word an erased-base element read must retain: the result when
     * `__mir_eidx_*` took its ARRAY arm (a borrow of the slot), 0 — which
     * `__mir_cell_retain` ignores — when it took the object arm (offsetGet's
     * return is already the reader's) or the string arm (an immortal char).
     * The arm is the subject's tag, tested exactly as the body tests it.
     */
    private function eidxBorrowArmIr(Node $v): string
    {
        $res = $this->lastValue;
        if (!($v instanceof ArrayAccess_) || $v->array->type->kind !== Type::KIND_CELL) { return ''; }
        if ($this->eidxLastResult !== $res) { return ''; }
        $out = '';
        $cv = $this->eidxLastSubject;
        $box = $this->ssa->allocReg();
        $out .= '  ' . $box . ' = icmp ugt i64 ' . $cv . ", -4503599627370496\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $cv . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $sh . ", 15\n";
        $other = 'false';
        /** @var int[] $tags */
        $tags = [];
        if ($this->eidxLastObjArm) { $tags[] = 8; }
        if ($this->eidxLastStrArm) { $tags[] = 4; }
        foreach ($tags as $tag) {
            $is = $this->ssa->allocReg();
            $out .= '  ' . $is . ' = icmp eq i64 ' . $nib . ', ' . $tag . "\n";
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $other . ', ' . $is . "\n";
            $other = $or;
        }
        if ($other === 'false') { return ''; }
        $skip = $this->ssa->allocReg();
        $out .= '  ' . $skip . ' = and i1 ' . $box . ', ' . $other . "\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = select i1 ' . $skip . ', i64 0, i64 ' . $res . "\n";
        $this->lastValue = $w;
        return $out;
    }

    /**
     * The {@see OwnershipFlow} op on a store's OLD value: `drop` releases what
     * the slot holds (the new value is already computed, not yet stored);
     * `own_retain` takes the +1 a self-append consumes.
     */
    private function ownOldIr(StoreLocal $sl): string
    {
        $mo = $sl->ownOld;
        if ($mo === null) { return ''; }
        $slot = $this->ownOpSlot($mo);
        if ($slot === '') { return ''; }
        if ($mo->op === 'own_retain') { return $this->ownRetainSlot($slot, $mo); }
        return $this->ownDropIr($slot, $mo);
    }

    /** The +1 a borrowed store owes on the value it just stored: a name the
     *  flow forces to own, or an array alias of another local. */
    private function ownNewIr(StoreLocal $sl): string
    {
        $mo = $sl->ownNew;
        if ($mo === null) { return ''; }
        $slot = $this->ownOpSlot($mo);
        return $slot === '' ? '' : $this->ownRetainSlot($slot, $mo);
    }

    private function emitStoreLocal(StoreLocal $n): string
    {
        $sl = $n;
        if ($this->isNumLocal($sl->name)) {
            return $this->numStoreLocal($sl);
        }
        // Amortized `.=`: `$s = $s . rhs` on a plain (non-ref, non-global,
        // non-arena) heap string local → in-place append instead of a fresh
        // O(n²) concat. The helper owns the old value's lifetime, so this
        // path deliberately skips the standard release-before-overwrite.
        $sv = $sl->value;
        // `$x = $x` on one CELL slot moves nothing. The join after an
        // `instanceof` narrowing reconciles its local this way, and the alias
        // path below COPIES an array payload (own_alias) and drops the original
        // — a whole-array clone on every call of php-cs-fixer's Token::equals.
        // Only where OwnershipFlow manages the name ({@see StoreLocal::$ownRelabel}):
        // it keeps the name's state across the relabel. An untracked local's
        // alias store is what kept an aliased string alive (Normalizer::recompose).
        if ($sl->ownRelabel
            && isset($this->locals->slots[$sl->name])
            && !isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$sl->name])
            && !isset($this->frame->mixedFlagSlots[$sl->name])) {
            $r = $this->ssa->allocReg();
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            $this->markCellOpaque($r);
            return '  ' . $r . ' = load i64, ptr ' . $this->locals->slots[$sl->name] . "\n";
        }
        // NB: no ARENA gate here — a `$s = $s . …` accumulator ESCAPES across a
        // loop back-edge, so even if InferAllocKind confined the concat, it must
        // become a heap str_append: str_append converts the (immortal-rc) arena
        // buffer to a heap copy on the first append, then mutates in place. That
        // also lets the per-iteration arena reset free the small operand temps,
        // so an arena-confined self-concat no longer grows the arena unbounded.
        if ($sv->kind === Node::KIND_CONCAT
            && $sv->type->kind === Type::KIND_STRING
            && (!isset($this->locals->refLocals[$sl->name]) || $this->isPlainStrRefParam($sl->name))
            && !isset($this->locals->globalBacked[$sl->name])
            && isset($this->locals->slots[$sl->name])) {
            // Flatten `$s = $s . a . b . …` (left-nested, so the outer concat's
            // left is a nested concat, NOT `$s`) to its leaves; if the first leaf
            // is `$s`, rebuild the suffix `a.b.…` as ONE right-hand concat and
            // reuse emitSelfAppend (str_append of a prebuilt rhs). Without this a
            // multi-way self-concat missed the append fast path AND leaked: the
            // general StoreLocal release-before-overwrite drops only owned obj/vec
            // locals, never a string, so the old accumulator was never freed
            // (O(n²) memory + time — json/sprintf builders).
            $ops = [];
            $this->flattenConcat($sv, $ops);
            $ops = $this->mergeAdjacentStrConsts($ops);
            if (\count($ops) >= 2) {
                $op0 = $ops[0];
                if ($op0->kind === Node::KIND_LOAD_LOCAL
                    && $op0->type->kind === Type::KIND_STRING
                    && $op0->name === $sl->name) {
                    $rest = $ops[1];
                    $k = \count($ops);
                    for ($j = 2; $j < $k; $j = $j + 1) {
                        $rest = new \Compile\Mir\Concat($rest, $ops[$j]);
                    }
                    return $this->ownOldIr($sl)
                        . $this->emitSelfAppend($sl, new \Compile\Mir\Concat($op0, $rest));
                }
            }
        }
        // Flow-sensitive cell-merge box-back (`$x = box($x)` planted by
        // InferTypes::planMergeShadow at an if/else merge): a store NODE typed
        // cell whose VALUE is concrete. That combo is otherwise impossible
        // (inferStoreLocal always types a store = its value type), so it is a
        // precise signal — box the concrete value into the slot, making it a
        // self-describing cell past the merge. No effect on any genuine cell
        // store (those have a cell value → fall through to the raw path).
        // A GLOBAL-BACKED slot takes it too: a `static $x;` seeded cell
        // ({@see InferScans::scanStaticLocalTypes}) is pinned exactly like a
        // ref-taken local, so its stores arrive as this combo and must box
        // into the module cell — under the module cell's OWN contract
        // ({@see globalCellOwnIr}): the payload is co-owned before the box
        // (a borrowed string / object / cell-array; a fresh producer's +1
        // transfers, a scalar boxes by value) and the predecessor is released
        // at the decl's `cell` flavor. Without the pair the cell held a
        // BORROW past its owner's frame: `static $c; $c = $h->name;` read
        // garbage on the next call once `$h` died.
        $cellDest = $this->locals->globalBacked[$sl->name] ?? $this->locals->slots[$sl->name] ?? '';
        // A REFERENCE BOX is a cell slot too when this frame reads it as one: a
        // plain local boxed for `use (&$x)` / `=&`, or a closure's by-ref
        // capture ({@see LocalSlots::$captureRefs}). Both ends of a by-ref
        // capture whose frames disagree are pinned cell
        // ({@see InferScans::scanByRefCaptureWiden}), and the raw store below
        // wrote `$e = null` as 0 and `$e = new X` as a bare pointer into a word
        // every reader decodes by tag — `var_dump($e)` printed float(0). A
        // declared by-ref PARAMETER keeps its own arms: its storage is the
        // caller's, in the caller's representation.
        $refBox = isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$sl->name])
            && (!isset($this->locals->refParamTypes[$sl->name])
                || isset($this->locals->captureRefs[$sl->name]));
        if ($sl->type->kind === Type::KIND_CELL
            && $sl->value->type->kind !== Type::KIND_CELL
            && (!isset($this->locals->refLocals[$sl->name]) || $refBox)
            && $cellDest !== '') {
            $out = $this->emitNode($sl->value);
            $coOwn = $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            $out .= $coOwn;
            $ownsCell = isset($this->locals->globalBacked[$sl->name])
                && !$this->isGlobalsViewName($sl->name);
            // A property / static-property read co-owns what the slot boxes,
            // exactly as the plain store below retains it: the property may be
            // overwritten — and its old value released — while the local lives.
            $pv = $sl->value;
            $propRead = ($pv->kind === Node::KIND_PROPERTY_ACCESS || $pv->kind === Node::KIND_STATIC_PROP)
                && $this->own->classifyStored($pv) > 0;
            if (($ownsCell || $propRead) && $coOwn === '') {
                $out .= $this->retainCellPayload($sl->value);
            }
            // An owned plain local that is NOT boxing its own value in place
            // (`$x = box($x)` moves the one reference) is an ordinary rebind:
            // an alias co-owns what it boxes, and the predecessor is released —
            // the pair {@see InsertMemoryOps::isOwnedObj} planned for this name.
            // Without it a loop-promoted `$x = str_repeat(…) . $i` dropped every
            // previous string on the floor.
            $v0 = $sl->value;
            $selfBox = $v0->kind === Node::KIND_LOAD_LOCAL && $v0->name === $sl->name;
            $rebind = ($sl->boxBack & StoreLocal::BOX_REBIND) !== 0 && !$refBox
                && !isset($this->locals->globalBacked[$sl->name]);
            // The enclosing frame's own slot of a by-ref captured name IS the
            // box the closure writes through ({@see ownedBoxOverwriteIr} covers
            // only a heap box): it holds a cell it owns, so a rebind gives the
            // predecessor back, as the closure side does.
            $capRebind = !$selfBox && !$refBox && !$rebind
                && !isset($this->locals->globalBacked[$sl->name])
                && isset($this->locals->byRefCaptured[$sl->name])
                && !isset($this->locals->ownedBoxes[$sl->name])
                && !isset($this->locals->refLocals[$sl->name]);
            if (($rebind || $capRebind || ($refBox && !$selfBox)) && $coOwn === '' && ($sl->boxBack & StoreLocal::BOX_COOWNS) !== 0) {
                $out .= $this->coerceToI64();
                $rawV = $this->lastValue;
                $out .= $this->rcRetainByType($v0, $rawV, null, 3);
                $this->lastValue = $rawV;
                $this->lastValueType = 'i64';
            }
            // A slot boxing its own OWNED raw array ({@see OwnershipFlow}'s
            // SELF_MOVE drop): a string or object keeps its pointer under the
            // tag, but an array may be REBUILT as a fresh cell array that
            // co-owns every element — then the raw predecessor is this slot's
            // reference to give back. A shallow box keeps the pointer: moved.
            $selfDrop = ($sl->boxBack & StoreLocal::BOX_SELF_DROP) !== 0 && !$refBox
                && !isset($this->locals->globalBacked[$sl->name])
                && $this->ownOpSlot($sl->ownOld) !== '';
            $oldRaw = '';
            if ($selfDrop) {
                $out .= $this->coerceToI64();
                $oldRaw = $this->lastValue;
            }
            // Boxing its own raw value MOVES it: a flat box keeps the pointer
            // and the slot's count ({@see EmitLlvmBuiltins::boxArrayShallow}) —
            // the SELF_MOVE {@see OwnershipFlow} plans for every plain slot, mixed
            // or not. A module cell keeps its retain: its predecessor release
            // ({@see globalCellOwnIr}) gives the same count back.
            $this->boxSelfMove = $selfBox && !isset($this->locals->globalBacked[$sl->name]);
            $out .= $this->boxToCell($sl->value->type, $sl->value);
            $this->boxSelfMove = false;
            $boxed = $this->lastValue;
            if ($ownsCell) {
                $out .= $this->globalCellOwnIr($sl, $boxed, true);
            }
            if ($selfDrop) {
                $fl = $this->rcReleaseFlavor($sl->ownOld);
                if (\str_starts_with($fl, 'mix')) { $fl = $this->mixedRawFlavorOf($sl->name, $v0->type); }
                $pay = $this->ssa->allocReg();
                $moved = $this->ssa->allocReg();
                $gone = $this->ssa->allocReg();
                $out .= '  ' . $pay . ' = and i64 ' . $boxed . ', '
                    . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $out .= '  ' . $moved . ' = icmp eq i64 ' . $pay . ', ' . $oldRaw . "\n";
                $out .= '  ' . $gone . ' = select i1 ' . $moved . ', i64 0, i64 ' . $oldRaw . "\n";
                $out .= $this->rcReleaseReg($gone, $fl);
            }
            if (!$selfBox && !isset($this->locals->globalBacked[$sl->name])) { $out .= $this->ownOldIr($sl); }
            if ($capRebind) {
                $out .= $this->rcReleaseSlot($cellDest, 'cell');
            }
            if ($refBox) {
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = load i64, ptr ' . $cellDest . "\n";
                $p = $this->ssa->allocReg();
                $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
                if (isset($this->locals->captureRefs[$sl->name])) {
                    // The closure side of a by-ref capture: the box holds a cell
                    // the pair owns; the overwritten value is released here (the
                    // new one is already co-owned above).
                    $oldC = $this->ssa->allocReg();
                    $out .= '  ' . $oldC . ' = load i64, ptr ' . $p . "\n";
                    $out .= $selfBox ? $this->releaseUnlessMovedIr($oldC, $boxed, 'cell') : $this->rcReleaseReg($oldC, 'cell');
                } else {
                    $out .= $this->ownedBoxOverwriteIr($sl->name, $addr, $selfBox ? $sl->value : null, $boxed);
                }
                $out .= '  store i64 ' . $boxed . ', ptr ' . $p . "\n";
                $this->lastValue = $boxed;
                $this->lastValueType = 'i64';
                return $out;
            }
            $out .= '  store i64 ' . $boxed . ', ptr ' . $cellDest . "\n";
            if (!isset($this->locals->globalBacked[$sl->name])) { $out .= $this->ownNewIr($sl); }
            $this->lastValue = $boxed;
            $this->lastValueType = 'i64';
            return $out;
        }
        // The MIRROR of the box-back above: a store NODE typed a concrete SCALAR
        // whose VALUE is a cell. Same impossible-by-default combo, so the same
        // precise signal — planted by InferNodes::inferStoreLocal for a slot a
        // by-ref callee owns the representation of (`int &$pos`). Unbox into the
        // slot, or the callee writes a raw word where the reader expects a tag.
        if ($this->isCellScalarParam($sl->type)
            && $sl->value->type->kind === Type::KIND_CELL
            && !isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$sl->name])
            && isset($this->locals->slots[$sl->name])) {
            $out = $this->emitNode($sl->value);
        $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            $out .= $this->unboxCellToType($sl->type);
            // A float unboxes to a `double`; the slot is an i64, so put the bits
            // back the way the float-slot plant below does.
            if ($this->lastValueType === 'double') {
                $bits = $this->ssa->allocReg();
                $out .= '  ' . $bits . ' = bitcast double ' . $this->lastValue . " to i64\n";
                $this->lastValue = $bits;
                $this->lastValueType = 'i64';
            }
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
            $out .= $this->ownOldIr($sl);
            $out .= '  store i64 ' . $raw . ', ptr ' . $this->locals->slots[$sl->name] . "\n";
            $this->lastValue = $raw;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Float-slot local storing an int/bool value (`$s = 0` init before a
        // float accumulator): convert numerically (sitofp), then bit-store into
        // the i64 slot — else the integer bits land in a slot read as a double.
        // The (float store node, int value) combo is planted by InferTypes'
        // float-slot analysis; a genuine float store has a float value and falls
        // through to the raw path.
        if ($sl->type->kind === Type::KIND_FLOAT
            && ($sl->value->type->kind === Type::KIND_INT || $sl->value->type->kind === Type::KIND_BOOL)
            && !isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$sl->name])
            && isset($this->locals->slots[$sl->name])) {
            $out = $this->emitNodeFloatSink($sl->value);
        $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            if ($this->lastValueType === 'double') {
                $d = $this->lastValue;
            } else {
                $out .= $this->coerceToI64();
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = sitofp i64 ' . $this->lastValue . " to double\n";
            }
            $bits = $this->ssa->allocReg();
            $out .= '  ' . $bits . ' = bitcast double ' . $d . " to i64\n";
            $out .= '  store i64 ' . $bits . ', ptr ' . $this->locals->slots[$sl->name] . "\n";
            $this->lastValue = $bits;
            $this->lastValueType = 'i64';
            return $out;
        }
        // De-cellify: a cell-element array value bound to a CONCRETE-element
        // array slot. The store NODE carries the declared concrete array type
        // (planted by InferTypes::inferStoreLocal for a typed array param/@var);
        // rebuild the value with each element UNBOXED to the slot's repr so a
        // later typed read gets a raw value (uasort's `$arr = $new` writeback
        // restoring the byref param's assoc[string,int] representation). Mirrors
        // the box-back / float-slot plants above.
        if ($this->needsDeCellify($sl->type, $sl->value->type)
            && isset($this->locals->slots[$sl->name])) {
            $out = $this->emitNode($sl->value);
        $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            $out .= $this->coerceToPtr();
            $deSrc = $this->lastValue;
            // The rebuild always CO-OWNS each element, and an owned temp is then
            // given back whole by its own flavor (`$t = array_values(…)` into a
            // typed slot). An owned temp is a +1, not a sole owner: a co-owned
            // property read, or a ternary arm over one, shares its buffer with
            // the property, so moving the elements out and dropping a bare
            // buffer left the property's elements counted once for two arrays
            // ({@see decellifyFromTemp}).
            $deFlavor = $this->cellifySourceFlavor($sl->value);
            $out .= $this->emitCellArrayToTyped($sl->type, true);
            $dv = $this->lastValue;
            $out .= $this->decellifyFromTemp($deSrc, $deFlavor);
            if (isset($this->locals->globalBacked[$sl->name])) {
                // The rebuild is a fresh +1 the cell takes outright; only the
                // predecessor is owed ({@see globalCellOwnIr}).
                $out .= $this->globalCellOwnIr($sl, $dv, true);
                $out .= '  store i64 ' . $dv . ', ptr ' . $this->locals->globalBacked[$sl->name] . "\n";
            } elseif (isset($this->locals->refLocals[$sl->name])) {
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$sl->name] . "\n";
                $p = $this->ssa->allocReg();
                $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
                $out .= $this->ownedBoxOverwriteIr($sl->name, $addr);
                $out .= $this->refParamOverwriteIr($sl->name, $p, $dv);
                $out .= '  store i64 ' . $dv . ', ptr ' . $p . "\n";
            } else {
                $out .= $this->ownOldIr($sl);
                $out .= '  store i64 ' . $dv . ', ptr ' . $this->locals->slots[$sl->name] . "\n";
            }
            $this->lastValue = $dv;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Forward-cellify into a frame slot ({@see needsForwardCellify}): the
        // slot's buffer holds cells, so the value is rebuilt with each element
        // boxed, ownership as on the by-ref out path below — the rebuild
        // co-owns every element, an owned source dies with the walk. Stored as
        // a fresh +1: only the predecessor is owed.
        if ($this->needsForwardCellify($sl->type, $sl->value->type)
            && isset($this->locals->slots[$sl->name])
            && !isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$sl->name])) {
            $out = $this->emitNode($sl->value);
            $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            $srcFlavor = $this->cellifySourceFlavor($sl->value);
            $this->cellifyMove = $this->litOwnsArrayElems($sl->value, $srcFlavor);
            $out .= $this->emitCellifyArrayRaw($sl->value->type->element, $srcFlavor);
            $out .= $this->coerceToI64();
            $dv = $this->lastValue;
            $out .= $this->ownOldIr($sl);
            $out .= '  store i64 ' . $dv . ', ptr ' . $this->locals->slots[$sl->name] . "\n";
            $this->lastValue = $dv;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Forward-cellify a concrete OBJECT-element array written through a BY-REF
        // out-param. The element type is ERASED across the `.sig` (a bare `array &`
        // param encodes no element repr — {@see \Manticore\Sig::encodeType}), so
        // the CALLER reads the slot as an unknown-element array and needs
        // self-describing CELL elements: a raw object pointer reads back as a
        // NaN-double (`instanceof` false, `gettype` "double" — socket_create_pair's
        // `$pair`). Box each element, mirroring the RETURN path's needsCellify /
        // {@see emitCellifyArrayRaw}. Scalar by-ref arrays (`sort(array &$a)` of
        // ints) are deliberately untouched — their elements round-trip raw and the
        // caller reads them raw.
        // A by-ref param the USER declared nullable-scalar (`?int &$n`) is a
        // CELL: the caller's slot is a cell and its address crosses unchanged
        // (`byRefNeedsCellUnbox` deliberately does not divert a cell param), so
        // the callee's write has to be self-describing or `var_dump($n)` reads
        // 42 as `float(2.08E-322)`.
        //
        // A CLOSURE's cell by-ref parameter too: every invoke hands it a CELL
        // slot — a cell lvalue's own address, or a scratch cell the caller
        // boxed a concrete lvalue into and decodes back after the call
        // ({@see EmitLlvmCalls::emitClosureStructInvoke},
        // {@see EmitLlvmCalls::emitDynByRefArg}). Writing raw here turned
        // `function (&$x) { $x = "s"; }` into a string pointer read as a double.
        if (isset($this->locals->refLocals[$sl->name])
            && isset($this->locals->slots[$sl->name])
            && ($this->locals->refParamTypes[$sl->name] ?? null) !== null
            && $this->locals->refParamTypes[$sl->name]->kind === Type::KIND_CELL
            && $sl->value->type->kind !== Type::KIND_CELL
            && $this->viewSlotBoxes($sl->value->type)) {
            $out = $this->emitNode($sl->value);
            $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            // An array goes in FLAT and an object by pointer, as into every other
            // cell slot ({@see boxForViewSlot}): the caller's cell reads the
            // elements through the buffer's hint. `$v = [$v]` through `mixed &$v`
            // handed the caller a bare pointer under a cell claim. The slot
            // co-owns a borrowed buffer/object exactly as a static slot does
            // (a fresh temp transfers, a borrow is retained).
            $vk0 = $sl->value->type->kind;
            if ($sl->value->type->isArray() || $vk0 === Type::KIND_OBJ || $vk0 === Type::KIND_STRING) {
                $out .= $this->coerceToI64();
                $rawV = $this->lastValue;
                $out .= $this->rcRetainByType($sl->value, $rawV, null, 3);
                $this->lastValue = $rawV;
                $this->lastValueType = 'i64';
            }
            $out .= $this->boxForViewSlot($sl->value->type, $sl->value);
            $dv = $this->lastValue;
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$sl->name] . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $out .= $this->ownedBoxOverwriteIr($sl->name, $addr);
            $out .= $this->refParamOverwriteIr($sl->name, $p, $dv);
            $out .= '  store i64 ' . $dv . ', ptr ' . $p . "\n";
            $this->lastValue = $dv;
            $this->lastValueType = 'i64';
            return $out;
        }
        if (isset($this->locals->refLocals[$sl->name])
            && isset($this->locals->slots[$sl->name])
            && ($this->needsRefOutCellify($sl->value->type)
                || $this->refStoreNeedsCellify($sl->name, $sl->value->type))) {
            $out = $this->emitNode($sl->value);
        $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
            // The rebuild co-owns every element, so an OWNED source dies with
            // the walk, as on the return path: `$out = [new Tok($n)]` through
            // `?array &$out` kept the literal and one count on each object.
            $srcFlavor = $this->cellifySourceFlavor($sl->value);
            $this->cellifyMove = $this->litOwnsArrayElems($sl->value, $srcFlavor);
            $out .= $this->emitCellifyArrayRaw($sl->value->type->element, $srcFlavor);
            $out .= $this->coerceToI64();
            $dv = $this->lastValue;
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$sl->name] . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $out .= $this->ownedBoxOverwriteIr($sl->name, $addr, $sl->value, $dv);
            $out .= $this->refParamOverwriteIr($sl->name, $p, $dv);
            $out .= '  store i64 ' . $dv . ', ptr ' . $p . "\n";
            $this->lastValue = $dv;
            $this->lastValueType = 'i64';
            return $out;
        }
        $this->arena->vecAllocated = false;
        $out = $this->emitNode($sl->value);
        $out .= $this->elemReadCoOwn($sl->value, $sl->type, $sl->name);
        // The value just emitted an arena vec → this local owns it, so
        // its `$x[] =` appends must realloc through the arena.
        if ($this->arena->vecAllocated) {
            $this->arena->vecLocals[$sl->name] = true;
        }
        // PHP arrays are values: `$b = $a` (vec OR assoc) needs an independent
        // copy when either side is later mutated, else a store into one would
        // clobber the other's shared buffer. Read-only aliases share safely
        // (`mutatedVecLocals` only records mutated locals). Objects are by-handle
        // (never copied); strings immutable. __mir_array_copy is mode-agnostic.
        $v = $sl->value;
        // The predicate is {@see \Compile\Mir\VecCopyOnAssign} — one place, so
        // this emitter and {@see InsertMemoryOps} cannot disagree about whether
        // a store COPIES. `$copiedVecLocal` still has to be tracked here: the
        // alias arm below is the OTHER road to the same ownership, and it must
        // not fire on a store that already took the copy road.
        $copiedVecLocal = false;
        // `$x = $x` of one raw type is a re-label InferTypes plants, not an
        // assignment — no copy, no +1 (OwnershipFlow drops nothing for it).
        $selfCopy = $v->kind === Node::KIND_LOAD_LOCAL
            && $this->asLoadLocalNode($v)->name === $sl->name && $sl->type->kind !== Type::KIND_CELL;
        if (!$selfCopy && \Compile\Mir\VecCopyOnAssign::copies($v, $sl->name, $this->frame->mutatedVecLocals)) {
            $out .= $this->coerceToPtr();
            $src = $this->lastValue;
            $out .= $this->arrayValueCopyIr($src, $this->arrayRetainFlavor($v, $sl->type));
            // ★ The copy duplicates the element WORDS, not the ownership of what
            // they point at — `__mir_array_copy` is a flat buffer copy. Two
            // buffers then held one ref, and whichever released first freed a
            // value the other still names. It stayed dormant only because
            // nothing ever dropped an element off a live buffer; the element
            // SLOT drop ({@see \Compile\Debug::$rcElemSlotDrop}) does, so
            // `$b = $a; $a['x'] = $new;` read FREED memory out of `$b`.
            // The adopt takes exactly the element refs the copy's own release
            // gives back ({@see arrayValueCopyIr}).
            $copiedVecLocal = true;
            // The copy is heap-owned + independent, so it is no longer an
            // arena vec alias.
            unset($this->arena->vecLocals[$sl->name]);
        }
        // `$saved = $this->vecProp` — snapshot of a vec PROPERTY. PHP value
        // semantics: it must be independent, else a later `$this->vecProp[]=…`
        // (emitVecAppend reallocs the property buffer in place) dangles the
        // snapshot — the property-side analogue of the assoc snapshot UAF and
        // the root of the enum_backed heisenbug. A property read can't be
        // proven unmutated here, so copy unconditionally (matches PHP, which
        // copies on every array assignment).
        //
        // A STATIC property (`$copy = B::$xs`) is the same snapshot through a
        // different node — without it the local ALIASED the static's buffer and
        // `$copy[] = v` mutated `B::$xs` too (`1 2` in php, `2 2` here).
        $copiedVecProp = false;
        if (($v->kind === Node::KIND_PROPERTY_ACCESS || $v->kind === Node::KIND_STATIC_PROP)
            && $v->type->isVec() && !$sl->coOwnRead) {
            $out .= $this->coerceToPtr();
            $src = $this->lastValue;
            $out .= $this->arrayValueCopyIr($src, $this->arrayRetainFlavor($v, $sl->type));
            $copiedVecProp = true;
        }
        // `$m = $obj` / `$b = $s` — a second owner of a by-handle object or
        // string. Retain so the source local's scope-exit release can't free
        // it early. (rcRetainByType no-ops an immortal literal.) NOTE: a local
        // assoc alias (`$b = $a`) is deliberately NOT retained here — the
        // assoc COW snapshot case we need is the PROPERTY one below; blanket-
        // retaining every local assoc alias added a spurious assoc_retain in
        // hot ctors (ClassDef) that, on a value whose buffer abuts a live heap
        // string, wrote rc into the string (the enum backing "int"→"jnt").
        // …and the RETAIN half of {@see \Compile\Mir\AliasOwn}: the release
        // half is {@see InsertMemoryOps::isOwnedObj}, and the two must read
        // the SAME predicate or the value is freed twice or never.
        $aliasObjStr = !$selfCopy && (\Compile\Mir\AliasOwn::coOwns($v) || \Compile\Mir\AliasOwn::strPropCoOwns($v));
        // `$b = $a` on an ARRAY the frame never mutates: no copy fires, so the
        // two names share one buffer and — until now — neither owned it. The
        // pass answered that by BLOCKING the source, which leaks everything it
        // held ({@see \Compile\Mir\Passes\InsertMemoryOps::arrayAliasCoOwns},
        // the one predicate both halves ask). Take the +1 here and the source
        // keeps its release. A store THROUGH a reference (`$message = $out` on a
        // by-ref parameter) is the same second holder: the referenced storage
        // owns what it holds and OwnershipFlow does not manage the name, so the
        // source's drop at exit freed the caller's new array.
        $aliasArrayLocal = !$copiedVecLocal && !$selfCopy
            && $v->kind === Node::KIND_LOAD_LOCAL
            && (\Compile\Mir\Passes\InsertMemoryOps::arrayAliasCoOwns(
                    $v->type, $sl->type, $this->enums, $this->classes)
                || ($v->type->isArray() && isset($this->locals->refLocals[$sl->name])));
        // `$saved = $this->map` — a snapshot of an array PROPERTY. Co-own it
        // (rc>1) so a later mutation of the property copy-on-writes instead of
        // clobbering the snapshot's shared buffer (the InferTypes localTypes
        // snapshot UAF). Obj/string property reads have their own retain
        // discipline elsewhere.
        //
        // VEC as well as assoc: `$tokens = $this->tokens;` then
        // `array_shift($tokens)` is symfony's ArgvInput::getParameterOption, and
        // with rc stuck at 1 the shift's copy-on-write saw a unique buffer, so
        // it drained the PROPERTY and then freed a buffer the property still
        // held. A refcount-based COW is inert unless the alias co-owns.
        // A bare `array` hint erases to KIND_UNKNOWN, so isArray() alone misses
        // exactly the declaration symfony uses (`private array $tokens = []`) —
        // ask the slot, the same way the store path does.
        $aliasArrayProp = ($v->kind === Node::KIND_PROPERTY_ACCESS
            && ($v->type->isArray()
                || $this->slotIsArrayHinted($v->object, $v->property, $v->type)))
            || ($v->kind === Node::KIND_STATIC_PROP && $v->type->isArray() && !$copiedVecProp);
        // The copied STATIC vec snapshot takes the same adopt as the instance
        // one: the copy is a flat buffer copy, so without it the local's
        // release ({@see InsertMemoryOps::isOwnedObj}, which owns exactly this
        // shape) would give back element refs the copy never took.
        $aliasStaticVecCopy = $copiedVecProp && $v->kind === Node::KIND_STATIC_PROP;
        // `$r = $c->out` — a property read of every rc kind co-owns what it
        // reads, because the slot drops what it overwrites
        // ({@see \Compile\Mir\Ownership::propReadCoOwns}, the release half's own predicate).
        $aliasStrProp = $this->own->propReadCoOwns($v);
        if ($aliasObjStr || $aliasArrayProp || $aliasArrayLocal || $aliasStaticVecCopy || $aliasStrProp) {
            $out .= $this->coerceToI64();
            $aliasV = $this->lastValue;
            // An array-HINTED slot whose type erased to unknown carries no kind
            // for rcRetainByType to dispatch on, so it emitted nothing at all —
            // name the array explicitly for that case.
            $fallback = null;
            if ($aliasArrayProp && !$v->type->isArray()) {
                $fallback = Type::vec(Type::unknown());
            }
            // A COPIED vec property is already this frame's own rc=1 buffer — its
            // KEYS and ELEMENTS are still the source's, but its BUFFER is not. A
            // full retain there left it at rc 2 against one release, so the copy
            // was never freed: `$stmts = $n->stmts;` — a read to look at the last
            // statement — leaked the whole copied buffer on EVERY call, 16360
            // blocks from `InferTypes::blockDiverges` alone in one front-end run.
            // Adopt takes the element refs the release will give back, and
            // nothing else.
            // A CELL alias retains by TAG: rcRetainByType has no cell arm (it
            // answers '' for a cell with no fallback), and the payload may be an
            // array, a string, an object, or nothing rc'd at all — which is what
            // __mir_cell_retain dispatches on, mirroring the __mir_cell_drop the
            // release half schedules for this slot.
            if ($v->type->kind === Type::KIND_CELL && !$copiedVecProp) {
                // Not a bare retain: an ARRAY payload is COPIED, because the
                // source may be a borrowed `mixed` parameter and a later COW
                // through it would steal a count the caller still relies on
                // ({@see UnifiedArrayRuntime::emitCellOwnAlias}). The slot
                // stores what comes back — a fresh boxed clone, or the same
                // word now co-owned.
                // A property slot COUNTS what it holds (every store into it
                // retains), so a property read has no borrowed-source worry
                // and a plain co-owner is enough. Cloning here made every
                // `$this->mixedArr[$i]` O(n): the hidden `__fb_N` spill of the
                // held read copied the whole array to read one element.
                if ($v->kind === Node::KIND_PROPERTY_ACCESS) {
                    $owned = $aliasV;
                    $out .= '  call void @__mir_cell_retain(i64 ' . $aliasV . ")\n";
                } else {
                    $owned = $this->ssa->allocReg();
                    $out .= '  ' . $owned . ' = call i64 @__mir_cell_own_alias(i64 ' . $aliasV . ")\n";
                }
                // A pass-through for the guard: the helper returns the same
                // cell or a boxed clone of its payload, never a raw word.
                $this->propagateCellProvenance($aliasV, $owned);
                $aliasV = $owned;
            } else {
                // A copied vec property adopted inside `__mir_array_copy`;
                // anything else is a second holder.
                if (!$copiedVecProp) {
                    $out .= $this->rcRetainByType($v, $aliasV, $fallback, 0);
                }
            }
            $this->lastValue = $aliasV;
            $this->lastValueType = 'i64';
        }
        // A global cell is ALSO the `$GLOBALS['x']` view, which reads it as a
        // self-describing cell — so this store has to box, exactly as the
        // static-prop store does for a `mixed` slot. One slot, one
        // representation: with the two views disagreeing, `$counter = 7` written
        // here and read through `$GLOBALS['counter']` (or the reverse) answered
        // the double with those bits. An ARRAY is boxed FLAT (`box_array`, the
        // same buffer under a tag — never the cell rebuild): the `global $x`
        // local keeps reading its concrete elements raw off that buffer, and the
        // view reads them through the buffer's hint, so the two agree on one
        // buffer. An object is boxed by pointer for the same reason; closures,
        // enums and structs have no tag a consumer could trust and stay raw.
        if (isset($this->locals->globalBacked[$sl->name])
            && $this->isGlobalsViewName($sl->name)
            && $this->viewSlotBoxes($sl->value->type)) {
            $out .= $this->boxForViewSlot($sl->value->type, $sl->value);
        }
        // A store pinned to a concrete ARRAY by an inline `@var` (the value a
        // cell — `$decoded['packages'] ?? $decoded`): the slot holds the raw
        // pointer every reader of that type takes, not the tagged word, and
        // the buffer conforms to the declared element ({@see unboxCellToType}).
        elseif ($sl->type->isArray() && $sl->value->type->kind === Type::KIND_CELL
            && !isset($this->locals->globalBacked[$sl->name])) {
            $out .= $this->coerceToI64();
            $out .= $this->unboxCellToType($sl->type);
        }
        $val = $this->lastValue;
        // The assignment's own value, for a consumer of `($y = <float>)`: the double, not the slot's bits (read as an
        // int, `floor($y = 2.5)` converted the bit pattern)
        $dbl = $this->lastValueType === 'double' && $sl->type->kind === Type::KIND_FLOAT ? $val : '';
        // Coerce float values back into the slot's i64 cell with a
        // bitcast. Pointers (strings) ptrtoint similarly so the
        // i64 slot stays the universal carrier.
        if ($this->lastValueType === 'double') {
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = bitcast double ' . $val . " to i64\n";
            $val = $reg;
        } elseif ($this->lastValueType === 'ptr') {
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = ptrtoint ptr ' . $val . " to i64\n";
            $val = $reg;
        }
        if (isset($this->locals->globalBacked[$sl->name])) {
            $elemOwned = (\Compile\Debug::$rcElemReadOwns
                && $v->kind === Node::KIND_ARRAY_ACCESS
                && \Compile\Mir\Passes\InsertMemoryOps::elemReadCoOwns($v->type, $this->enums, $this->classes))
                || InsertMemoryOps::cellElemReadCoOwns($v);
            $out .= $this->globalCellOwnIr($sl, $val,
                $copiedVecLocal || $copiedVecProp || $aliasObjStr || $aliasArrayProp
                || $aliasArrayLocal || $aliasStrProp || $elemOwned);
            $out .= '  store i64 ' . $val . ', ptr ' . $this->locals->globalBacked[$sl->name] . "\n";
        } elseif (isset($this->locals->refLocals[$sl->name])) {
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$sl->name] . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $out .= $this->ownedBoxOverwriteIr($sl->name, $addr, $selfCopy ? $v : null, $val);
            $sv = $sl->value;
            $out .= $this->refParamOverwriteIr($sl->name, $p, $val,
                $sv instanceof \Compile\Mir\LoadLocal && $sv->name === $sl->name, $sl->type);
            // A reference box holds a CELL ({@see EmitLlvmModule::ownedBoxFlavor}), and a
            // closure env rides raw: stored untagged, the box's cell drop and every cell
            // retain read it as a number and skipped it, so the closure — and all it
            // captured — leaked (Laravel's `$default` in Router::substituteImplicitBindings,
            // a by-ref-able local). Tag it as the object cell it is; a read unboxes it.
            $boxed = $val;
            // A box this frame made for a by-ref capture of an untyped local
            // (`$f = function () use (&$f) {}`) is a cell box too: its drop and the
            // collector's walk read it as one.
            if ((isset($this->locals->refCellTargets[$sl->name]) || $this->ownedBoxFlavor($sl->name) === 'cell')
                && ($this->isClosureValueType($sl->type) || $this->isClosureValueType($sv->type))) {
                $pl = $this->ssa->allocReg();
                $boxed = $this->ssa->allocReg();
                $out .= '  ' . $pl . ' = and i64 ' . $val . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $out .= '  ' . $boxed . ' = or i64 ' . $pl . ', ' . (string)\Compile\MemoryAbi::CELL_OBJ . "\n";
            }
            $out .= '  store i64 ' . $boxed . ', ptr ' . $p . "\n";
        } else {
            // Release-before-overwrite, where OwnershipFlow owns the old value.
            $out .= $this->ownOldIr($sl);
            $out .= '  store i64 ' . $val . ', ptr ' . $this->locals->slots[$sl->name] . "\n";
            $out .= $this->ownNewIr($sl);
        }
        $this->lastValue = $dbl !== '' ? $dbl : $val;
        $this->lastValueType = $dbl !== '' ? 'double' : 'i64';
        return $out;
    }

    /**
     * A reference box OWNS its value, as a module cell does
     * ({@see globalCellOwnIr}): a store through it drops what it held. Only a
     * box this frame made ({@see LocalSlots::$ownedBoxes}) — its flavor is
     * known — and only while the slot points at a box that flavor describes:
     * `$name = &$x` may have rebound the name to other storage. `$addrI64` is
     * the slot's word, the address the store is about to write through. The
     * value being stored already carries its own count, taken by the same
     * conventions as a plain local's store.
     */
    /**
     * A whole store through a by-ref PARAMETER replaces the value the caller's
     * storage holds, and that storage OWNS it — a local's slot (a borrowed one
     * took a reference before the call, {@see OwnershipFlow::scanRefArgs}), an
     * element or property slot, or the scratch a cell caller re-boxes from
     * without a release of its own ({@see EmitLlvmCalls::emitByRefCellRebox}).
     * Nothing gave the old value back: `$matches = []` at the top of
     * preg_match leaked the previous matches of every reused variable — the
     * whole array per `Preg::match` call in php-cs-fixer — and every prelude key
     * sort's `$arr = $new` leaked the caller's array.
     *
     * By the PARAMETER's declared type, the representation the caller conformed
     * its argument to; an erased `array` names no flavor and keeps the leak. A
     * closure's by-ref parameter is cell-typed by the ABI, not by what it points
     * at (an array element of any representation), so it is left alone; so is a
     * name rebound by `=&`, and `$a = $a` (`$selfLoad`: the value read the slot
     * itself and took no count, so the same word must not be given back).
     */
    private function refParamOverwriteIr(string $name, string $slotPtr, string $val, bool $selfLoad = false,
                                         ?Type $captureType = null): string
    {
        if ($this->frame->isTrampoline) { return ''; }
        $pt = $this->locals->refParamTypes[$name] ?? null;
        $viaCapture = false;
        if ($captureType !== null && $this->frame->isClosure
            && isset($this->locals->captureRefs[$name])) {
            // A closure's by-ref CAPTURE whose two ends agree on a concrete type
            // (a cell-typed end is stored by the cell branch of emitStoreLocal)
            // holds that type's representation in a box that owns it: the store
            // gives the predecessor back, as the enclosing frame's own does
            // ({@see ownedBoxOverwriteIr}).
            $pt = $captureType;
            $viaCapture = true;
        }
        if ($pt === null || isset($this->locals->aliasLocals[$name])
            || isset($this->locals->ownedBoxes[$name])) { return ''; }
        $flavor = $this->own->refSlotDropFlavor($pt, false);
        // A closure's by-ref parameter is cell-typed by the ABI: the caller hands
        // over cell storage that owns its value. Only that cell flavor is known.
        if ($viaCapture) {
            if ($flavor === 'cell') { return ''; }
        } elseif ($this->frame->isClosure && ($flavor !== 'cell' || isset($this->locals->captureRefs[$name]))) {
            return '';
        }
        if ($flavor === '') {
            // The one refusal the design keeps: an erased parameter names no
            // representation for the old word, so it is left to leak.
            $k = $pt->kind;
            if (\Compile\Stats::$on && $k !== Type::KIND_INT && $k !== Type::KIND_FLOAT
                && $k !== Type::KIND_BOOL && $k !== Type::KIND_NULL && !$this->isEnumType($pt)) {
                \Compile\Stats::bump('own.residual.byref-erased', 1);
            }
            return '';
        }
        $old = $this->ssa->allocReg();
        $out = '  ' . $old . ' = load i64, ptr ' . $slotPtr . "\n";
        if (!$selfLoad) {
            // The stored value took its own count before this point, so the old
            // one goes back even when it is the same word (`$n = $a; $a = $n`):
            // skipped, that store leaked the whole array once per call.
            return $out . $this->rcReleaseReg($old, $flavor);
        }
        return $out . $this->releaseUnlessMovedIr($old, $val, $flavor);
    }

    /** Release a slot's old word unless the stored word is the same payload, tagged or not: a value read out of
     *  the slot and put back took no count, so the slot's one count moves with it. */
    private function releaseUnlessMovedIr(string $old, string $val, string $flavor): string
    {
        $x = $this->ssa->allocReg();
        $pay = $this->ssa->allocReg();
        $moved = $this->ssa->allocReg();
        $relL = $this->ssa->allocLabel('refp.ow');
        $contL = $this->ssa->allocLabel('refp.ow.cont');
        return '  ' . $x . ' = xor i64 ' . $old . ', ' . $val . "\n"
            . '  ' . $pay . ' = and i64 ' . $x . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . '  ' . $moved . ' = icmp eq i64 ' . $pay . ", 0\n"
            . '  br i1 ' . $moved . ', label %' . $contL . ', label %' . $relL . "\n"
            . $relL . ":\n"
            . $this->rcReleaseReg($old, $flavor)
            . '  br label %' . $contL . "\n"
            . $contL . ":\n";
    }

    /**
     * `$from` + `$val`: the store's source node and word, given by a path that took NO count on `$val`. When the
     * source is the slot itself (`$a = $a`, a param's entry store) the count moves unless the store rebuilt the
     * value; an entry store finds the word as it arrived, so the arriving type names its release.
     */
    private function ownedBoxOverwriteIr(string $name, string $addrI64, ?Node $from = null, string $val = ''): string
    {
        if (!isset($this->locals->ownedBoxes[$name])) { return ''; }
        $self = $from instanceof \Compile\Mir\LoadLocal && $from->name === $name;
        $flavor = $this->ownedBoxFlavor($name);
        $raw = $self && $from->arriving;
        if ($raw) { $flavor = $this->boxValueFlavor($from->type); }
        if ($flavor === '') { return ''; }
        $bp = $this->ssa->allocReg();
        $out = '  ' . $bp . ' = inttoptr i64 ' . $addrI64 . " to ptr\n";
        $same = $this->ssa->allocReg();
        if ($flavor === 'cell' && !$raw) {
            // A ref-cell name may have been aliased onto another ref-cell name's
            // box (`$o = &$x`, both boxed — LocalSlots::closeRefCellsOverAliases);
            // every box holds a cell it owns, so any box will do. The magic tells
            // a box from the storage a by-ref param points at.
            $out .= '  ' . $same . ' = call i1 @__mir_ref_is_box(ptr ' . $bp . ")\n";
        } else {
            // A capture box holds the local's own representation; only its own.
            $own = $this->ssa->allocReg();
            $out .= '  ' . $own . ' = load ptr, ptr ' . $this->locals->ownedBoxes[$name] . "\n";
            $out .= '  ' . $same . ' = icmp eq ptr ' . $bp . ', ' . $own . "\n";
        }
        $relL = $this->ssa->allocLabel('refbox.ow');
        $contL = $this->ssa->allocLabel('refbox.ow.cont');
        $out .= '  br i1 ' . $same . ', label %' . $relL . ', label %' . $contL . "\n";
        $out .= $relL . ":\n";
        $old = $this->ssa->allocReg();
        $out .= '  ' . $old . ' = load i64, ptr ' . $bp . "\n";
        $out .= $self ? $this->releaseUnlessMovedIr($old, $val, $flavor) : $this->rcReleaseReg($old, $flavor);
        $out .= '  br label %' . $contL . "\n";
        $out .= $contL . ":\n";
        return $out;
    }

    /**
     * A module cell — a superglobal or a `static` local — OWNS what it holds:
     * {@see EmitLlvm::collectOwnLocals} keeps the name out of the frame's drops
     * for exactly that reason, a return of the name is retained as a borrow, and
     * `unset()` releases the cell. The store had neither half of that contract:
     * a borrow went in uncounted and the value already held was never released,
     * so every whole store leaked its predecessor — `$_GET = Context::$empty` at
     * the top of each request stranded the previous request's buffer, ~80 B per
     * seeded element per request in a compat server (67 MB at 200k), and a COW
     * behind the next element store trusted a count the cell never took.
     *
     * Retain first, release second: the new value may be the old one. The
     * release dispatches on the DECL's unified type, never the value's — the old
     * value need not share the new one's shape. A `$GLOBALS`-viewed name is left
     * alone: its slot is boxed for a second reader ({@see boxForViewSlot}), and
     * that pairing is not this one.
     */
    private function globalCellOwnIr(StoreLocal $sl, string $val, bool $ownedAlready): string
    {
        if ($this->isGlobalsViewName($sl->name)) { return ''; }
        $cell = $this->locals->globalBacked[$sl->name];
        // The RELEASE is by the decl's flavor: the decl is the join of every
        // store in every scope, and a cell two kinds share is typed a CELL,
        // whose every store boxes ({@see InferScans::scanGlobalTypes},
        // {@see InferScans::scanStaticLocalTypes}). A decl typed `int` by its
        // initialiser releases nothing. The RETAIN is taken regardless: without
        // it the cell holds a BORROW past its owner's frame — `$_SESSION =
        // $s->data; $_SESSION['x'] = 1;` then wrote into the property's own
        // buffer (rc 1, so the COW copied nothing).
        $dt = $this->locals->globalBackedType[$sl->name] ?? null;
        // A module cell OWNS what it holds, a closure env included
        // (`__mir_closure_release` self-guards on the magic, so a slot that
        // disagrees with its decl releases nothing).
        $flavor = $dt === null ? '' : $this->own->refSlotDropFlavor($dt, true);
        $out = '';
        $v = $sl->value;
        $vk = $v->type->kind;
        if (!$ownedAlready) {
            if ($vk === Type::KIND_CELL) {
                // The one predicate for "does a cell payload need a co-owner":
                // {@see EmitLlvm::retainCellPayload} looks through `__mir_to_cell`,
                // skips the fresh producers, and retains by tag.
                $sv = $this->lastValue;
                $st = $this->lastValueType;
                $this->lastValue = $val;
                $this->lastValueType = 'i64';
                $out .= $this->retainCellPayload($v);
                $this->lastValue = $sv;
                $this->lastValueType = $st;
            } elseif ($vk === Type::KIND_OBJ || $vk === Type::KIND_ARRAY
                || $vk === Type::KIND_STRING || $vk === Type::KIND_UNION
                || $vk === Type::KIND_CLOSURE) {
                // Depth follows the DECL — the release below reads it, so the
                // retain must co-own to the same depth ({@see arrayRetainFlavor});
                // with no release to pair, the value's own depth.
                $out .= $this->rcRetainByType($v, $val, $flavor === '' ? null : $dt, 3);
            } elseif ($vk === Type::KIND_UNKNOWN && $this->isSettledArrayParam($v)) {
                // A bare `array` parameter the body never rebinds erases to
                // UNKNOWN, but php checked the hint: the word IS an array
                // buffer (or the 0 of `?array`). Stored into a module cell it
                // must be co-owned like any borrow — `static $o; $o = $param;`
                // otherwise kept the caller's temporary after it was freed —
                // at the depth the decl's release gives back.
                $out .= $this->rcRetainByType($v, $val,
                    $flavor !== '' && $dt !== null && $dt->isArray() ? $dt : Type::vec(Type::unknown()), 3);
            } elseif ($vk === Type::KIND_UNKNOWN && $flavor !== '') {
                // An erased word the scopes' join never saw: co-owned by the
                // decl, which is all that describes it (census residual).
                if (\Compile\Stats::$on) { \Compile\Stats::bump('own.residual.global-erased', 1); }
                $out .= $this->rcRetainByType($v, $val, $dt, 3);
            }
        }
        if ($flavor === '') { return $out; }
        return $out . $this->rcReleaseSlot($cell, $flavor);
    }

    /** A declared `string &$s` parameter: the box holds a raw string word, not a cell. */
    private function isPlainStrRefParam(string $name): bool
    {
        $t = $this->locals->refParamTypes[$name] ?? null;
        return $t !== null && $t->kind === Type::KIND_STRING
            && !isset($this->locals->captureRefs[$name])
            && !isset($this->locals->globalBacked[$name]);
    }

    /**
     * Emit `$s .= rhs` as an in-place amortized append. Evaluates `rhs`,
     * loads the current accumulator, calls `__mir_str_append`, frees a
     * fresh `rhs` temp, and stores the result WITHOUT a release-before-
     * overwrite (the helper already released the old buffer on the grow
     * path / kept it on the in-place path). See {@see strAppendImpl}.
     */
    private function emitSelfAppend(StoreLocal $sl, Concat $c): string
    {
        $this->rt->needsStrAppend = true;
        $this->rt->needsStrRc = true;
        $this->rt->needsConcat = true; // pulls strlen + the string runtime decls
        $slot = $this->locals->slots[$sl->name];
        $out0 = '';
        if (isset($this->locals->refLocals[$sl->name])) {
            // `string &$s`: the slot holds the caller's box address; append
            // through it, in place when the string is sole-owned.
            $bi = $this->ssa->allocReg();
            $bp = $this->ssa->allocReg();
            $out0 = '  ' . $bi . ' = load i64, ptr ' . $slot . "\n"
                  . '  ' . $bp . ' = inttoptr i64 ' . $bi . " to ptr\n";
            $slot = $bp;
        }
        // `$acc .= substr($src, $a[, $b])` — a scanner copying a run of its
        // input — appends the range straight out of `$src`: the substr temp
        // (alloc + copy + free per run) was 40% of htmlspecialchars. Never
        // when `$src` may be the accumulator itself (`$s .= substr($s, …)`, or
        // either side a reference): the range pointer is taken before the
        // append, and a grow would move it out from under the copy.
        $r = $c->right;
        if ($r->kind === Node::KIND_CALL && \strtolower(\ltrim($r->function, '\\')) === 'substr'
            && (\count($r->args) === 2 || \count($r->args) === 3)
            && $r->args[0]->type->kind === Type::KIND_STRING
            && $r->args[0]->kind === Node::KIND_LOAD_LOCAL
            && $r->args[0]->name !== $sl->name
            && !isset($this->locals->refLocals[$r->args[0]->name])
            && !isset($this->locals->refLocals[$sl->name])
            && !isset($this->locals->globalBacked[$r->args[0]->name])) {
            $out = $this->emitPtrArg($r->args[0]);
            $src = $this->lastValue;
            $out .= $this->emitIntArg($r->args[1]);
            $start = $this->lastValue;
            $len = '0';
            $haveLen = '0';
            if (\count($r->args) === 3) {
                $out .= $this->emitIntArg($r->args[2]);
                $len = $this->lastValue;
                $haveLen = '1';
            }
            $curI = $this->ssa->allocReg();
            $out .= '  ' . $curI . ' = load i64, ptr ' . $slot . "\n";
            $curP = $this->ssa->allocReg();
            $out .= '  ' . $curP . ' = inttoptr i64 ' . $curI . " to ptr\n";
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call ptr @__mir_str_append_sub(ptr ' . $curP . ', ptr ' . $src
                  . ', i64 ' . $start . ', i64 ' . $len . ', i64 ' . $haveLen . ")\n";
            $out .= $this->freeStrTemp($r->args[0], $src);
            $ri = $this->ssa->allocReg();
            $out .= '  ' . $ri . ' = ptrtoint ptr ' . $reg . " to i64\n";
            $out .= '  store i64 ' . $ri . ', ptr ' . $slot . "\n";
            $this->lastValue = $ri;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out = $out0 . $this->emitNode($c->right);
        $out .= $this->coerceToStr($c->right, false);
        $rp = $this->lastValue;
        $curI = $this->ssa->allocReg();
        $out .= '  ' . $curI . ' = load i64, ptr ' . $slot . "\n";
        $curP = $this->ssa->allocReg();
        $out .= '  ' . $curP . ' = inttoptr i64 ' . $curI . " to ptr\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call ptr @__mir_str_append(ptr ' . $curP
              . ', ptr ' . $rp . ")\n";
        // A freshly-produced rhs (coercion temp / nested concat / call) is
        // copied into the accumulator and now dead; a borrow is left alone.
        $out .= $this->concatTempRelease($c->right, $rp);
        $ri = $this->ssa->allocReg();
        $out .= '  ' . $ri . ' = ptrtoint ptr ' . $reg . " to i64\n";
        $out .= '  store i64 ' . $ri . ', ptr ' . $slot . "\n";
        $this->lastValue = $ri;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** php's superglobals, minus `$GLOBALS` (syntax, not a variable). Mirrors
     *  {@see LowerSuperglobals::superglobalNames} — the two must agree, because
     *  what this list stands for HERE is "seeded as `assoc[string, cell]` over
     *  there". */
    private function isSuperglobalName(string $n): bool
    {
        return $n === '_SERVER' || $n === '_ENV' || $n === '_GET' || $n === '_POST'
            || $n === '_COOKIE' || $n === '_FILES' || $n === '_REQUEST' || $n === '_SESSION';
    }

    /**
     * The SUPERGLOBAL cell a local name is backed by — its own (`$_SESSION` →
     * `@g__SESSION`) or the one a reference alias forwards to (`$s = &$_SESSION`
     * copies `globalBacked`, {@see EmitLlvmObjects::emitRefAlias}); '' for
     * every other name, including a plain `global $store` (`@g_store`), which
     * keeps the refusal {@see byRefAddrOf} explains.
     */
    private function superglobalCellOf(string $name): string
    {
        $cell = $this->locals->globalBacked[$name] ?? '';
        if ($cell === '' || !\str_starts_with($cell, '@g_')) { return ''; }
        return $this->isSuperglobalName(\substr($cell, 3)) ? $cell : '';
    }

    /**
     * The module cell a by-ref argument can hand over as its slot ADDRESS —
     * every global-backed name: a superglobal, a plain `global $g`, and a
     * `static $v` local, whose cell is the storage exactly as an alloca is a
     * plain local's.
     *
     * The one exclusion is a `$GLOBALS`-viewed name, whose cell holds the value
     * BOXED for the second reader ({@see boxForViewSlot}); a callee writing a
     * raw word through that address would leave the view's own reads
     * dereferencing an untagged payload, so it keeps the refusal.
     */
    private function byRefGlobalCellOf(string $name): string
    {
        if ($this->isGlobalsViewName($name)) { return ''; }
        return $this->locals->globalBacked[$name] ?? '';
    }

    /**
     * IR computing the by-ref ADDRESS of lvalue `$a` as i64 in
     * `$this->lastValue`; null when `$a` is not addressable. A plain local
     * yields its slot address (a by-ref local already HOLDS an address — it is
     * forwarded); an object property `$obj->prop` yields a GEP to the field
     * slot, so the callee's writes to its `&$p` param mutate the property.
     */
    private function byRefAddrOf(Node $a): ?string
    {
        // A typed property bound to a by-ref param of another scalar type:
        // php's TypeError, decided by {@see InferScans::markByRefPropTypeError}.
        $pre = '';
        if ($a->kind === Node::KIND_PROPERTY_ACCESS && $a->byRefTypeErrorHead !== '') {
            $pre = $this->emitNode($a);
            $pre .= $this->boxToCell($a->type, $a);
            $v = $this->lastValue;
            // A prelude fn takes every argument as an i64 word; it throws.
            $pre .= '  call i64 @manticore___mir_byref_type_error(i64 ' . $v
                  . ', i64 ptrtoint (ptr ' . $this->strRef($a->byRefTypeErrorHead) . ' to i64)'
                  . ', i64 ptrtoint (ptr ' . $this->strRef($a->byRefTypeErrorTail) . " to i64))\n";
        }
        $out = $this->byRefAddrOfRaw($a);
        return $out === null ? null : $pre . $out;
    }

    /** The caller's slot of the ERASED array base the last element address was taken from
     *  ({@see byRefAddrOfRaw}); its elements ride the buffer's hint, not a cell. */
    private string $refElemBase = '';

    /**
     * The address of a dynamic property `$o->p` of a bag class (stdClass): the
     * bag's element slot, vivified as an array element is. null when the
     * receiver is no known bag class.
     */
    private function emitBagElemAddr(PropertyAccess_ $pa): ?string
    {
        $cd = $this->classes[$pa->object->type->class ?? ''] ?? null;
        if ($cd === null || !$cd->usesBag()) { return null; }
        $out = $this->emitNode($pa->object);
        $out .= $this->cellToPtr();
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . ' = getelementptr inbounds i8, ptr ' . $this->lastValue
              . ', i64 ' . (string)$cd->bagOffset() . "\n";
        $ep = $this->ssa->allocReg();
        $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot_str(ptr ' . $slot . ', ptr '
              . $this->strLitId($this->pool->intern($pa->property)) . ")\n";
        $addr = $this->ssa->allocReg();
        $out .= '  ' . $addr . ' = ptrtoint ptr ' . $ep . " to i64\n";
        $this->lastValue = $addr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The address of `$o->$name` passed by reference. A writable cell property of the class answers its slot (a
     * stored reference binds it), a bag name its element. Any other name (typed, undeclared, erased receiver) is
     * copied into a scratch and stored back after the call ({@see drainDynBack}), so the property's own rules
     * apply to the write. readonly / hooked names raise before the call, as php does.
     */
    private function emitDynPropByRefAddr(DynProp_ $n): string
    {
        $this->rt->needsStrcmp = true;
        $cls = (string)($n->object->type->class ?? '');
        $cd = $this->isRebindableThis($n->object) ? null : ($this->classes[$cls] ?? null);
        // receiver and name are evaluated once: the guards, the arms and the store back read the captures
        $on = $this->ssa->allocReg();
        $out = '  ' . $on . " = alloca i64\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . " = alloca i64\n";
        $caps = [];
        foreach ([$n->object, $n->name] as $part) {
            $out .= $this->emitNode($part) . $this->coerceToI64();
            $val = $this->lastValue;
            $out .= $this->ownRefSeed($part, $val);
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $slot . "\n";
            $name = '__dynb' . \str_replace('%', '_', $slot);
            $this->locals->slots[$name] = $slot;
            $caps[] = new \Compile\Mir\LoadLocal($name, $part->type);
        }
        $out .= '  store i64 1, ptr ' . $on . "\n";
        $n = new DynProp_($caps[0], $caps[1], $n->type);
        foreach (\Compile\Mir\Passes\VivifyRefArgs::dynRefGuards($this->classes, $cd === null ? '' : $cls, $n->object, $n->name) as $guard) {
            $out .= $this->emitNode($guard);
        }
        $deny = $this->dynPropDenyCheck($n->object, $n->name, '__get');
        if ($deny !== '') { $out .= $deny . $this->emitDynDeniedThrow($this->lastValue); }
        $out .= $this->emitDynMemberKey($n->name);
        $keyP = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $scratch = $this->ssa->allocReg();
        $out .= '  ' . $scratch . " = alloca i64\n";
        $end = $this->ssa->allocLabel('dynref.end');
        $copy = $this->ssa->allocLabel('dynref.copy');
        foreach ($cd === null ? [] : $this->declaredPropTypes($cd) as $p => $pt) {
            $p = (string)$p;
            $hit = $this->ssa->allocLabel('dynref.hit');
            $next = $this->ssa->allocLabel('dynref.next');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcmp(ptr ' . $keyP . ', ptr ' . $this->litStr($p) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hit . ', label %' . $next . "\n" . $hit . ":\n";
            if ($pt->kind === Type::KIND_CELL && ($cd->propHooks[$p] ?? []) === [] && $this->readonlyDeclClass($cd->name, $p) === '') {
                $out .= $this->byRefAddrOf(new PropertyAccess_($n->object, $p, $pt));
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $end . "\n";
            } else {
                $out .= '  br label %' . $copy . "\n";
            }
            $out .= $next . ":\n";
        }
        if ($cd !== null && $cd->usesBag()) {
            $out .= $this->emitNode($n->object);
            $out .= $this->cellToPtr();
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . ' = getelementptr inbounds i8, ptr ' . $this->lastValue
                  . ', i64 ' . (string)$cd->bagOffset() . "\n";
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot_str(ptr ' . $slot . ', ptr ' . $keyP . ")\n";
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = ptrtoint ptr ' . $ep . " to i64\n";
            $out .= '  store i64 ' . $addr . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $end . "\n";
        } else {
            $out .= '  br label %' . $copy . "\n";
        }
        $out .= $copy . ":\n";
        $out .= $this->emitDynPropRead($n) . $this->coerceToI64();
        $val = $this->lastValue;
        $out .= $this->ownRefSeed($n, $val);
        $out .= '  store i64 ' . $val . ', ptr ' . $scratch . "\n";
        $out .= '  store i64 2, ptr ' . $on . "\n";
        $sa = $this->ssa->allocReg();
        $out .= '  ' . $sa . ' = ptrtoint ptr ' . $scratch . " to i64\n";
        $out .= '  store i64 ' . $sa . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n" . $end . ":\n";
        $this->dynBack[] = $n;
        $this->dynBackSlots[] = $scratch;
        $this->dynBackFlags[] = $on;
        $this->dynBackConv[] = $cv;
        $this->dynBackTmps[] = '';
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$ir` (the call of `$n`) followed by what its `$o->$name` arguments owe ({@see emitDynPropByRefAddr}), on the
     * return edge and on the throw edge: php keeps the callee's write when it throws. On the throw edge also the
     * write-backs the call makes itself after returning ({@see noteThrowBack}).
     */
    private function wrapDynBack(string $ir, int $mark, int $throwMark, Node $n): string
    {
        $keep = $this->lastValue;
        $keepT = $this->lastValueType;
        $init = '';
        for ($i = $mark; $i < \count($this->dynBack); $i = $i + 1) {
            $init .= '  store i64 0, ptr ' . $this->dynBackFlags[$i] . "\n  store i64 0, ptr " . $this->dynBackConv[$i] . "\n";
        }
        for ($i = $throwMark; $i < \count($this->throwBackTmps); $i = $i + 1) {
            $init .= '  store i64 0, ptr ' . $this->throwBackFlags[$i] . "\n";
        }
        if ($this->nothrow === null) {
            $out = $init . $ir . $this->dynBackIr($mark, false);
        } else {
            $try = $this->ssa->allocLabel('dynback.try');
            $pad = $this->ssa->allocLabel('dynback.pad');
            $done = $this->ssa->allocLabel('dynback.ok');
            $region = '  br label %' . $try . "\n" . $try . ":\n" . (string)\preg_replace('/ ;!e[0-9]+/', '', $ir)
                . '  br label %' . $done . "\n";
            $region = $this->ehInvokeRegion($region, $pad, -1);
            $padIr = $this->ehPad($pad);
            $thrown = $this->ehPadObj;
            $padIr .= $this->throwBackIr($throwMark) . $this->dynBackIr($mark, true)
                . $this->ehMarkRaise($this->emitRethrowAt($thrown), \Compile\Mir\NothrowSummary::ownLive($n));
            $out = $init . $region . $padIr . $done . ":\n" . $this->dynBackIr($mark, false);
        }
        \array_splice($this->dynBack, $mark);
        \array_splice($this->dynBackSlots, $mark);
        \array_splice($this->dynBackFlags, $mark);
        \array_splice($this->dynBackConv, $mark);
        \array_splice($this->dynBackTmps, $mark);
        \array_splice($this->throwBackFlags, $throwMark);
        \array_splice($this->throwBackAddrs, $throwMark);
        \array_splice($this->throwBackTmps, $throwMark);
        \array_splice($this->throwBackTypes, $throwMark);
        \array_splice($this->throwBackBases, $throwMark);
        $this->lastValue = $keep;
        $this->lastValueType = $keepT;
        return $out;
    }

    /**
     * The scratch `$tmp` now stands for the caller's slot: should the call throw, the callee has already released
     * what that slot holds, so it takes the scratch back there too. `$type` null: {@see EmitLlvmCalls::
     * emitByRefCellRebox}, else {@see EmitLlvmCalls::emitByRefCellWriteBack}.
     */
    private function noteThrowBack(string $slotAddr, string $tmp, ?Type $type): string
    {
        if ($this->dynCallDepth === 0 || $this->nothrow === null) { return ''; }
        $flag = $this->ssa->allocReg();
        $addr = $this->ssa->allocReg();
        $out = '  ' . $flag . " = alloca i64\n  " . $addr . " = alloca i64\n"
            . '  store i64 ' . $slotAddr . ', ptr ' . $addr . "\n";
        $base = '';
        $eb = $type === null ? ($this->byRefElemBase[$tmp] ?? '') : '';
        if ($eb !== '') {
            $base = $this->ssa->allocReg();
            $out .= '  ' . $base . " = alloca ptr\n  store ptr " . $eb . ', ptr ' . $base . "\n";
        }
        $this->throwBackFlags[] = $flag;
        $this->throwBackAddrs[] = $addr;
        $this->throwBackTmps[] = $tmp;
        $this->throwBackTypes[] = $type;
        $this->throwBackBases[] = $base;
        return $out . '  store i64 1, ptr ' . $flag . "\n";
    }

    private function throwBackIr(int $mark): string
    {
        $out = '';
        for ($i = $mark; $i < \count($this->throwBackTmps); $i = $i + 1) {
            $f = $this->ssa->allocReg();
            $some = $this->ssa->allocReg();
            $go = $this->ssa->allocLabel('throwback');
            $done = $this->ssa->allocLabel('throwback.done');
            $sa = $this->ssa->allocReg();
            $out .= '  ' . $f . ' = load i64, ptr ' . $this->throwBackFlags[$i] . "\n"
                . '  ' . $some . ' = icmp ne i64 ' . $f . ", 0\n"
                . '  br i1 ' . $some . ', label %' . $go . ', label %' . $done . "\n" . $go . ":\n"
                . '  ' . $sa . ' = load i64, ptr ' . $this->throwBackAddrs[$i] . "\n";
            $tmp = $this->throwBackTmps[$i];
            $type = $this->throwBackTypes[$i];
            if ($type !== null) {
                $out .= $this->emitByRefCellWriteBack($tmp, $sa, $type);
            } else {
                if ($this->throwBackBases[$i] !== '') {
                    $eb = $this->ssa->allocReg();
                    $out .= '  ' . $eb . ' = load ptr, ptr ' . $this->throwBackBases[$i] . "\n";
                    $this->byRefElemBase[$tmp] = $eb;
                }
                $out .= $this->emitByRefCellRebox([$sa], [$tmp]);
            }
            $out .= '  br label %' . $done . "\n" . $done . ":\n";
        }
        return $out;
    }

    /** The store backs and releases of the entries from `$mark`; `$threw` first takes a converted scratch back. */
    private function dynBackIr(int $mark, bool $threw): string
    {
        $out = '';
        for ($i = $mark; $i < \count($this->dynBack); $i = $i + 1) {
            $n = $this->dynBack[$i];
            $scratch = $this->dynBackSlots[$i];
            $on = $this->dynBackFlags[$i];
            $done = $this->ssa->allocLabel('dynback.done');
            $f = $this->ssa->allocReg();
            $out .= '  ' . $f . ' = load i64, ptr ' . $on . "\n";
            $copyL = $this->ssa->allocLabel('dynback.copy');
            $capL = $this->ssa->allocLabel('dynback.cap');
            $relL = $this->ssa->allocLabel('dynback.rel');
            $some = $this->ssa->allocReg();
            $out .= '  ' . $some . ' = icmp ne i64 ' . $f . ", 0\n";
            $out .= '  br i1 ' . $some . ', label %' . $capL . ', label %' . $done . "\n" . $capL . ":\n";
            $two = $this->ssa->allocReg();
            $out .= '  ' . $two . ' = icmp eq i64 ' . $f . ", 2\n";
            $out .= '  br i1 ' . $two . ', label %' . $copyL . ', label %' . $relL . "\n" . $copyL . ":\n";
            if ($threw && $this->dynBackTmps[$i] !== '') {
                // the callee threw with the value converted into its own scratch: take it back first
                $c = $this->ssa->allocReg();
                $is = $this->ssa->allocReg();
                $reL = $this->ssa->allocLabel('dynback.rebox');
                $stL = $this->ssa->allocLabel('dynback.store');
                $sa = $this->ssa->allocReg();
                $out .= '  ' . $c . ' = load i64, ptr ' . $this->dynBackConv[$i] . "\n";
                $out .= '  ' . $is . ' = icmp ne i64 ' . $c . ", 0\n";
                $out .= '  br i1 ' . $is . ', label %' . $reL . ', label %' . $stL . "\n" . $reL . ":\n";
                $out .= '  ' . $sa . ' = ptrtoint ptr ' . $scratch . " to i64\n";
                $out .= $this->emitByRefCellRebox([$sa], [$this->dynBackTmps[$i]]);
                $out .= '  br label %' . $stL . "\n" . $stL . ":\n";
            }
            $name = '__dynback' . \str_replace('%', '_', $scratch);
            $this->locals->slots[$name] = $scratch;
            $out .= $this->emitNode(new StoreDynProp_($n->object, $n->name, new \Compile\Mir\LoadLocal($name, Type::cell()), Type::cell()));
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $scratch . "\n";
            $out .= $this->rcReleaseReg($v, 'cell');
            $out .= '  br label %' . $relL . "\n" . $relL . ":\n";
            foreach ([$n->object, $n->name] as $cap) {
                $flavor = $this->discardReleaseFlavor($cap->type);
                if ($flavor === '') { continue; }
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = load i64, ptr ' . $this->locals->slots[$this->capName($cap)] . "\n";
                $out .= $this->rcReleaseReg($r, $flavor);
            }
            $out .= '  br label %' . $done . "\n" . $done . ":\n";
        }
        return $out;
    }

    private function capName(\Compile\Mir\LoadLocal $l): string { return $l->name; }

    private function byRefAddrOfRaw(Node $a): ?string
    {
        if ($a->kind === Node::KIND_DYN_PROP) {
            return $this->isByRefAddressable($a) ? $this->emitDynPropByRefAddr($a) : null;
        }
        $this->refElemBase = '';
        if ($a->kind === Node::KIND_LOAD_LOCAL) {
            $name = $a->name;
            if ($this->isBoxedViewArg($a)) {
                $addr = $this->ssa->allocReg();
                $this->lastValue = $addr;
                $this->lastValueType = 'i64';
                return '  ' . $addr . ' = ptrtoint ptr ' . $this->locals->globalBacked[$name] . " to i64\n";
            }
            // A GLOBAL-BACKED local — `global $x`, and every SUPERGLOBAL, which
            // {@see LowerSuperglobals} declares as one — has no alloca: the
            // module cell IS its storage, so the cell's address is the answer.
            // Exactly the static-property arm below, one storage class over.
            // Without it `['session' => &$_SESSION]`
            // (symfony/runtime GenericRuntime.php:162) was refused as "no
            // address", and the tier-4 build stopped there.
            //
            // The predicate is the NAME because the guarantee comes from the
            // seeder, not from this node's static type: at `&$_SESSION` the
            // LoadLocal can still be typed `unknown`, and asking the type here
            // refused the very shape this arm exists for.
            //
            // It was SUPERGLOBALS only for a while: their storage is
            // cell-elemented by construction ({@see LowerSuperglobals::
            // superglobalInit} seeds every one as `assoc[string, cell]`), while
            // a plain `global $store` or a `static $v` is the same STORAGE
            // class with whatever element repr its initialiser inferred. But
            // the refusal was never loud — it fell through to the by-VALUE path
            // and the callee dereferenced the ARRAY POINTER as a slot address:
            // `static $v = []; fill($v)` SIGSEGV'd and `count()` answered an
            // address. The repr question belongs to the ELEMENT channel, which
            // {@see EmitLlvm::byRefNeedsCellBox} / `byRefNeedsCellUnbox`
            // already translate on both sides of the call; the SLOT is a slot.
            $sgCell = $this->byRefGlobalCellOf($name);
            if ($sgCell !== '') {
                $addr = $this->ssa->allocReg();
                $out = '  ' . $addr . ' = ptrtoint ptr ' . $sgCell . " to i64\n";
                $this->lastValue = $addr;
                $this->lastValueType = 'i64';
                return $out;
            }
            if (!isset($this->locals->slots[$name])) { return null; }
            $addr = $this->ssa->allocReg();
            if (isset($this->locals->refLocals[$name])) {
                $out = '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
            } else {
                $out = '  ' . $addr . ' = ptrtoint ptr ' . $this->locals->slots[$name] . " to i64\n";
            }
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($a->kind === Node::KIND_STATIC_PROP) {
            // A static property IS an external-linkage global, so its address is
            // the global itself — no receiver to walk and no offset to compute.
            // Without this arm emitRefAddr fell into its "not addressable"
            // branch, which degrades to a VALUE COPY: `$t = &S::$s; $t = 40;`
            // left S::$s at its old value and said nothing.
            $addr = $this->ssa->allocReg();
            $out = '  ' . $addr . ' = ptrtoint ptr ' . $a->global . " to i64\n";
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($a->kind === Node::KIND_PROPERTY_ACCESS) {
            $pa = $a;
            if ($this->erasedPropByRef($pa)) {
                return $this->emitDynPropByRefAddr(new DynProp_($pa->object,
                    new \Compile\Mir\StringConst($pa->property, Type::string_()), Type::cell()));
            }
            // No statically knowable slot — a classless receiver, or a class
            // that declares `$prop` nowhere. Returning null here degraded the
            // bind to a silent VALUE COPY ({@see EmitLlvmObjects::emitRefAddr})
            // and a by-ref RETURN to a by-value one; recover the real slot from
            // the object's class_id instead. Asks the same predicate the offset
            // itself comes from, so the two cannot drift.
            if ($this->propertyOffsetOrNull($pa->object, $pa->property) === null) {
                $byId = $this->emitPropAddrByClassId($pa->object, $pa->property);
                return $byId ?? $this->emitBagElemAddr($pa);
            }
            $out = $this->emitNode($pa->object);
            $out .= $this->coerceToPtr();
            $objp = $this->lastValue;
            $off = $this->propertyOffset($pa->object, $pa->property);
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objp
                  . ', i64 ' . (string)$off . "\n";
            // A reference may write the slot: it counts as initialized from here.
            $out .= $this->emitInitMark($objp, $this->initMapHolder($pa->object, $pa->property), $pa->property, $off);
            // A property some `[&$o->p]` in this module stores a reference to is
            // PROMOTED here, for every `&` to it alike (a storable reference, a
            // `$r = &$o->p`, a by-ref argument): the slot's address dies with the
            // object and a write through it would overwrite the REF cell the
            // promotion left there. The box is the storage from then on.
            if ($this->propMayHoldRef($pa->object, null, $pa->property) && $pa->type->kind === Type::KIND_CELL) {
                $bx = $this->ssa->allocReg();
                $out .= '  ' . $bx . ' = call ptr @__mir_ref_promote_slot(ptr ' . $g . ")\n";
                $g = $bx;
            }
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = ptrtoint ptr ' . $g . " to i64\n";
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($a->kind === Node::KIND_ARRAY_ACCESS) {
            $aa = $a;
            // An element a callee keeps a reference to is handed over as its
            // BOX ({@see \Compile\Mir\ArrayAccess_::$refStored}), the promotion a
            // `[&$a[$k]]` makes: the buffer address dies with the next insert. A
            // raw-elemented array cannot hold the box; its element address stays,
            // and the stored reference gets a copy ({@see EmitLlvmObjects::emitRefCell}).
            if ($aa->refStored) {
                $rel = $aa->array->type->element ?? null;
                $rek = $rel === null ? Type::KIND_UNKNOWN : $rel->kind;
                if ($rek === Type::KIND_CELL || $rek === Type::KIND_UNKNOWN) {
                    $bir = $this->elemRefBoxAddr($aa);
                    if ($bir !== null) { $this->rt->needsRefCells = true; return $bir; }
                }
            }
            // `&$c[]` references the element the append creates.
            $isAppend = $aa->index->kind === Node::KIND_NULL_CONST;
            $keyKind = $isAppend ? 'append' : $this->arrayElemKeyKind($aa->index);
            if ($keyKind === null || !$this->arrayElemAddressable($aa, $isAppend)) { return null; }
            // ptr to the cell holding the array (for COW write-back).
            $this->containerCloseIr = '';
            $out = $this->containerCellPtr($aa->array);
            $close = $this->containerCloseIr;
            $this->containerCloseIr = '';
            if ($out === null) { return null; }
            $slotPtr = $this->lastValue;
            $baseSlot = $slotPtr;
            // A `$GLOBALS`-viewed global cell holds the buffer BOXED
            // ({@see boxForViewSlot}); `__mir_array_ref_slot` reads and writes
            // a raw pointer, so it works on a scratch word that is unboxed
            // going in and re-boxed into the cell coming out. The element
            // address it hands back points into the buffer either way.
            $viewCell = $aa->array->kind === Node::KIND_LOAD_LOCAL
                && isset($this->locals->globalBacked[$aa->array->name])
                && $this->isGlobalsViewName($aa->array->name)
                ? $slotPtr : '';
            // An ERASED / cell base holds its array BOXED (a json_decode result):
            // the ref-slot helper wants the raw pointer, so it works on a scratch
            // word the payload is masked into. An erased local gets it back RAW
            // (what every other write to one leaves there), a cell local re-boxed.
            $baseK = $aa->array->type->kind;
            $erasedCell = $viewCell === '' && $aa->array->kind === Node::KIND_LOAD_LOCAL
                && ($baseK === Type::KIND_UNKNOWN || $baseK === Type::KIND_CELL) ? $slotPtr : '';
            if ($erasedCell !== '') {
                $w = $this->ssa->allocReg();
                $out .= '  ' . $w . ' = load i64, ptr ' . $erasedCell . "\n";
                $rawW = $this->ssa->allocReg();
                $out .= '  ' . $rawW . ' = and i64 ' . $w . ", 281474976710655\n";
                $scr = $this->ssa->allocReg();
                $out .= '  ' . $scr . " = alloca i64\n";
                $out .= '  store i64 ' . $rawW . ', ptr ' . $scr . "\n";
                $slotPtr = $scr;
            }
            if ($viewCell !== '') {
                $this->rt->needsTagged = true;
                $w = $this->ssa->allocReg();
                $out .= '  ' . $w . ' = load i64, ptr ' . $viewCell . "\n";
                $rawW = $this->ssa->allocReg();
                $out .= '  ' . $rawW . ' = and i64 ' . $w . ", 281474976710655\n";
                $scr = $this->ssa->allocReg();
                $out .= '  ' . $scr . " = alloca i64\n";
                $out .= '  store i64 ' . $rawW . ', ptr ' . $scr . "\n";
                $slotPtr = $scr;
            }
            $ep = $this->ssa->allocReg();
            if ($keyKind === 'append') {
                // The new element is null — a CELL null on a cell channel.
                $elK = $aa->type->kind;
                $nv = ($elK === Type::KIND_CELL || $elK === Type::KIND_UNKNOWN)
                    ? (string)\Compile\MemoryAbi::CELL_NULL : '0';
                $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot_append(ptr '
                      . $slotPtr . ', i64 ' . $nv . ")\n";
            } elseif ($keyKind === 'str') {
                $out .= $this->emitNode($aa->index);
                $out .= $this->coerceToPtr();
                $keyReg = $this->lastValue;
                $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot_str(ptr '
                      . $slotPtr . ', ptr ' . $keyReg . ")\n";
            } elseif ($keyKind === 'cell') {
                $this->rt->needsCellKey = true;
                $out .= $this->emitNode($aa->index);
                $out .= $this->coerceToI64();
                $keyReg = $this->lastValue;
                $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot_cell(ptr '
                      . $slotPtr . ', i64 ' . $keyReg . ")\n";
            } else {
                $out .= $this->emitNode($aa->index);
                $out .= $this->coerceToI64();
                $keyReg = $this->lastValue;
                $out .= '  ' . $ep . ' = call ptr @__mir_array_ref_slot(ptr '
                      . $slotPtr . ', i64 ' . $keyReg . ")\n";
            }
            if ($viewCell !== '') {
                $nw = $this->ssa->allocReg();
                $out .= '  ' . $nw . ' = load i64, ptr ' . $slotPtr . "\n";
                $np = $this->ssa->allocReg();
                $out .= '  ' . $np . ' = inttoptr i64 ' . $nw . " to ptr\n";
                $nb = $this->ssa->allocReg();
                $out .= '  ' . $nb . ' = call i64 @__manticore_box_array(ptr ' . $np . ")\n";
                $out .= '  store i64 ' . $nb . ', ptr ' . $viewCell . "\n";
            }
            if ($erasedCell !== '') {
                $nw = $this->ssa->allocReg();
                $out .= '  ' . $nw . ' = load i64, ptr ' . $slotPtr . "\n";
                if ($baseK === Type::KIND_CELL) {
                    $np = $this->ssa->allocReg();
                    $out .= '  ' . $np . ' = inttoptr i64 ' . $nw . " to ptr\n";
                    $nw = $this->ssa->allocReg();
                    $out .= '  ' . $nw . ' = call i64 @__manticore_box_array(ptr ' . $np . ")\n";
                }
                $out .= '  store i64 ' . $nw . ', ptr ' . $erasedCell . "\n";
            }
            // A CELL-typed element of a local base is encoded by the buffer's hint
            // (an erased `array` may hold a typed one): the by-ref call decodes it.
            if ($aa->array->kind === Node::KIND_LOAD_LOCAL && $a->type->kind === Type::KIND_CELL) {
                $this->refElemBase = $baseSlot;
            }
            // A cell element that is already a REF cell (`$r = &$a[$k]` earlier):
            // the storage is its box, so answer the box's value address. The slot
            // itself would let the callee overwrite the REF cell and detach `$r`.
            if (!$isAppend && $aa->type->kind === Type::KIND_CELL) {
                $rw = $this->ssa->allocReg();
                $out .= '  ' . $rw . ' = load i64, ptr ' . $ep . "\n";
                $rh = $this->ssa->allocReg();
                $out .= '  ' . $rh . ' = and i64 ' . $rw . ", -281474976710656\n";
                $rIs = $this->ssa->allocReg();
                $out .= '  ' . $rIs . ' = icmp eq i64 ' . $rh . ', ' . (string)(\Compile\MemoryAbi::CELL_REF_TAG_BITS) . "\n";
                $rb = $this->ssa->allocReg();
                $out .= '  ' . $rb . ' = and i64 ' . $rw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $rbp = $this->ssa->allocReg();
                $out .= '  ' . $rbp . ' = inttoptr i64 ' . $rb . " to ptr\n";
                $ep2 = $this->ssa->allocReg();
                $out .= '  ' . $ep2 . ' = select i1 ' . $rIs . ', ptr ' . $rbp . ', ptr ' . $ep . "\n";
                $ep = $ep2;
            }
            $out .= $close;
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = ptrtoint ptr ' . $ep . " to i64\n";
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        return null;
    }
}
