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
use Compile\Mir\NewDynObj;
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
use Compile\Mir\RefCell_;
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
use Compile\Mir\Box_;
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
 * Dispatch surface: one method per MIR node type.
 *
 * A node routes here through `accept()` — see {@see \Compile\Mir\EmitVisitor}.
 * Each method receives the CONCRETE node, so its fields are read directly.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmVisit
{
    public function visitIntConst(IntConst $n): string
    {
        $this->lastValue = (string)$n->value;
        $this->lastValueType = 'i64';
        return '';
    }

    public function visitFloatConst(FloatConst $n): string
    {
        $this->lastValue = $this->formatFloat($n->value);
        $this->lastValueType = 'double';
        return '';
    }

    public function visitStringConst(StringConst $n): string
    {
        return $this->emitStringConst($n);
    }

    public function visitBoolConst(BoolConst $n): string
    {
        $this->lastValue = $n->value ? '1' : '0';
        $this->lastValueType = 'i64';
        return '';
    }

    public function visitNullConst(NullConst $n): string
    {
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return '';
    }

    public function visitLoadLocal(LoadLocal $n): string
    {
        $out = $this->emitLoadLocal($n);
        // A container store takes this word without a count while the local
        // stays live: its +1, taken on the slot that still holds the word read.
        $mo = $n->ownShare;
        if ($mo === null) { return $out; }
        $slot = $this->ownOpSlot($mo);
        if ($slot === '') { return $out; }
        $sv = $this->lastValue;
        $st = $this->lastValueType;
        $out .= $this->ownRetainSlot($slot, $mo);
        $this->lastValue = $sv;
        $this->lastValueType = $st;
        return $out;
    }

    public function visitStoreLocal(StoreLocal $n): string
    {
        // A generator's frame word arrives holding the raw param and the creator's count on it; the entry store
        // that boxes it takes its own, so that one is given back. A by-ref captured param's box instead releases
        // its old value on the store — here the very word being stored, so it is counted once more first.
        $raw = '';
        $flavor = '';
        $boxFlavor = '';
        $v = $n->value;
        if ($v instanceof LoadLocal && $v->arriving) {
            if (isset($this->gen->unbound[$n->name])) {
                $flavor = $this->discardReleaseFlavor($v->type);
            } elseif (isset($this->locals->ownedBoxes[$n->name])) {
                $boxFlavor = $this->ownedBoxFlavor($n->name);
            }
        }
        $out = '';
        if ($flavor !== '' || $boxFlavor !== '') {
            $word = $this->ssa->allocReg();
            $at = $this->ssa->allocReg();
            $raw = $this->ssa->allocReg();
            $out = '  ' . $word . ' = load i64, ptr ' . $this->locals->slots[$n->name] . "\n"
                . '  ' . $at . ' = inttoptr i64 ' . $word . " to ptr\n"
                . '  ' . $raw . ' = load i64, ptr ' . $at . "\n";
        }
        if ($boxFlavor !== '') { $out .= $this->rcRetainReg($raw, $boxFlavor); }
        $out .= $this->emitStoreLocal($n);
        if ($flavor !== '') { $out .= $this->rcReleaseReg($raw, $flavor); }
        // A MIXED slot records which representation this store left in it —
        // the same answer the ownership plan read ({@see InsertMemoryOps::
        // slotStoredType}), so every later release drops what is really there.
        $flag = $this->frame->mixedFlagSlots[$n->name] ?? '';
        if ($flag !== '') {
            // 1 = anything but a raw rc pointer (a cell, a raw scalar); 0 / i + 1
            // = a raw pointer of the slot's raw flavor [0] / [i].
            $out .= '  store i64 ' . $this->mixedFlagCode($n->name, InsertMemoryOps::slotStoredType($n))
                . ', ptr ' . $flag . "\n";
        }
        $ff = $this->feCellFlags[$n->name] ?? '';
        if ($ff !== '') {
            $fk = InsertMemoryOps::slotStoredType($n)->kind;
            $isCell = $fk === Type::KIND_CELL || $fk === Type::KIND_UNKNOWN;
            // 1 = a cell; a raw value records its element-hint code so the
            // write-back can box it for a CELL buffer ({@see foreachWriteBackEncode}).
            $fc = $isCell ? 1 : ($this->elementHintCodeForType(InsertMemoryOps::slotStoredType($n)) ?? 0);
            if ($fc !== 0) { $this->feCellFlagSet[$n->name] = true; }
            $out .= '  store i64 ' . $fc . ', ptr ' . $ff . "\n";
        }
        $this->checkCellSink('store_local', $n->type, $n, $n->value);
        return $out;
    }

    public function visitAdd(Add $n): string
    {
        return $this->emitArith($n, $this->binLeft($n), $this->binRight($n), 'add', 'fadd');
    }

    public function visitSub(Sub $n): string
    {
        return $this->emitArith($n, $this->binLeft($n), $this->binRight($n), 'sub', 'fsub');
    }

    public function visitMul(Mul $n): string
    {
        return $this->emitArith($n, $this->binLeft($n), $this->binRight($n), 'mul', 'fmul');
    }

    public function visitDiv(Div $n): string
    {
        return $this->emitDiv($n);
    }

    public function visitMod(Mod $n): string
    {
        return $this->emitArith($n, $this->binLeft($n), $this->binRight($n), 'srem', 'frem');
    }

    public function visitBox(Box_ $n): string
    {
        return $this->emitNode($n->value) . $this->boxToCell($n->value->type);
    }

    public function visitNeg(Neg $n): string
    {
        return $this->emitNeg($n);
    }

    public function visitNot(Not_ $n): string
    {
        return $this->emitNot($n);
    }

    public function visitBitOp(BitOp $n): string
    {
        return $this->emitBitOp($n);
    }

    public function visitBitNot(BitNot_ $n): string
    {
        return $this->emitBitNot($n);
    }

    public function visitConcat(Concat $n): string
    {
        return $this->emitConcat($n);
    }

    public function visitEcho(Echo_ $n): string
    {
        return $this->emitEcho($n);
    }

    public function visitReturn(Return_ $n): string
    {
        // A sink box ({@see MaterializeBoxes::sinks}): this sink boxes by its own
        // representation, reading the typed value under it.
        $boxed = $n->value;
        if ($boxed !== null) { $n->value = MaterializeBoxes::unboxed($boxed); }
        $out = $this->emitReturn($n);
        // The return-sink cell guard. The slot is `$this->frame->returnType`:
        // NOT the source declaration but what the function actually returns
        // — NarrowReturns and the per-clone return-type adoption rewrite the
        // FunctionDef field in place, EmitLlvmModule seeds the frame from it,
        // its return-boxing decision consults it, and every caller reads the
        // same narrowed signature. A `mixed` declared and narrowed to `int`
        // returns a raw int by that agreed ABI; checking it against the
        // declaration (`Module::$declaredReturnTypes`) fabricated a
        // `raw->cell` violation at every narrowed return. A frame-less
        // synthesized body is a genuinely indeterminate destination — count
        // it `unchecked`.
        // A bare `return;` (`$n->value === null`) never assigns
        // `$this->lastValue` — `emitReturn`'s `$v === null` arm hands
        // `finishReturn` a literal ('0', or CELL_NULL for a closure/
        // trampoline) straight as the `ret` operand, bypassing lastValue
        // entirely. Checking provenance here would read whatever unrelated
        // register an earlier expression left behind and could fabricate a
        // phantom `raw->cell` violation, so a valueless return is skipped.
        if ($n->value === null) {
            $this->noteCellSinkStored('');
        } else {
            $rt = $this->frame !== null ? $this->frame->returnType : null;
            if ($rt !== null) {
                $this->checkCellSink('return', $rt, $n, $n->value);
            } else {
                $this->checkCellSinkUnchecked();
            }
        }
        if ($boxed !== null && $boxed->kind === Node::KIND_BOX) { $n->value = $boxed; }
        return $out;
    }

    public function visitCall(Call $n): string
    {
        return $this->emitCall($n);
    }

    public function visitBlock(Block $n): string
    {
        // Preserve the scalar fast path until the block has actually become
        // large. A statement-count threshold misses nested blocks with a few
        // expensive statements, while allocating a chunk array for every small
        // block regresses narrow-return code. Once the accumulated text crosses
        // 64 KiB, freeze that prefix as one chunk and stop copying it on every
        // subsequent statement; the final join is still one ordered boundary.
        $out = '';
        /** @var string[]|null $chunks */
        $chunks = null;
        // A VALUE block (a lowering's `Block([...], T)` standing for an expression)
        // answers its last statement: that value is the block's result, not a
        // discarded one. Dropping it here freed a `Class::$name()` result before
        // the assignment stored it. The block's own consumer owns it now — and a
        // value block in statement position is dropped by {@see
        // emitDiscardedCallRelease}, which looks through to that statement.
        $last = \count($n->stmts) - 1;
        $isValue = $n->type->kind !== Type::KIND_VOID;
        foreach ($n->stmts as $i => $s) {
            $fragment = $this->emitNoDiscardWarn($s);
            $fragment .= $this->emitNode($s);
            if (!$isValue || $i !== $last) {
                $fragment .= $this->emitDiscardedCallRelease($s);
            }
            if (!$isValue) { $fragment .= $this->liveByRefSyncIr($s); }
            if ($chunks === null) {
                $out .= $fragment;
                if (\strlen($out) >= 65536) {
                    $chunks = [$out];
                    $out = '';
                }
            } else {
                $chunks[] = $fragment;
            }
        }
        if ($chunks !== null) {
            $chunks[] = $out;
            $out = \implode('', $chunks);
            unset($chunks);
        }
        return $out;
    }

    public function visitMemoryOp(MemoryOp_ $n): string
    {
        return $this->emitMemoryOp($n);
    }

    public function visitSpaceship(\Compile\Mir\Spaceship $n): string
    {
        return $this->emitSpaceship($n);
    }

    public function visitCmp(Cmp $n): string
    {
        return $this->emitCmp($n);
    }

    public function visitIf(If_ $n): string
    {
        return $this->emitIf($n);
    }

    public function visitWhile(While_ $n): string
    {
        return $this->emitWhile($n);
    }

    public function visitIncDec(IncDec $n): string
    {
        return $this->emitIncDec($n);
    }

    public function visitCaughtValue(\Compile\Mir\CaughtValue_ $n): string
    {
        return $this->emitCaughtValue();
    }

    public function visitStaticProp(StaticProp_ $n): string
    {
        return $this->emitStaticProp($n);
    }

    public function visitStoreStaticProp(StoreStaticProp_ $n): string
    {
        $boxed = $n->value;
        $n->value = MaterializeBoxes::unboxed($boxed);
        $out = $this->emitStoreStaticProp($n);
        // `$n->type` is the ASSIGNED VALUE's type here (InferNodes::
        // inferStoreStaticProp overwrites it every store) — the property's
        // DECLARED type rides `$n->declared` instead, and only that field is
        // the sink to check. `declared` is null for a store InferTypes never
        // seeded one for (e.g. `unset($GLOBALS['x'])`'s NullConst store); count
        // it `unchecked` rather than guess or skip silently.
        if ($n->declared !== null) {
            $this->checkCellSink('store_static_prop', $n->declared, $n, $n->value);
        } else {
            $this->checkCellSinkUnchecked();
        }
        if ($boxed->kind === Node::KIND_BOX) { $n->value = $boxed; }
        return $out;
    }

    public function visitStaticLocalDecl(StaticLocalDecl_ $n): string
    {
        return $this->emitStaticLocalDecl($n);
    }

    public function visitThrow(Throw_ $n): string
    {
        return $this->emitThrow($n);
    }

    public function visitYield(Yield_ $n): string
    {
        return $this->emitYield($n);
    }

    public function visitTryCatch(TryCatch_ $n): string
    {
        return $this->emitTryCatch($n);
    }

    public function visitRefAlias(RefAlias_ $n): string
    {
        return $this->emitRefAlias($n);
    }

    public function visitRefBind(RefBind_ $n): string
    {
        return $this->emitRefBind($n);
    }

    public function visitRefAddr(RefAddr_ $n): string
    {
        return $this->emitRefAddr($n);
    }

    public function visitRefCell(RefCell_ $n): string
    {
        return $this->emitRefCell($n);
    }

    public function visitGoto(Goto_ $n): string
    {
        return $this->emitFinallysLeaving($this->cf->finallysLeftByGoto($n->label))
             . '  br label %' . $this->ssa->userLabel($n->label) . "\n" . $this->emitDeadLabel();
    }

    public function visitLabel(Label_ $n): string
    {
        $l = $this->ssa->userLabel($n->name);
        return '  br label %' . $l . "\n" . $l . ":\n";
    }

    public function visitClassName(ClassName_ $n): string
    {
        return $this->emitClassName($n);
    }

    public function visitIsset(Isset_ $n): string
    {
        return $this->emitIsset($n);
    }

    public function visitUnset(Unset_ $n): string
    {
        return $this->emitUnset($n);
    }

    public function visitClosure(Closure_ $n): string
    {
        return $this->emitClosure($n);
    }

    public function visitInvoke(Invoke_ $n): string
    {
        return $this->emitInvoke($n);
    }

    public function visitNullCoalesce(NullCoalesce_ $n): string
    {
        return $this->emitNullCoalesce($n);
    }

    public function visitInstanceof(Instanceof_ $n): string
    {
        return $this->emitInstanceof($n);
    }

    public function visitCast(Cast $n): string
    {
        return $this->emitCast($n);
    }

    public function visitTernary(Ternary $n): string
    {
        $then = $n->then;
        $else = $n->else_;
        if ($then !== null) { $n->then = MaterializeBoxes::unboxed($then); }
        $n->else_ = MaterializeBoxes::unboxed($else);
        $out = $this->emitTernary($n);
        if ($then !== null && $then->kind === Node::KIND_BOX) { $n->then = $then; }
        if ($else->kind === Node::KIND_BOX) { $n->else_ = $else; }
        return $out;
    }

    public function visitSwitch(Switch_ $n): string
    {
        return $this->emitSwitch($n);
    }

    public function visitMatch(Match_ $n): string
    {
        /** @var Node[] $bodies */
        $bodies = [];
        foreach ($n->arms as $i => $arm) {
            $bodies[$i] = $arm->body;
            $arm->body = MaterializeBoxes::unboxed($arm->body);
        }
        $out = $this->emitMatch($n);
        foreach ($n->arms as $i => $arm) {
            if ($bodies[$i]->kind === Node::KIND_BOX) { $arm->body = $bodies[$i]; }
        }
        return $out;
    }

    public function visitForeach(Foreach_ $n): string
    {
        return $this->emitForeach($n);
    }

    public function visitFor(For_ $n): string
    {
        return $this->emitFor($n);
    }

    public function visitDoWhile(DoWhile_ $n): string
    {
        return $this->emitDoWhile($n);
    }

    // A `break`/`continue` runs every finally it leaves, then leaves every
    // IteratorAggregate foreach strictly inside its target.
    public function visitBreak(Break_ $n): string
    {
        return $this->emitFinallysLeaving($this->cf->finallysLeftByLevel($n->level))
             . $this->releaseAggItersLeftBy($n->level)
             . '  br label %' . $this->cf->breakTarget($n->level) . "\n" . $this->emitDeadLabel();
    }

    public function visitContinue(Continue_ $n): string
    {
        return $this->emitFinallysLeaving($this->cf->finallysLeftByLevel($n->level))
             . $this->releaseAggItersLeftBy($n->level)
             . '  br label %' . $this->cf->continueTarget($n->level) . "\n" . $this->emitDeadLabel();
    }

    public function visitArrayLit(ArrayLit $n): string
    {
        /** @var Node[] $boxed */
        $boxed = [];
        foreach ($n->elements as $i => $el) {
            $boxed[$i] = $el->value;
            $el->value = MaterializeBoxes::unboxed($el->value);
        }
        $out = $this->emitArrayLit($n);
        foreach ($n->elements as $i => $el) {
            if ($boxed[$i]->kind === Node::KIND_BOX) { $el->value = $boxed[$i]; }
        }
        return $out;
    }

    public function visitArrayAccess(ArrayAccess_ $n): string
    {
        return $this->emitArrayAccess($n);
    }

    public function visitSpread(Spread_ $n): string
    {
        // No emit arm: a Spread_ is consumed by its parent node, never emitted
        // on its own (the old chain fell through to an empty string here).
        return '';
    }

    public function visitStoreElement(StoreElement $n): string
    {
        $boxed = $n->value;
        $n->value = MaterializeBoxes::unboxed($boxed);
        $out = $this->emitStoreElement($n);
        // `$n->type` is the STORED VALUE's type (InferNodes::inferStoreElement
        // always sets it to `$vt`) — the destination SLOT is the container's
        // ELEMENT type, which lives on the array child's own inferred type
        // (`$n->array->type->element`), not on this node. Null (an erased/
        // unknown container, or a vec with no element inferred yet) means
        // the slot type is genuinely indeterminate — count it `unchecked`
        // rather than guess. This does not replicate `storeElemBoxesValue`'s
        // KIND_CELL-base / erased-value fallback arms (that predicate is a
        // heuristic, not a field); those stores land in `unchecked` here too.
        $elemT = $n->array->type->element;
        if ($elemT !== null) {
            $this->checkCellSink('store_element', $elemT, $n, $n->value);
        } else {
            $this->checkCellSinkUnchecked();
        }
        if ($boxed->kind === Node::KIND_BOX) { $n->value = $boxed; }
        return $out;
    }

    public function visitNewDynObj(NewDynObj $n): string
    {
        return $this->emitNewDynObj($n);
    }

    public function visitNewObj(NewObj $n): string
    {
        return $this->emitNewObj($n);
    }

    public function visitPropertyAccess(PropertyAccess_ $n): string
    {
        return $this->emitPropertyAccess($n);
    }

    public function visitClone(Clone_ $n): string
    {
        return $this->emitClone($n);
    }

    public function visitDynProp(DynProp_ $n): string
    {
        return $this->emitDynProp($n);
    }

    public function visitStoreDynProp(StoreDynProp_ $n): string
    {
        $out = $this->emitStoreDynProp($n);
        // `$n->type` is the ASSIGNED VALUE's type (InferNodes::
        // inferStoreDynProp always sets it to `$vt`), not the destination
        // slot's. Unlike StoreProperty the property NAME here is a runtime
        // `Node` (`$n->name`), not a compile-time string, so the destination
        // is genuinely one of N candidate slots picked by a strcmp chain at
        // emission time (emitStoreDynPropDispatch /
        // emitErasedStoreDynPropDispatch) with a bag fallback — no single
        // field or table lookup answers "the slot type" the way `$declared`
        // does for StoreStaticProp_ or the class property table does for
        // StoreProperty. Never guess it and never skip it silently: count it
        // `unchecked`, ruled the same as every other indeterminate-slot sink.
        $this->checkCellSinkUnchecked();
        return $out;
    }

    public function visitStoreProperty(StoreProperty $n): string
    {
        $boxed = $n->value;
        $n->value = MaterializeBoxes::unboxed($boxed);
        $out = $this->emitStoreProperty($n);
        // `$n->type` is the ASSIGNED VALUE's type (InferNodes::
        // inferStoreProperty always sets it to `$vt`) — the destination
        // slot's DECLARED type is not carried on this node at all (unlike
        // StoreStaticProp_'s `$declared`), but the property NAME is a
        // compile-time string here, so the class table already the emitter
        // itself reads (`$this->classes`) answers it directly for a
        // statically-known receiver class. An erased/union/cell receiver, or
        // an undeclared (bag) property, has no single declared type — count
        // those `unchecked` rather than replicate emitStoreProperty's
        // readonly/hook/bag dispatch as a resolver.
        $cls = $n->object->type->kind === \Compile\Mir\Type::KIND_OBJ
            ? ($n->object->type->class ?? '')
            : '';
        $pt = ($cls !== '' && isset($this->classes[$cls]))
            ? ($this->classes[$cls]->propertyTypes[$n->property] ?? null)
            : null;
        if ($pt !== null) {
            $this->checkCellSink('store_property', $pt, $n, $n->value);
        } else {
            $this->checkCellSinkUnchecked();
        }
        if ($boxed->kind === Node::KIND_BOX) { $n->value = $boxed; }
        return $out;
    }

    public function visitMethodCall(MethodCall_ $n): string
    {
        return $this->emitMethodCall($n);
    }

    public function visitStaticCall(StaticCall_ $n): string
    {
        return $this->emitStaticCall($n);
    }
}
