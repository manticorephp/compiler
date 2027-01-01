<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\EnumDef;
use Compile\Mir\Add;
use Compile\Mir\AliasOwn;
use Compile\Mir\Box_;
use Compile\Mir\BoolConst;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Div;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\Mod;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Ownership;
use Compile\Mir\Return_;
use Compile\Mir\Spaceship;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Ternary;
use Compile\Mir\Type;

/**
 * Cells for {@see Lower} (docs/design/native/cells.md): kind `c` = one NaN-boxed word in an X vreg.
 * {@see cellOf} is the one door from a typed value into a cell (by its static kind); every other cell
 * comes from a `c` param / call result / local, an element or property slot, or a {@see CellRuntime}
 * helper — {@see CellVerify} checks it. Inline fast paths cover two inline ints (`+ - *`, ordering);
 * everything else calls the helper, which never sees a boxed typed operand (operand kinds ride in
 * `mode`). Ownership is the plan's: a fresh cell temp ({@see Ownership::tempCellOwned}) and an int box
 * (a counted BIGINT past 48 bits) are dropped by their read-only consumer; a store co-owns a borrowed
 * payload; a return takes {@see Ownership::returnRetain}'s +1.
 */
trait LowerCells
{
    /** @var array<int, string> call-arg vreg → release kind ('c' cell, 's' string, 'a', 'o') of what it owns */
    private array $cellArgRel = [];
    /** @var array<int, int> call-arg vreg → the vreg that release acts on (a boxed string's raw pointer) */
    private array $cellArgRaw = [];

    private function cellMark(int $v): int
    {
        $this->f->cellVregs[$v] = true;
        return $v;
    }

    private function cellConst(int $word): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('const', $d, [], $word));
        return $d;
    }

    private static function intHdr(): int
    {
        return MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) >> MemoryAbi::CELL_TAG_SHIFT;
    }

    private static function isNull(Node $n): bool
    {
        return $n->kind === Node::KIND_NULL_CONST;
    }

    /** A numeric cell whose atoms rule out null, bool and other (int|float only). */
    private static function intOrFloat(Type $t): bool
    {
        if ($t->kind === Type::KIND_INT || $t->kind === Type::KIND_FLOAT) {
            return true;
        }
        return $t->isNumericCell() && !$t->numericMay(Type::NUM_NULL | Type::NUM_BOOL | Type::NUM_OTHER);
    }

    // ── boxing: the one door ──────────────────────────────────────────

    /** `$n` as a cell vreg: a cell as is, a typed value boxed by its static kind (a string / array / object payload borrowed). */
    private function cellOf(Node $n): int
    {
        return $this->boxNode($n)[0];
    }

    /**
     * Box `$n`: [cell, raw] — `raw` the typed value under it (-1 for a cell or null). An int that leaves
     * 48 bits boxes into a fresh counted BIGINT.
     * @return int[]
     */
    private function boxNode(Node $n): array
    {
        if ($n instanceof Box_) {
            return $this->boxNode($n->value);
        }
        if (self::isNull($n)) {
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        if ($n instanceof \Compile\Mir\Block && \count($n->stmts) > 0) {
            // an arm that is a statement list yielding its last (`self::$c[$k] ??= f() + g()` hoists the operand into a `__lv_` temp):
            // the value is the last node's, boxed by its own type, not by the list's
            $last = \count($n->stmts) - 1;
            for ($i = 0; $i < $last; $i++) {
                $this->stmt($n->stmts[$i]);
            }
            return $this->boxNode($n->stmts[$last]);
        }
        if ($n instanceof \Compile\Mir\Ternary && self::enumOf($n->type) !== null && (self::isNull($n->else_) || ($n->then !== null && self::isNull($n->then)))) {
            // `$k === null ? null : $a[$k]` of an enum (the front end gives a null arm the other arm's type): natively a case is
            // its ordinal, which cannot say null, so the conditional is lowered as the cell its consumer boxes it into
            $t = clone $n;
            $t->type = Type::cell();
            return [$this->expr($t), -1];
        }
        if ($n->type->kind === Type::KIND_NULL && ($n instanceof \Compile\Mir\StoreStaticProp_ || $n instanceof StoreLocal || $n instanceof \Compile\Mir\StoreProperty || $n instanceof \Compile\Mir\StoreElement
            || $n instanceof \Compile\Mir\Call || $n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\StaticCall_)) {
            // an assignment of null used as a value (`fn () => self::$f = null`), a call the front end typed null (every
            // return a bare null): the node for its effects, then its null
            $this->stmt($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        if ($n instanceof \Compile\Mir\NullCoalesce_ || $n instanceof \Compile\Mir\Isset_) {
            $mark = \count($this->tmpV);
            $held = $this->keysFirst($n);
            if ($held !== []) {
                $r = $this->boxNode($n);
                $this->keysDone($held, $mark);
                return $r;
            }
        }
        $k = self::kind($n->type);
        if ($k === '' && $n instanceof LoadLocal && ($this->localKind[$n->name] ?? '') === 'c' && $n->type->kind === Type::KIND_UNKNOWN) {
            // an erased read of a cell local (a loop variable bound to an erased list's element): the cell
            $n = new LoadLocal($n->name, Type::cell());
            $k = 'c';
        }
        if ($k === 'c' && $n instanceof LoadLocal && isset($this->locals[$n->name]) && \in_array($this->localKind[$n->name] ?? '', ['i', 's'], true)) {
            // a loop variable read after the loop, merged with "unset" into a cell by the front end: the local holds its typed value
            return $this->boxNode(new LoadLocal($n->name, $this->localKind[$n->name] === 'i' ? Type::int_() : Type::string_()));
        }
        if ($n instanceof \Compile\Mir\PropertyAccess_ && $k !== 'c' && $k !== '' && $this->polyProp($n->object->type, $n->property, '__get') && !$this->freshObj($n->object)) {
            // a property only some subclasses declare: the class switch boxes the slot (null quietly under `??`)
            $c = $this->cellPropRead(new \Compile\Mir\PropertyAccess_($n->object, $n->property, Type::cell()));
            if ($this->cellOwned($n)) {
                // the consumer drops what an int-typed node boxes
                $this->cellRetain($c);
            }
            return [$c, -1];
        }
        if ($k === 'c' || ($n instanceof \Compile\Mir\MethodCall_ && $n->type->kind === Type::KIND_UNKNOWN)) {
            // an untyped method result (`mixed` with no live implementor to narrow it) is a cell
            return [$this->cellMark($this->expr($n)), -1];
        }
        if ($n->type->kind === Type::KIND_VOID && ($n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\Call || $n instanceof \Compile\Mir\StaticCall_)) {
            // a call of a void function used as a value (`fn() => $o->close()`): php's null, after the call
            $this->expr($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        $en = self::enumOf($n->type);
        if ($en !== null) {
            return [$this->boxPayload($this->enumCase($en, $this->expr($n)), MemoryAbi::CELL_TAG_OBJ), -1];
        }
        if ($n instanceof \Compile\Mir\Call && $n->type->kind === Type::KIND_UNKNOWN && isset($this->callees[$n->function])
            && $this->callees[$n->function]->returnType->kind === Type::KIND_UNKNOWN && !$this->bodyReturns($this->callees[$n->function])) {
            // an untyped function that returns nothing (a reflection trampoline's `return f(...)`): null
            $this->expr($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        if ($n instanceof StaticCall_ && $n->type->kind === Type::KIND_UNKNOWN && !$n->lateStatic && $this->ct->has($n->class)
            && $this->ct->resolve($n->class, $n->method) !== '') {
            // the same for a static method (`return Svc::d()` in a reflection trampoline)
            $sfd = $this->callees[$this->ct->methodFn($n->class, $n->method, $n->staticClass)] ?? null;
            if ($sfd !== null && $sfd->returnType->kind === Type::KIND_UNKNOWN && !$sfd->isGenerator && !$this->bodyReturns($sfd)) {
                $this->expr($n);
                return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
            }
        }
        if ($n instanceof IntConst && $n->type->kind === Type::KIND_BOOL) {
            // a folded bool (`is_callable('f')` → `int_const 1 : bool`)
            return [$this->cellConst(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL) | ($n->value !== 0 ? 1 : 0)), -1];
        }
        if ($n instanceof IntConst && self::fits48($n->value)) {
            return [$this->cellConst(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) | ($n->value & MemoryAbi::CELL_PAYLOAD_MASK)), -1];
        }
        if ($n instanceof BoolConst) {
            return [$this->cellConst(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL) | ($n->value ? 1 : 0)), -1];
        }
        if ($k === 'f') {
            if ($n instanceof \Compile\Mir\FloatConst) {
                return [$this->cellConst(CellRuntime::floatWord($n->value)), -1];
            }
            return [$this->boxFloat($this->asF($n)), -1];
        }
        if ($n instanceof \Compile\Mir\NullCoalesce_ && $k === 'a' && self::isNull($n->right) && $n->left instanceof \Compile\Mir\ArrayAccess_
            && self::kind($n->left->type) === 'a' && self::kind($n->left->array->type) === 'a' && !$this->freshArr($n->left->array)) {
            // `$a[$k] ?? null` into a cell: native `[]` is the null pointer, so the absent arm must box to null here
            return [$this->coalesceObj($n, $n->left, true), -1];
        }
        if ($n->type->kind === Type::KIND_ARRAY && self::enumElems($n->type)) {
            // a typed enum array holds ordinals under an INT hint: a fresh one converts to the case singletons
            $en = $n->type->element === null ? null : self::enumOf($n->type->element);
            $inner = $n->type->element;
            $nested = $en === null && $inner !== null && $inner->kind === Type::KIND_ARRAY && $inner->element !== null && self::enumOf($inner->element) !== null;
            if ($nested) {
                $en = self::enumOf($inner->element);
            }
            if ($en === null) {
                // ponytail: an enum array three levels down stays refused
                $this->reject('enum array into a cell', $n->type->toString());
            }
            $this->usedEnums[$en->name] = true;
            $fresh = $this->freshArr(self::under($n));
            $src = $this->expr($n);
            if (!$fresh) {
                // a borrowed one: the copy is the site's, held until the statement runs again or the frame ends
                $this->call(ArrayRuntime::RETAIN, [$src], '');
            }
            $a = $this->call($nested ? ArrayRuntime::ENUM_CELLS2 : ArrayRuntime::ENUM_CELLS, [$src, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
            $c = $this->boxTyped($a, Type::vec(Type::cell()))[0];
            if (!$fresh) {
                $this->holdCellResult($c);
            }
            return [$c, $a];
        }
        if ($n instanceof \Compile\Mir\Throw_ || $n->type->kind === Type::KIND_VOID) {
            // a throw expression as a value (`$this->p ??= $ok ? new C() : throw new E()`): it raises, what follows is dead;
            // another void value (a store of one) is php's null
            $this->expr($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        if ($n instanceof \Compile\Mir\ArrayAccess_ && $n->type->kind === Type::KIND_UNKNOWN && $k === '' && self::cellElems($n->array->type)) {
            // an element of an erased-element array the front end left untyped (`f($maps[$k])`): the cell element, a borrow
            $nc = clone $n;
            $nc->type = Type::cell();
            return [$this->cellMark($this->expr($nc)), -1];
        }
        if ($n instanceof Ternary && $n->type->kind === Type::KIND_UNKNOWN && $k === '') {
            // a conditional the front end left untyped (`$v = is_array($v) ? array_map(...) : $cls::make($v)`): the cell ternary,
            // owned as an untyped call's result is (a borrowed one is retained)
            $c = $this->cellTernary($n);
            if (isset($this->own->borrowedConds[\spl_object_id($n)]) || !$this->own->condOwnedTemp($n)) {
                $this->cellRetain($c);
            }
            return [$this->cellMark($c), -1];
        }
        if ($n instanceof \Compile\Mir\StaticCall_ && $k === '' && $this->abstractMethod($n->class, $n->method) !== '') {
            // an abstract method called statically (php's Error, raised by the call): the value is never read
            $this->expr($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), -1];
        }
        return $this->boxTyped($this->expr($n), $n->type) ?? $this->rejectNode($n);
    }

    /**
     * Box value vreg `$v` of static type `$t` ({@see boxNode}'s tail): [cell, raw], a payload borrowed; null for a
     * class no cell takes (an enum's ordinal).
     * @return int[]|null
     */
    private function boxTyped(int $v, Type $t): ?array
    {
        $tk = $t->kind;
        $k = self::kind($t);
        if ($k === 'c') {
            return [$v, -1];
        }
        if ($k === 'f') {
            return [$this->boxFloat($v), -1];
        }
        if (self::enumOf($t) !== null) {
            return null;
        }
        if ($tk === Type::KIND_INT || ($tk === Type::KIND_OBJ && $t->class === 'Ffi\\Ptr')) {
            return [$this->boxInt($v), $v];
        }
        if ($tk === Type::KIND_BOOL) {
            return [$this->boxPayload($v, MemoryAbi::CELL_TAG_BOOL), $v];
        }
        if ($tk === Type::KIND_STRING) {
            // a `?string` slot holding null (Runtime::NULL_STR, or a never-written 0) boxes to CELL_NULL
            $d = $this->boxPayload($v, MemoryAbi::CELL_TAG_PTR);
            $nb = $this->f->newBlock();
            $join = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $nb->id, $chk->id));
            $this->start($chk);
            $this->emit(new LirOp('cbr', -1, [$v, $this->nullStr()], 0, false, '', 'eq', $nb->id, $join->id));
            $this->start($nb);
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            $this->start($join);
            return [$d, $v];
        }
        if ($tk === Type::KIND_ARRAY) {
            // native `[]` is NULL: an ARRAY cell with payload 0 is the empty array (cells.md lead decision 2)
            return [$this->boxPayload($v, MemoryAbi::CELL_TAG_ARRAY), $v];
        }
        if ($tk === Type::KIND_OBJ || $tk === Type::KIND_UNION) {
            // a `?C` value holding null (the front end types it `obj<C>`) boxes to CELL_NULL
            $d = $this->boxPayload($v, MemoryAbi::CELL_TAG_OBJ, true);
            $nb = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $nb->id, $join->id));
            $this->start($nb);
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            $this->start($join);
            return [$d, $v];
        }
        return null;
    }

    /** The value under a materialized box. */
    private static function under(Node $n): Node
    {
        return $n instanceof Box_ ? $n->value : $n;
    }

    private static function fits48(int $v): bool
    {
        return $v >= -(1 << 47) && $v < (1 << 47);
    }

    private function boxPayload(int $v, int $tag, bool $nullFixed = false): int
    {
        if ($tag === MemoryAbi::CELL_TAG_OBJ && !$nullFixed && Program::$check && $this->rt !== null) {
            $this->nullObjGuard($v, 'null object pointer boxed into an object cell (boxPayload)');
        }
        $m = $this->f->newVreg();
        $this->emit(new LirOp('const', $m, [], MemoryAbi::CELL_PAYLOAD_MASK));
        $p = $this->alu('and', $v, $m);
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], MemoryAbi::cellHeader($tag)));
        $d = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('orr', $d, [$p, $h]));
        return $d;
    }

    /** NBE_CHECK: trap (naming the site) when object pointer `$v` is 0 where an object cell is about to be made. */
    private function nullObjGuard(int $v, string $msg): void
    {
        $sym = 'nrt_chk_' . \substr(\md5($msg), 0, 10);
        $this->data[$sym] = $msg . "\0";
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $bad->id, $ok->id));
        $this->start($bad);
        $m = $this->f->newVreg();
        $this->emit(new LirOp('adr', $m, [], 0, false, $sym));
        $this->emit(new LirOp('call', -1, [$m], 0, false, Runtime::CHECK_FAIL));
        $this->emit(new LirOp('trap'));
        $this->start($ok);
    }

    /** Box int `$v`: the inline 48-bit form, a `box_big` call in a cold block past it. */
    private function boxInt(int $v): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $big = $this->f->newBlock();
        $fit = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->sext48($v), $v], 0, false, '', 'ne', $big->id, $fit->id));
        $this->start($fit);
        $m = $this->f->newVreg();
        $this->emit(new LirOp('const', $m, [], MemoryAbi::CELL_PAYLOAD_MASK));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT)));
        $this->emit(new LirOp('orr', $d, [$this->alu('and', $v, $m), $h]));
        $saved = $this->enterCold($big);
        $this->emit(new LirOp('call', $d, [$v], 0, false, CellRuntime::BOX_BIG));
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        return $d;
    }

    /**
     * Box the double `$fv`: its own bits are the cell word unless it is a NaN (canonical form) or its top 16
     * bits are 0 (a denormal, tagged) — those two go to {@see CellRuntime::BOX_F} in a cold block.
     */
    private function boxFloat(int $fv): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $x = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('fbits', $x, [$fv]));
        $cold = $this->f->newBlock();
        $notNan = $this->f->newBlock();
        $plain = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$fv, $fv], 0, false, '', 'vs', $cold->id, $notNan->id));
        $this->start($notNan);
        $top = $this->f->newVreg();
        $this->emit(new LirOp('lsri', $top, [$x], 48));
        $this->emit(new LirOp('cbr', -1, [$top], 0, true, '', 'eq', $cold->id, $plain->id));
        $this->start($plain);
        $this->emit(new LirOp('mov', $d, [$x]));
        $saved = $this->enterCold($cold);
        $this->emit(new LirOp('mov', $d, [$this->call(CellRuntime::BOX_F, [$fv], 'c')]));
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        return $d;
    }

    private function sext48(int $v): int
    {
        $s = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $s, [$v], 16));
        $d = $this->f->newVreg();
        $this->emit(new LirOp('asri', $d, [$s], 16));
        return $d;
    }

    /**
     * Does the cell `boxNode($n)` made hand its read-only consumer a +1 to drop: a fresh cell temp, or an
     * int box (a BIGINT past 48 bits)?
     */
    private function cellOwned(Node $n): bool
    {
        if ($n instanceof Box_) {
            return $this->cellOwned($n->value);
        }
        if ($n->type->kind === Type::KIND_INT) {
            return !($n instanceof IntConst && self::fits48($n->value));
        }
        return $n->type->kind === Type::KIND_CELL && ($this->own->tempCellOwned($n, false) || self::toCell($n));
    }

    private function cellDrop(int $c): void
    {
        $this->cellRc($c, CellRuntime::DROP);
    }

    private function cellRetain(int $c): void
    {
        $this->cellRc($c, CellRuntime::RETAIN);
    }

    /**
     * rc step of cell `$c`: only a heap tag (string, BIGINT, array, object, REF: header >= the PTR one) calls
     * the helper, in a cold block; an inline INT / bool / null / double (the hot cases) costs one compare.
     */
    private function cellRc(int $c, string $sym): void
    {
        $do = $this->f->newBlock();
        $skip = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR))], 0, false, '', 'hs', $do->id, $skip->id));
        $saved = $this->enterCold($do);
        $this->call($sym, [$c], '');
        $this->br($skip);
        $this->cur = $saved;
        $this->start($skip);
    }

    /**
     * Retain what a cell slot boxing `$v` must co-own (the slot's drop pairs with it): a borrowed
     * cell by its tag, a borrowed string payload; fresh producers and scalars move in.
     */
    private function cellCoOwn(Node $v, int $c, int $raw): void
    {
        if ($v instanceof Box_) {
            $v = $v->value;
        }
        $k = $v->type->kind;
        if ($k === Type::KIND_CELL) {
            if (!$this->cellFresh($v)) {
                $this->cellRetain($c);
            }
        } elseif ($raw < 0) {
            // no payload under the box: an enum case's singleton (immortal), or a property only some subclasses declare
            // (`$n->right` over a `Node`), boxed by the class switch ({@see boxNode}): a borrowed cell
            if ($v instanceof \Compile\Mir\PropertyAccess_ && !$this->cellOwned($v)) {
                $this->cellRetain($c);
            }
        } elseif ($k === Type::KIND_STRING && !$this->own->tempStrOwned($v) && !($v instanceof StringConst)) {
            $this->call(Runtime::RETAIN, [$raw], '');
        } elseif ($k === Type::KIND_ARRAY && !$this->freshArr($v)) {
            $this->call(ArrayRuntime::RETAIN, [$raw], '');
        } elseif (($k === Type::KIND_OBJ || $k === Type::KIND_UNION) && !$this->freshObj($v)) {
            $this->call(ObjectRuntime::RETAIN, [$raw], '');
        }
    }

    /** The value class a typed operand boxed for a read-only use releases afterwards ('' none): a fresh string / array / object. */
    private function rawRel(Node $v): string
    {
        $v = self::under($v);
        $k = $v->type->kind;
        if ($k === Type::KIND_STRING && $this->freshStr($v)) {
            return 's';
        }
        if ($k === Type::KIND_ARRAY && $this->freshArr($v)) {
            return 'a';
        }
        if (($k === Type::KIND_OBJ || $k === Type::KIND_UNION) && $this->freshObj($v)) {
            return 'o';
        }
        return '';
    }

    /**
     * A sink box's planned +1 (`box.retain=<flavor>`): on the typed payload under it, or — the boxed value a cell after
     * all (`MirFixups` re-typed a null-or-array local after the plan was made; a property only some subclasses declare,
     * boxed by the class switch, {@see boxNode}) — on the cell itself.
     */
    private function boxSinkRetain(Box_ $b, int $c, int $raw): void
    {
        if ($raw >= 0) {
            $this->retainFlavor($b->retain, $raw, $b->value);
        } elseif ($b->retain !== '' && (self::kind(self::under($b->value)->type) === 'c' || self::under($b->value) instanceof \Compile\Mir\PropertyAccess_)) {
            $this->cellRetain($c);
        }
    }

    /** A cell slot (array element) takes `$v`: boxed, the slot co-owning what it holds. */
    private function cellElemWord(Node $v): int
    {
        if ($v instanceof \Compile\Mir\RefCell_) {
            // a fresh REF cell: it carries the count it took on its box
            return $this->refCellExpr($v);
        }
        [$c, $raw] = $this->boxNode($v);
        if ($v instanceof Box_) {
            // a sink box: the plan named the payload's co-owner retain
            $this->boxSinkRetain($v, $c, $raw);
        } elseif (self::kind($v->type) === 'c') {
            if (!$this->cellFresh($v)) {
                $this->cellRetain($c);
            }
        } else {
            $this->cellCoOwn($v, $c, $raw);
        }
        return $c;
    }

    /** {@see StdRuntime::ELEM_CELL} of element word `$w` under buffer flags `$fl`: a borrow, whatever the buffer holds. */
    private function elemCellRead(int $w, int $fl): int
    {
        $c = $this->call(StdRuntime::ELEM_CELL, [$w, $fl], 'c');
        $this->holdMintedElem($c, $fl);
        return $c;
    }

    /** An int past 48 bits out of a raw int buffer is a fresh counted box, not a borrow: held by the site, or it leaks. */
    private function holdMintedElem(int $c, int $fl, int $cellBase = -1): void
    {
        $big = $this->f->newBlock();
        $done = $this->f->newBlock();
        $tag = $this->alu('and', $c, $this->kInt(~MemoryAbi::CELL_PAYLOAD_MASK));
        $this->emit(new LirOp('cbr', -1, [$tag, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BIGINT))], 0, false, '', 'eq', $big->id, $done->id));
        $saved = $this->enterCold($big);
        $hold = $this->f->newBlock();
        if ($cellBase >= 0) {
            // only an array base answers a BIGINT: its flags, read where one turned up
            $fl = $this->ldw($this->aluK('andi', $cellBase, MemoryAbi::CELL_PAYLOAD_MASK), MemoryAbi::ARRAY_FLAGS_OFFSET);
        }
        // a cell buffer's own box stays the buffer's
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $fl, MemoryAbi::ARRAY_ELEM_HINT_MASK)], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $done->id, $hold->id));
        $this->start($hold);
        $this->holdCellResult($c);
        $this->br($done);
        $this->cur = $saved;
        $this->start($done);
    }

    /**
     * THE cell-element / cell-slot read (references.md R3 / R4): the word is a BORROW of the slot. In a program with
     * REF cells ({@see Program::$refCells}) a REF word reads its box's value (a plain cell): consumers never see a REF.
     */
    private function cellElemRead(int $w): int
    {
        $this->cellMark($w);
        if (!Program::$refCells) {
            return $w;
        }
        $d = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $d, [$w]));
        $ref = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->refTest($w, $ref, $done);
        $this->start($ref);
        $this->boxLoad($this->refBoxOf($w), 'c', $d);
        $this->start($done);
        return $d;
    }

    /** Branch on "`$w` is a REF cell" (its top 16 bits are `CELL_REF_TAG_BITS`'). */
    private function refTest(int $w, LirBlock $yes, LirBlock $no): void
    {
        $t = $this->f->newVreg();
        $this->emit(new LirOp('lsri', $t, [$w], 48));
        $this->emit(new LirOp('cbr', -1, [$t, $this->kInt((MemoryAbi::CELL_REF_TAG_BITS >> 48) & 0xFFFF)], 0, false, '', 'eq', $yes->id, $no->id));
    }

    /** The box `data` a REF cell word points at. */
    private function refBoxOf(int $w): int
    {
        return $this->alu('and', $w, $this->kInt(MemoryAbi::CELL_PAYLOAD_MASK));
    }

    /**
     * Store cell `$w` (co-owned) at key `$key` of the separated cell-element buffer `$a`; the (possibly moved) buffer.
     * The displaced word is dropped. With REF cells in the program an existing REF slot stores through its box (the
     * box's old value dropped, the slot keeps the REF); `$rebind` (`$a[k] = &$x`) replaces the slot instead.
     */
    private function cellSlotSet(int $a, string $kk, int $key, int $w, bool $rebind = false): int
    {
        if (!Program::$refCells || $rebind) {
            $old = $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$a, $key], 'i');
            $next = $this->call($this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C), [$a, $key, $w], 'i');
            $this->cellDrop($this->cellMark($old));
            return $next;
        }
        $next = $this->f->newVreg();
        $w = $this->trefCopy($w);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $hit = $this->f->newBlock();
        $miss = $this->f->newBlock();
        $ref = $this->f->newBlock();
        $plain = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $miss->id, $hit->id));
        $this->start($hit);
        $old = $this->cellMark($this->ldw($p, 0));
        $this->refTest($old, $ref, $plain);
        $this->start($ref);
        $bx = $this->refBoxOf($old);
        $this->trefCheck($bx, $w);
        $ov = $this->cellMark($this->boxLoad($bx, 'c'));
        $this->boxStore($bx, $w, 'c');
        $this->cellDrop($ov);
        $this->emit(new LirOp('mov', $next, [$a]));
        $this->br($join);
        $this->start($plain);
        $this->emit(new LirOp('st', -1, [$w, $p], 0));
        $this->cellDrop($old);
        $this->emit(new LirOp('mov', $next, [$a]));
        $this->br($join);
        $this->start($miss);
        $this->emit(new LirOp('call', $next, [$a, $key, $w], 0, false, $this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C)));
        $this->start($join);
        return $next;
    }

    /** `__mir_to_cell(x)` / `__nat_argv_rest(...)`: always a counted cell ({@see LowerClosures::cloBuiltin}). */
    private static function toCell(Node $n): bool
    {
        return $n instanceof \Compile\Mir\Call && ($n->function === "__mir_to_cell" || $n->function === "__nat_argv_rest");
    }

    /** A cell producer that hands over its own +1 (call, arithmetic, owned conditional). */
    private function cellFresh(Node $v): bool
    {
        return $this->own->tempCellOwned($v, false) || !$this->own->cellBoxRetains($v) || self::toCell($v);
    }

    // ── expressions ───────────────────────────────────────────────────

    /**
     * Arithmetic the cell helper takes: a cell operand, or a string one (php's numeric-string rules, its TypeError
     * for a non-numeric string) beside an int / float / string.
     */
    private static function numCellOperands(Node $l, Node $r): bool
    {
        $kl = self::kind($l->type);
        $kr = self::kind($r->type);
        if ($kl === 'c' || $kr === 'c') {
            return true;
        }
        return ($kl === 's' || $kr === 's') && \in_array($kl, ['i', 'f', 's'], true) && \in_array($kr, ['i', 'f', 's'], true)
            && $l->type->kind !== Type::KIND_BOOL && $r->type->kind !== Type::KIND_BOOL;
    }

    /** Cell territory of {@see Lower::expr}: the node's value, or -1 when `$n` is not a cell node. */
    private function cellExpr(Node $n): int
    {
        if ($n instanceof Box_) {
            return $this->cellOf($n->value);
        }
        if ($n instanceof \Compile\Mir\RefCell_) {
            return $this->refCellExpr($n);
        }
        // int|float arithmetic: unboxed arms (LowerNum), a cell only for an int|float result
        if (self::numNode($n)) {
            return $this->numBox($this->numArms($n));
        }
        if (self::numFloatNode($n)) {
            return $this->numFloat($this->numArms($n));
        }
        $t = $n->type;
        if ($n instanceof Add || $n instanceof Sub || $n instanceof Mul) {
            $op = $n instanceof Add ? CellRuntime::OP_ADD : ($n instanceof Sub ? CellRuntime::OP_SUB : CellRuntime::OP_MUL);
            if ($t->kind === Type::KIND_CELL) {
                return $this->cellArith($n->left, $n->right, $op);
            }
            if (!self::numCellOperands($n->left, $n->right)) {
                return -1;
            }
            return $this->typedResult($t, $this->cellArith($n->left, $n->right, $op));
        }
        if ($n instanceof Neg && ($t->kind === Type::KIND_CELL || self::kind($n->operand->type) === 'c')) {
            // php negates by `* -1` (`-"abc"` reports `string * int`)
            $c = $this->cellArith($n->operand, new IntConst(-1, Type::int_()), CellRuntime::OP_MUL);
            return $t->kind === Type::KIND_CELL ? $c : $this->typedResult($t, $c);
        }
        if (($n instanceof Div || $n instanceof Mod) && self::numCellOperands($n->left, $n->right)) {
            $r = $this->cellArith($n->left, $n->right, $n instanceof Div ? CellRuntime::OP_DIV : CellRuntime::OP_MOD);
            if ($n instanceof Mod) {
                return $r;
            }
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('bitsf', $d, [$r]));
            return $d;
        }
        if ($n instanceof Ternary && $t->kind === Type::KIND_CELL) {
            return $this->cellTernary($n);
        }
        if ($n instanceof Not_ && self::kind($n->operand->type) === 'c') {
            $r = $this->cellTruthy($n->operand);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$r], 0, true, '', 'eq'));
            return $d;
        }
        if ($n instanceof Cast && self::kind($n->operand->type) === 'c') {
            return $this->cellCast($n);
        }
        if ($n instanceof Spaceship) {
            return $this->spaceship($n);
        }
        return -1;
    }

    /** A fresh arithmetic cell `$c` read as the node's typed result (MIR typed it int / float), then dropped. */
    private function typedResult(Type $t, int $c): int
    {
        if ($t->kind === Type::KIND_BOOL) {
            // a number read at a bool site: php's truthiness
            return $this->cellTruthyOf($c, true);
        }
        if ($t->kind !== Type::KIND_INT && $t->kind !== Type::KIND_FLOAT) {
            $this->reject('cell arithmetic into', $t->toString());
        }
        $f = $t->kind === Type::KIND_FLOAT;
        $r = $this->call($f ? CellRuntime::TO_FLOAT : CellRuntime::TO_INT, [$c], $f ? 'f' : 'i');
        $this->cellDrop($c);
        return $r;
    }

    /** `is_int` / `is_float` / `is_string` / `is_bool` / `is_null` / `is_array` of a cell: inline tag tests; `get_class`; -1 when `$n` is none. */
    private function typeTest(\Compile\Mir\Call $n): int
    {
        $fn = $n->function;
        if ($fn === 'get_class' && \count($n->args) === 1 && self::kind($n->args[0]->type) === 'o') {
            $o = $this->expr($n->args[0]);
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            if ($this->rt !== null) {
                $this->rt->needsCname = true;
            }
            $s = $this->call(CellRuntime::CNAME, [$cid], 's');
            if ($this->freshObj($n->args[0])) {
                $this->objRelease($o);
            }
            return $s;
        }
        if (($fn === 'manticore_box_int' || $fn === 'manticore_unbox_int' || $fn === 'manticore_tag') && \count($n->args) === 1) {
            // the raw tagged-word intrinsics (EmitLlvmBuiltins::biTaggedCall): box an int, read one back, the cell's tag
            if ($fn === 'manticore_box_int') {
                return $this->boxInt($this->expr($n->args[0]));
            }
            $c = $this->cellOf($n->args[0]);
            $own = $this->cellOwned($n->args[0]);
            if ($fn === 'manticore_unbox_int') {
                $d = $this->call(CellRuntime::TO_INT, [$c], 'i');
            } else {
                // the tag nibble; BIGINT reads as INT, an untagged word (a double) as FLOAT
                $d = $this->f->newVreg();
                $t = $this->alu('and', $this->aluK('lsri', $c, MemoryAbi::CELL_TAG_SHIFT), $this->kInt(15));
                $flt = $this->f->newBlock();
                $tagged = $this->f->newBlock();
                $big = $this->f->newBlock();
                $plain = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'ls', $flt->id, $tagged->id));
                $this->start($flt);
                $this->emit(new LirOp('mov', $d, [$this->kInt(MemoryAbi::CELL_TAG_FLOAT)]));
                $this->br($join);
                $this->start($tagged);
                $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::CELL_TAG_BIGINT, true, '', 'eq', $big->id, $plain->id));
                $this->start($big);
                $this->emit(new LirOp('mov', $d, [$this->kInt(MemoryAbi::CELL_TAG_INT)]));
                $this->br($join);
                $this->start($plain);
                $this->emit(new LirOp('mov', $d, [$t]));
                $this->br($join);
                $this->start($join);
            }
            if ($own) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $tags = ['is_int' => MemoryAbi::CELL_TAG_INT, 'is_string' => MemoryAbi::CELL_TAG_PTR, 'is_bool' => MemoryAbi::CELL_TAG_BOOL,
            'is_array' => MemoryAbi::CELL_TAG_ARRAY, 'is_null' => MemoryAbi::CELL_TAG_NULL, 'is_float' => MemoryAbi::CELL_TAG_FLOAT];
        if (!isset($tags[$fn]) || \count($n->args) !== 1) {
            return -1;
        }
        $a = $n->args[0];
        if (self::kind($a->type) !== 'c') {
            $tk = $a->type->kind;
            $want = ['is_int' => Type::KIND_INT, 'is_string' => Type::KIND_STRING, 'is_bool' => Type::KIND_BOOL,
                'is_array' => Type::KIND_ARRAY, 'is_null' => Type::KIND_NULL, 'is_float' => Type::KIND_FLOAT];
            $ak = self::kind($a->type);
            if (self::isNull($a) || ($a instanceof LoadLocal && $tk === Type::KIND_NULL)) {
                // (a local the front end proved null at this read: nothing to read)
                return $this->kInt($tk === $want[$fn] ? 1 : 0);
            }
            $v = $this->expr($a);
            $r = $this->kInt($tk === $want[$fn] ? 1 : 0);
            if ($fn === 'is_null' && $ak === 'o' && self::enumOf($a->type) === null) {
                // a `?C` value is the null pointer when null
                $r = $this->f->newVreg();
                $this->emit(new LirOp('cset', $r, [$v], 0, true, '', 'eq'));
            } elseif (($fn === 'is_null' || $fn === 'is_string') && $ak === 's' && !$this->freshStr($a)) {
                // a `?string` holds null as the null string (`$r = null` before a conditional string store), or as
                // the word 0 when never written (an untyped property with no default, inferred string)
                $isNull = $fn === 'is_null';
                $r = $this->f->newVreg();
                $this->emit(new LirOp('cset', $r, [$v, $this->nullStr()], 0, false, '', $isNull ? 'eq' : 'ne'));
                $z = $this->f->newVreg();
                $this->emit(new LirOp('cset', $z, [$v], 0, true, '', $isNull ? 'eq' : 'ne'));
                $r = $this->alu($isNull ? 'orr' : 'and', $r, $z);
            }
            // a fresh value read to a scalar is released once read (a call's result: php's temporary)
            if ($ak === 'o' && $this->freshObj($a) && self::enumOf($a->type) === null) {
                $this->objRelease($v);
            } elseif ($ak === 's' && $this->freshStr($a)) {
                $this->release($v);
            } elseif ($ak === 'a' && $this->freshArr($a)) {
                $this->arrRelease($v);
            }
            return $r;
        }
        $c = $this->cellOf($a);
        $own = $this->cellOwned($a);
        $d = $this->f->newVreg();
        if ($fn === 'is_float') {
            $this->emit(new LirOp('cset', $d, [$c, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'ls'));
        } else {
            $t = $this->f->newVreg();
            $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
            $this->emit(new LirOp('cset', $d, [$t], MemoryAbi::cellHeader($tags[$fn]) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq'));
            if ($fn === 'is_int') {
                $big = $this->f->newVreg();
                $this->emit(new LirOp('cset', $big, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BIGINT) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq'));
                $d = $this->alu('orr', $d, $big);
            }
        }
        if ($own) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * Operand `$n` of a helper: [vreg, kind (CellRuntime::K_*), release after use (an index into
     * {@see REL}), the vreg that release acts on]. A typed scalar / string operand is passed raw, never
     * boxed; an array / object operand is boxed by pointer (borrowed).
     * @return int[]
     */
    private function operand(Node $n): array
    {
        if ($n instanceof Box_) {
            return $this->operand($n->value);
        }
        if ($n instanceof \Compile\Mir\Throw_) {
            // an operand that throws (`$class::getLoader() === $l` with no class declaring the method: the front end's
            // "Call to undefined method" Error): raised, the comparison is dead
            $this->expr($n);
            return [$this->cellConst(MemoryAbi::CELL_NULL), CellRuntime::K_CELL, 0, -1];
        }
        if (self::isNull($n)) {
            return [$this->cellConst(MemoryAbi::CELL_NULL), CellRuntime::K_CELL, 0, -1];
        }
        $tk = $n->type->kind;
        if ($tk === Type::KIND_INT) {
            return [$this->expr($n), CellRuntime::K_INT, 0, -1];
        }
        if ($tk === Type::KIND_BOOL) {
            return [$this->expr($n), CellRuntime::K_BOOL, 0, -1];
        }
        if ($tk === Type::KIND_FLOAT) {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $d, [$this->asF($n)]));
            return [$d, CellRuntime::K_FLOAT, 0, -1];
        }
        if ($tk === Type::KIND_STRING && $this->mayNullStr($n)) {
            // a `?string` param / result may hold null (Runtime::NULL_STR): compared as its cell, php's null
            [$c, $raw] = $this->boxNode($n);
            return [$this->cellMark($c), CellRuntime::K_CELL, $this->freshStr($n) ? 2 : 0, $raw];
        }
        if ($tk === Type::KIND_STRING) {
            $v = $this->expr($n);
            return [$v, CellRuntime::K_STR, $this->freshStr($n) ? 2 : 0, $v];
        }
        if ($tk === Type::KIND_CELL) {
            $v = $this->cellMark($this->expr($n));
            return [$v, CellRuntime::K_CELL, $this->own->tempCellOwned($n, false) ? 1 : 0, $v];
        }
        if ($tk === Type::KIND_ARRAY || $tk === Type::KIND_OBJ || $tk === Type::KIND_UNION) {
            [$c, $raw] = $this->boxNode($n);
            $rel = $this->rawRel($n);
            return [$c, CellRuntime::K_CELL, $rel === 'a' ? 3 : ($rel === 'o' ? 4 : 0), $raw];
        }
        $this->rejectNode($n);
    }

    /** Release kinds of {@see operand}: none, a fresh cell temp, a fresh string temp. */
    private const REL = ['', 'c', 's', 'a', 'o'];

    private function releaseOperand(int $rel, int $v): void
    {
        if ($rel !== 0) {
            $this->releaseKind(self::REL[$rel], $v);
        }
    }

    private function holdOperand(int $rel, int $v): void
    {
        if ($rel !== 0) {
            $this->pushTmp($v, self::REL[$rel]);
        }
    }

    /**
     * `l op r` over cells. `+ - *` → a fresh cell; `/` → raw double bits; `%` → raw int. Two inline ints
     * (`+ - *`) stay inline; the rest is {@see CellRuntime::ARITH} (or its lean int|float twin, which never
     * raises, when the numeric atoms rule out every other operand).
     */
    private function cellArith(Node $l, Node $r, int $op): int
    {
        $mark = \count($this->tmpV);
        [$a, $ka, $ra, $xa] = $this->operand($l);
        $this->holdOperand($ra, $xa);
        [$b, $kb, $rb, $xb] = $this->operand($r);
        $this->truncTmp($mark);
        $lean = $op <= CellRuntime::OP_MUL && self::intOrFloat(self::under($l)->type) && self::intOrFloat(self::under($r)->type)
            && $ka !== CellRuntime::K_STR && $kb !== CellRuntime::K_STR;
        $sym = $lean ? CellRuntime::ARITH_N : CellRuntime::ARITH;
        $mode = $op | ($ka << 4) | ($kb << 8);
        if ($op <= CellRuntime::OP_MUL && $ka <= CellRuntime::K_FLOAT && $kb <= CellRuntime::K_FLOAT
            && !self::isNull($l) && !self::isNull($r)) {
            $d = $this->fastNumArith($a, $ka, $b, $kb, $op, $sym, $mode, $ra, $rb, $xa, $xb);
        } elseif ($op === CellRuntime::OP_MOD && ($ka === CellRuntime::K_INT || $ka === CellRuntime::K_CELL)
            && ($kb === CellRuntime::K_INT || $kb === CellRuntime::K_CELL) && !self::isNull($l) && !self::isNull($r)) {
            // two inline ints, a divisor not 0: `mod` inline (as int % int); anything else the helper
            $d = $this->f->newVreg();
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            $ia = $ka === CellRuntime::K_INT ? $a : $this->intPayloadOr($a, $slow);
            $ib = $kb === CellRuntime::K_INT ? $b : $this->intPayloadOr($b, $slow);
            $nz = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ib], 0, true, '', 'eq', $slow->id, $nz->id));
            $this->start($nz);
            $this->emit(new LirOp('mod', $d, [$ia, $ib], 1));
            $this->br($join);
            $saved = $this->enterCold($slow);
            $mark2 = \count($this->tmpV);
            $this->holdOperand($ra, $xa);
            $this->holdOperand($rb, $xb);
            $this->emit(new LirOp('mov', $d, [$this->call($sym, [$a, $b, $this->kInt($mode)], 'i')]));
            $this->truncTmp($mark2);
            $this->br($join);
            $this->cur = $saved;
            $this->start($join);
        } else {
            if ($ra !== 0 || $rb !== 0) {
                $mark2 = \count($this->tmpV);
                $this->holdOperand($ra, $xa);
                $this->holdOperand($rb, $xb);
                $d = $this->call($sym, [$a, $b, $this->kInt($mode)], $op <= CellRuntime::OP_MUL ? 'c' : 'i');
                $this->truncTmp($mark2);
            } else {
                $d = $this->call($sym, [$a, $b, $this->kInt($mode)], $op <= CellRuntime::OP_MUL ? 'c' : 'i');
            }
        }
        $this->releaseOperand($ra, $xa);
        $this->releaseOperand($rb, $xb);
        return $d;
    }

    /**
     * §2.4 / C6: `+ - *` over operands that are cells, raw ints or raw floats, all inline. Both inline INT →
     * op, 48-bit fit test, inline box. Otherwise each operand is an inline INT (`i2f`) or a plain finite
     * double (exponent field != 0x7FF: INF, NaN, boxed denormals and every tag fail it) → one fp op; the
     * result IS its own cell word unless its top 16 bits are 0 (a denormal: boxed by the helper). Anything
     * else, an int overflow and a tiny result go to {@see CellRuntime::ARITH}.
     */
    private function fastNumArith(int $a, int $ka, int $b, int $kb, int $op, string $sym, int $mode, int $ra, int $rb, int $xa, int $xb): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $slow = $this->f->newBlock();
        $join = $this->f->newBlock();
        $fa = $this->f->newFvreg();
        $fb = $this->f->newFvreg();
        $fx = $this->f->newFvreg();
        $fy = $this->f->newFvreg();
        $farm = $this->f->newBlock();
        $aI = $this->f->newBlock();
        $aF = $this->f->newBlock();
        $this->numClass($a, $ka, $aI, $aF, $slow, $fa);
        // a is an int
        $this->start($aI);
        $ia = $ka === CellRuntime::K_INT ? $a : $this->sext48($a);
        $bII = $this->f->newBlock();
        $bIF = $this->f->newBlock();
        $this->numClass($b, $kb, $bII, $bIF, $slow, $fb);
        $this->start($bII);
        $ib = $kb === CellRuntime::K_INT ? $b : $this->sext48($b);
        if ($op === CellRuntime::OP_MUL) {
            $res = $this->alu('mul', $ia, $ib);
            $hi = $this->alu('smulh', $ia, $ib);
            $sign = $this->f->newVreg();
            $this->emit(new LirOp('asri', $sign, [$res], 63));
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$hi, $sign], 0, false, '', 'ne', $slow->id, $ok->id));
            $this->start($ok);
        } else {
            $res = $this->alu($op === CellRuntime::OP_ADD ? 'add' : 'sub', $ia, $ib);
        }
        $fit = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->sext48($res), $res], 0, false, '', 'ne', $slow->id, $fit->id));
        $this->start($fit);
        $m = $this->f->newVreg();
        $this->emit(new LirOp('const', $m, [], MemoryAbi::CELL_PAYLOAD_MASK));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT)));
        $this->emit(new LirOp('orr', $d, [$this->alu('and', $res, $m), $h]));
        $this->br($join);
        // a int, b float
        $this->start($bIF);
        $this->emit(new LirOp('i2f', $fx, [$ia]));
        $this->emit(new LirOp('mov', $fy, [$fb]));
        $this->br($farm);
        // a is a float
        $this->start($aF);
        $bFI = $this->f->newBlock();
        $bFF = $this->f->newBlock();
        $this->numClass($b, $kb, $bFI, $bFF, $slow, $fb);
        $this->start($bFI);
        $ib2 = $kb === CellRuntime::K_INT ? $b : $this->sext48($b);
        $this->emit(new LirOp('mov', $fx, [$fa]));
        $this->emit(new LirOp('i2f', $fy, [$ib2]));
        $this->br($farm);
        $this->start($bFF);
        $this->emit(new LirOp('mov', $fx, [$fa]));
        $this->emit(new LirOp('mov', $fy, [$fb]));
        $this->start($farm);
        $r = $this->f->newFvreg();
        $this->emit(new LirOp($op === CellRuntime::OP_ADD ? 'fadd' : ($op === CellRuntime::OP_SUB ? 'fsub' : 'fmul'), $r, [$fx, $fy]));
        $bits = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('fbits', $bits, [$r]));
        $top = $this->f->newVreg();
        $this->emit(new LirOp('lsri', $top, [$bits], 48));
        $plain = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$top], 0, true, '', 'eq', $slow->id, $plain->id));
        $this->start($plain);
        $this->emit(new LirOp('mov', $d, [$bits]));
        $saved = $this->enterCold($slow);
        $mark = \count($this->tmpV);
        $this->holdOperand($ra, $xa);
        $this->holdOperand($rb, $xb);
        $c = $this->call($sym, [$a, $b, $this->kInt($mode)], 'c');
        $this->truncTmp($mark);
        $this->emit(new LirOp('mov', $d, [$c]));
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        return $d;
    }

    /**
     * Operand `$v` of kind `$k` as a number: control goes to `$intBlk` (an inline INT / raw int; the consumer
     * reads the payload), to `$fltBlk` with `$fx` = the double (raw float, or a plain finite cell double), or
     * to `$slow` (any other cell).
     */
    private function numClass(int $v, int $k, LirBlock $intBlk, LirBlock $fltBlk, LirBlock $slow, int $fx): void
    {
        if ($k === CellRuntime::K_INT) {
            $this->br($intBlk);
            return;
        }
        if ($k === CellRuntime::K_FLOAT) {
            $this->emit(new LirOp('bitsf', $fx, [$v]));
            $this->br($fltBlk);
            return;
        }
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$v], MemoryAbi::CELL_TAG_SHIFT));
        $notInt = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], self::intHdr(), true, '', 'eq', $intBlk->id, $notInt->id));
        $this->start($notInt);
        $e = $this->f->newVreg();
        $this->emit(new LirOp('lsri', $e, [$v], 52));
        $e2 = $this->alu('and', $e, $this->kInt(0x7FF));
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$e2], 0x7FF, true, '', 'eq', $slow->id, $ok->id));
        $this->start($ok);
        $this->emit(new LirOp('bitsf', $fx, [$v]));
        $this->br($fltBlk);
    }
    /** The signed 48-bit payload of cell `$c` when it is an inline INT, else branch to `$no`. */
    private function intPayloadOr(int $c, LirBlock $no): int
    {
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $yes = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], self::intHdr(), true, '', 'ne', $no->id, $yes->id));
        $this->start($yes);
        return $this->sext48($c);
    }

    // ── ++ / -- ───────────────────────────────────────────────────────

    /**
     * Is `$n` a `++` / `--` of a cell local (typed cell by inference, or a cell local the front end steps as an int:
     * the value is then the stepped cell's int, {@see Lower::expr})?
     */
    private function cellIncDecNode(IncDec $n): bool
    {
        if ($n->type->kind === Type::KIND_CELL) {
            return true;
        }
        if (($this->localKind[$n->name] ?? '') === 'c') {
            if ($n->type->kind !== Type::KIND_INT && $n->type->kind !== Type::KIND_FLOAT) {
                $this->rejectNode($n);
            }
            return true;
        }
        return false;
    }

    /**
     * `$x++` / `--$x` on a float local (no overflow: +-1.0); the value is the old double (postfix) or the new
     * one, -1 when `$n` is no float local step.
     */
    private function floatIncDec(IncDec $n): int
    {
        if ($n->type->kind !== Type::KIND_FLOAT || ($this->localKind[$n->name] ?? '') !== 'f') {
            return -1;
        }
        $op = $n->op === '+' ? 'fadd' : 'fsub';
        if ($this->isRef($n->name)) {
            $old = $this->refLoad($n->name);
            $d = $this->f->newFvreg();
            $this->emit(new LirOp($op, $d, [$old, $this->fconst(1.0)]));
            $this->refPut($n->name, $d);
            return $n->prefix ? $d : $old;
        }
        $l = $this->local($n->name);
        if ($n->prefix) {
            $this->emit(new LirOp($op, $l, [$l, $this->fconst(1.0)]));
            return $l;
        }
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('mov', $d, [$l]));
        $this->emit(new LirOp($op, $l, [$d, $this->fconst(1.0)]));
        return $d;
    }

    /**
     * `$x++` / `--$x` on a cell local: an inline INT stays inline (48-bit fit test), everything else is
     * {@see CellRuntime::INCDEC}. The value is the old cell (postfix) or the new one.
     * ponytail: the plan excludes a stepped local from ownership (OwnershipFlow), so the fresh +1 a string
     * step or a BIGINT result carries is never dropped (LLVM parity); int / float / null / bool steps own nothing.
     */
    private function cellIncDec(IncDec $n): int
    {
        $l = $this->local($n->name);
        $old = -1;
        if (!$n->prefix) {
            $old = $this->cellMark($this->f->newVreg());
            $this->emit(new LirOp('mov', $old, [$l]));
        }
        $dec = $n->op === '-';
        $new = $this->cellMark($this->f->newVreg());
        $slow = $this->f->newBlock();
        $join = $this->f->newBlock();
        $iv = $this->intPayloadOr($l, $slow);
        $r = $this->f->newVreg();
        $this->emit(new LirOp($dec ? 'subi' : 'addi', $r, [$iv], 1, true));
        $fit = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->sext48($r), $r], 0, false, '', 'ne', $slow->id, $fit->id));
        $this->start($fit);
        $m = $this->f->newVreg();
        $this->emit(new LirOp('const', $m, [], MemoryAbi::CELL_PAYLOAD_MASK));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT)));
        $this->emit(new LirOp('orr', $new, [$this->alu('and', $r, $m), $h]));
        $saved = $this->enterCold($slow);
        $this->raiseUsed['TypeError'] = true;
        $c = $this->call(CellRuntime::INCDEC, [$l, $this->kInt($dec ? 1 : 0)], 'c');
        $this->emit(new LirOp('mov', $new, [$c]));
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        $this->emit(new LirOp('mov', $l, [$new]));
        return $n->prefix ? $l : $old;
    }

    // ── statements and sinks ──────────────────────────────────────────

    private function cellEcho(Node $e): void
    {
        $c = $this->cellOf($e);
        $this->call(CellRuntime::ECHO, [$c], '');
        if ($this->cellOwned($e)) {
            $this->cellDrop($c);
        }
    }

    /** `(string)` / concat part of a cell: a fresh +1 string; a fresh cell temp is dropped after. */
    private function cellStrOf(Node $n): int
    {
        $c = $this->cellOf($n);
        $mark = \count($this->tmpV);
        $own = $this->cellOwned($n);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        $s = $this->call(CellRuntime::STR, [$c], 's');
        $this->truncTmp($mark);
        if ($own) {
            $this->cellDrop($c);
        }
        return $s;
    }

    /** A typed array in a string context: php's warning is the superset's TypeError `Array to string conversion` (lead decision 1). */
    private function arrToStr(Node $n): int
    {
        $a = $this->expr($n);
        $mark = \count($this->tmpV);
        $fresh = $this->freshArr($n);
        if ($fresh) {
            $this->pushTmp($a, 'a');
        }
        $s = $this->call(CellRuntime::ARR_STR, [$a], 's');
        $this->truncTmp($mark);
        if ($fresh) {
            $this->arrRelease($a);
        }
        return $s;
    }

    /** Truthiness 0/1 of a cell operand: an inline INT tests its payload, the rest asks the helper. */
    private function cellTruthy(Node $n): int
    {
        $c = $this->cellOf($n);
        return $this->cellTruthyOf($c, $this->cellOwned($n));
    }

    /** {@see cellTruthy} over the cell vreg `$c`; `$own`: drop it after the test. */
    private function cellTruthyOf(int $c, bool $own): int
    {
        $r = $this->f->newVreg();
        $slow = $this->f->newBlock();
        $join = $this->f->newBlock();
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $isI = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], self::intHdr(), true, '', 'ne', $slow->id, $isI->id));
        $this->start($isI);
        $p = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $p, [$c], 16));
        $this->emit(new LirOp('cset', $r, [$p], 0, true, '', 'ne'));
        $saved = $this->enterCold($slow);
        $mark = \count($this->tmpV);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        $this->emit(new LirOp('mov', $r, [$this->call(CellRuntime::TRUTHY, [$c], 'i')]));
        $this->truncTmp($mark);
        $this->br($join);
        $this->cur = $saved;
        $this->start($join);
        if ($own) {
            $this->cellDrop($c);
        }
        return $r;
    }

    private function cellCond(Node $n, LirBlock $t, LirBlock $f): void
    {
        $r = $this->cellTruthy($n);
        $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'ne', $t->id, $f->id));
    }

    private function cellCast(Cast $n): int
    {
        if ($n->keepNull && $n->typeErr === '' && $n->type->kind === Type::KIND_STRING) {
            // TypeCheck's `(string)` of a cell into a builtin's string parameter: null stays null (the null string,
            // which the builtin's own null check answers), anything else php's string conversion
            $c = $this->cellOf($n->operand);
            $mark = \count($this->tmpV);
            $own = $this->cellOwned($n->operand);
            if ($own) {
                $this->pushTmp($c, 'c');
            }
            $d = $this->f->newVreg();
            $nb = $this->f->newBlock();
            $sb = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $nb->id, $sb->id));
            $this->start($nb);
            $this->emit(new LirOp('mov', $d, [$this->nullStr()]));
            $this->br($join);
            $this->start($sb);
            $this->emit(new LirOp('mov', $d, [$this->call(CellRuntime::STR, [$c], 's')]));
            $this->start($join);
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($c);
            }
            return $d;
        }
        if ($n->keepNull || $n->typeErr !== '') {
            $this->rejectNode($n);
        }
        $to = $n->type->kind;
        if ($to === Type::KIND_STRING) {
            return $this->cellStrOf($n->operand);
        }
        if ($to === Type::KIND_BOOL) {
            return $this->cellTruthy($n->operand);
        }
        if ($to === Type::KIND_ARRAY) {
            return $this->arrayView($n);
        }
        if ($n->target === 'object' && ($to === Type::KIND_CELL || $to === Type::KIND_OBJ)) {
            $o = $this->cellToObject($n->operand);
            return $to === Type::KIND_OBJ ? $this->aluK('andi', $o, MemoryAbi::CELL_PAYLOAD_MASK) : $o;
        }
        if ($to !== Type::KIND_INT && $to !== Type::KIND_FLOAT) {
            $this->rejectNode($n);
        }
        $c = $this->cellOf($n->operand);
        $own = $this->cellOwned($n->operand);
        $d = $this->call($to === Type::KIND_INT ? CellRuntime::TO_INT : CellRuntime::TO_FLOAT, [$c], $to === Type::KIND_INT ? 'i' : 'f');
        if ($own) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /** A local store of kind `c`: box, co-own a borrowed payload when the plan owns the local, then ownOld / move / ownNew. */
    private function storeCell(StoreLocal $n): int
    {
        $v = $n->value;
        if ($v instanceof LoadLocal && $v->name === $n->name) {
            return $this->local($n->name);
        }
        [$c, $raw] = $this->boxNode($v);
        // the plan took a borrowed value's count itself (a bare `array` parameter overwritten: `$part = $new`)
        $planned = $n->ownNew !== null && $this->ownSlot($n->ownNew) >= 0;
        if (self::kind($v->type) === 'c') {
            if (AliasOwn::coOwns($v) || $this->own->propReadCoOwns($v)) {
                $this->cellRetain($c);
            } elseif (!$planned && isset($this->ownLocals[$n->name]) && !$this->cellFresh($v) && !($v instanceof LoadLocal)
                && !isset($this->own->borrowedConds[\spl_object_id($v)])) {
                // (an erased `Closure` conditional: the plan stored it as a borrow and drops nothing of the local; the
                // site holds the box to the frame's exit, {@see cellCoalesce})
                $this->cellRetain($c);
            }
        } elseif (!$planned && isset($this->ownLocals[$n->name])) {
            $this->cellCoOwn($v, $c, $raw);
        }
        $this->ownOp($n->ownOld);
        $l = $this->local($n->name);
        if (isset($this->ownLocals[$n->name]) && self::kind($n->type) === 's' && \Compile\Mir\Passes\OwnershipFlow::isSelfAppend($n)) {
            // `$r .= x` of a string a cell local holds: the plan has the append consume the old string
            // ponytail: a fresh string per append, not grown in place as {@see Lower::selfAppend} does
            $this->cellDrop($l);
        }
        $this->emit(new LirOp('mov', $l, [$c]));
        $this->ownOp($n->ownNew);
        return $l;
    }

    /** `return v` from a cell function: box, take {@see Ownership::returnRetain}'s +1, run the drops. */
    private function cellReturn(Return_ $n, Node $v): int
    {
        [$c, $raw] = $this->boxNode($v);
        // a word of its own: the value of `return $o->p[] = $x` is $x's local vreg, which the drops below clear
        $cw = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $cw, [$c]));
        $c = $cw;
        $u = self::under($v);
        $moved = $n->ownMove && $u instanceof LoadLocal ? $u->name : '';
        // an unboxed int|float local is boxed fresh here: the caller takes that box, no retain (NumLocals)
        $rk = $v instanceof Box_ || $u instanceof LoadLocal && ($this->localKind[$u->name] ?? '') === 'n' ? Ownership::RET_NONE
            : $this->own->returnRetain($v, $this->fd->returnType, false, false, $moved !== '' && isset($this->ownLocals[$moved]));
        if ($moved !== '' && $this->isRef($moved) && !($v instanceof Box_)) {
            // an addressed name's value lives in its box, which the exit gives back: the caller's count is a retain
            $moved = '';
            $rk = Ownership::RET_CELL_TAG;
        }
        if ($rk === Ownership::RET_NONE && !($v instanceof Box_) && self::heldOffsetRead($v)) {
            $rk = Ownership::RET_CELL_TAG;
        }
        if ($v instanceof Box_) {
            // a sink box: the plan named the payload's +1 for the caller
            $this->boxSinkRetain($v, $c, $raw);
        } elseif ($rk === Ownership::RET_CELL_TAG) {
            $this->cellRetain($c);
        } elseif ($rk === Ownership::RET_CELL_PAYLOAD) {
            $this->cellCoOwn($v, $c, $raw);
        } elseif ($rk !== Ownership::RET_NONE) {
            $this->reject('cell return retain kind ' . (string)$rk, '');
        }
        $this->retWord = $c;
        $this->ownDrops($n, $moved);
        return $c;
    }

    /**
     * `$o[$k]` over a user ArrayAccess object: {@see offsetCall} holds offsetGet's +1 in a slot the function exit drops,
     * so the shared ownership model (which counts it as owned, LLVM's reading) leaves a `return` of it with no count of
     * its own for the caller.
     */
    private static function heldOffsetRead(Node $v): bool
    {
        $u = self::under($v);
        return $u instanceof \Compile\Mir\ArrayAccess_ && !$u->probe && self::kind($u->array->type) === 'o';
    }

    /** php's spelling of a slot type in a TypeError: `?string` for a nullable scalar. */
    private static function hintText(Type $t, bool $nullable): string
    {
        if ($t->kind === Type::KIND_OBJ) {
            return ($nullable ? '?' : '') . \ltrim((string)$t->class, '\\');
        }
        if ($t->isArray()) {
            return ($nullable ? '?' : '') . 'array';
        }
        return ($nullable && $t->kind === Type::KIND_STRING ? '?' : '') . $t->toString();
    }

    /** `return <cell>` from a function with a typed return: php's coercion, else TypeError `f(): Return value must be of type T, X returned`. */
    private function cellReturnTyped(Return_ $n, Node $v, Type $rt): int
    {
        $c = $this->cellOf($v);
        $own = $this->cellOwned($v);
        $mark = \count($this->tmpV);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        $nul = $this->fd->returnNullHinted;
        if (self::typedElems($rt)) {
            // a typed-element array return (`Settled[]` the front end inferred) of a cell: its elements converted to that
            // class, a +1 typed copy for the caller (as a typed-element parameter, {@see cellArg})
            $pre = $this->fnDisplay($this->fd) . '(): Return value must be of type ' . self::hintText($rt, $nul);
            $arr = $this->unboxPtr($rt, $c, $pre, ' returned');
            $this->raiseUsed['TypeError'] = true;
            $r = $this->typedConv($arr, $rt, $this->lit($pre), $this->sfx(' returned'));
            $this->checkExc($this->stmtLive);
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($c);
            }
            $this->ownDrops($n, '');
            return $r;
        }
        if (($en = self::enumArrayParam($rt)) !== null) {
            // an enum-array return (ordinals) of a cell: its elements must be cases of the enum, converted to ordinals in a
            // +1 copy ({@see ArrayRuntime::ENUM_ORDS}, as an enum-array parameter in {@see cellArg})
            $pre = $this->fnDisplay($this->fd) . '(): Return value must be of type ' . self::hintText($rt, $nul);
            $arr = $this->unboxPtr($rt, $c, $pre, ' returned');
            $this->raiseUsed['TypeError'] = true;
            $cid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            $r = $this->call(ArrayRuntime::ENUM_ORDS, [$arr, $this->kInt($cid), $this->lit($pre), $this->sfx(' returned')], 'i');
            $this->checkExc($this->stmtLive);
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($c);
            }
            $this->ownDrops($n, '');
            return $r;
        }
        // a class only a docblock names is no php type: the returned object stands, whatever its class
        $this->looseObj = $this->fd->returnHint === '';
        $r = $this->unboxTo($rt, $c, $this->fnDisplay($this->fd) . '(): Return value must be of type ' . self::hintText($rt, $nul), ' returned', $nul);
        $this->looseObj = false;
        $this->truncTmp($mark);
        // (an enum or an Ffi\Ptr is a word, not a counted object: kind 'i')
        $ptr = $rt->kind === Type::KIND_ARRAY || ($rt->kind === Type::KIND_OBJ && self::kind($rt) === 'o');
        if ($ptr && !$own) {
            // the caller gets a +1: the payload of a borrowed cell takes a count of its own
            $this->call($rt->kind === Type::KIND_ARRAY ? ArrayRuntime::RETAIN : ObjectRuntime::RETAIN, [$r], '');
        } elseif ($own && !$ptr) {
            $this->cellDrop($c);
        }
        if ($rt->kind === Type::KIND_ARRAY && $rt->element !== null && $rt->element->kind === Type::KIND_CELL) {
            // a declared cell-element array reads its words as cells: a typed buffer (a reflection factory's) is
            // boxed per element first ({@see LowerBags::TOBAG}, which takes the +1)
            $this->late[self::TOBAG] = true;
            $this->emit(new LirOp('call', $r, [$r], 0, false, self::TOBAG));
            $this->checkExc($this->stmtLive);
        }
        $this->ownDrops($n, '');
        return $r;
    }

    /**
     * Cell `$c` into a typed slot `$t` (param / return): the `ARG_*` helper (php's coercive mode; TypeError
     * `<prefix>, <type><suffix>` otherwise). A string result is a fresh +1.
     */
    private function unboxTo(Type $t, int $c, string $prefix, string $suffix, bool $nullable = false): int
    {
        if ($nullable && ($t->kind === Type::KIND_STRING || ($t->kind === Type::KIND_OBJ && self::enumOf($t) === null))) {
            // `?string` / `?C` lower to string / object with null as Runtime::NULL_STR / 0: a null cell passes as that
            $d = $this->f->newVreg();
            $isNull = $this->f->newBlock();
            $notNull = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $notNull->id));
            $this->start($isNull);
            $this->emit(new LirOp('mov', $d, [$t->kind === Type::KIND_STRING ? $this->nullStr() : $this->kInt(0)]));
            $this->br($join);
            $this->start($notNull);
            $this->emit(new LirOp('mov', $d, [$this->unboxTo($t, $c, $prefix, $suffix)]));
            $this->start($join);
            return $d;
        }
        $k = $t->kind;
        if (($k === Type::KIND_ARRAY && self::cellElems($t)) || ($k === Type::KIND_OBJ && self::enumOf($t) === null && ($this->ct->has($t->class ?? '') || $this->ct->isInterface($t->class ?? '')))) {
            return $this->unboxPtr($t, $c, $prefix, $suffix);
        }
        $en = self::enumOf($t);
        if ($en !== null) {
            // an enum slot holds the case's ordinal: a cell holding one of its cases, else php's TypeError
            $tag = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $bad = $this->f->newBlock();
            $obj = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$tag], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $obj->id));
            $this->start($obj);
            $cid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            $this->emit(new LirOp('cbr', -1, [$this->cellCid($c), $this->kInt($cid)], 0, false, '', 'ne', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->raiseParts('TypeError', [[$this->lit($prefix . (\str_ends_with($prefix, ' ') ? '' : ', ')), 's'], [$c, 'v'], [$this->sfx($suffix), 's']]);
            $this->cur = $saved;
            $this->start($ok);
            return $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
        }
        // an `Ffi\Ptr` slot holds the address word (kind 'i'): an int cell, else php's TypeError
        $sym = $k === Type::KIND_INT || ($k === Type::KIND_OBJ && $t->class === 'Ffi\\Ptr') ? CellRuntime::ARG_INT : ($k === Type::KIND_FLOAT ? CellRuntime::ARG_FLOAT
            : ($k === Type::KIND_BOOL ? CellRuntime::ARG_BOOL : ($k === Type::KIND_STRING ? CellRuntime::ARG_STR : '')));
        if ($sym === '') {
            $this->reject('cell into a ' . $t->toString() . ' slot', '');
        }
        $this->raiseUsed['TypeError'] = true;
        if ($sym === CellRuntime::ARG_INT) {
            // an inline INT cell: its payload without the call
            $d = $this->f->newVreg();
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('mov', $d, [$this->intPayloadOr($c, $slow)]));
            $this->br($join);
            $this->start($slow);
            $this->emit(new LirOp('mov', $d, [$this->call($sym, [$c, $this->lit($prefix), $this->sfx($suffix)], 'i')]));
            $this->start($join);
            return $d;
        }
        return $this->call($sym, [$c, $this->lit($prefix), $this->sfx($suffix)], $k === Type::KIND_FLOAT ? 'f' : ($k === Type::KIND_STRING ? 's' : 'i'));
    }

    /**
     * Cell `$c` into an array / object slot `$t`: its payload (a borrow of the cell's count) when the tag (and for an
     * object the class) fits, else the boundary TypeError.
     */
    /** A param's class that only a docblock claims ({@see \Compile\Mir\Param::$docClassClaim}) is not checked against a cell argument: php checks no docblock. */
    private bool $looseObj = false;

    private function unboxPtr(Type $t, int $c, string $prefix, string $suffix): int
    {
        $isArr = $t->kind === Type::KIND_ARRAY;
        $bad = $this->f->newBlock();
        $tagOk = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $tg = $this->f->newVreg();
        $this->emit(new LirOp('asri', $tg, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $want = MemoryAbi::cellHeader($isArr ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT;
        $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt($want)], 0, false, '', 'eq', $tagOk->id, $bad->id));
        $this->start($tagOk);
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        if ($isArr) {
            $this->br($ok);
        } else {
            if ($this->looseObj) {
                $this->br($ok);
            } elseif (NativeLib::$building) {
                $this->importIsA((string)$t->class, $c, $ok, $bad);
            } else {
                $cid = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
                $this->cidIn($cid, $this->ct->idsOf((string)$t->class), $ok, $bad, [(string)$t->class]);
            }
        }
        $saved = $this->enterCold($bad);
        $this->raiseUsed['TypeError'] = true;
        $this->call(CellRuntime::ARG_FAIL, [$c, $this->lit($prefix), $this->sfx($suffix)], '');
        $this->checkExc($this->stmtLive);
        $this->emit(new LirOp('trap'));
        $this->cur = $saved;
        $this->start($ok);
        return $p;
    }

    /** php's name of a function in messages: `f`, `C::m` (the method's class is the longest class name `C__` prefixes). */
    private function fnDisplay(FunctionDef $fd): string
    {
        if (\str_starts_with($fd->name, '__closure_') && \ctype_digit(\substr($fd->name, 10))) {
            return $this->cloDisplay((int)\substr($fd->name, 10));
        }
        if (\str_starts_with($fd->name, '__closure_')) {
            return '{closure}';
        }
        if (\str_starts_with($fd->name, '__nat_bi_')) {
            return \substr($fd->name, 9);
        }
        // the longest class name `C` with the name `C__<method>`: the rightmost such `__`
        $name = $fd->name;
        $best = '';
        for ($p = \strlen($name) - 3; $p > 0; $p--) {
            if ($name[$p] === '_' && $name[$p + 1] === '_' && isset($this->ct->classes[\substr($name, 0, $p)])) {
                $best = \substr($name, 0, $p);
                break;
            }
        }
        if ($best === '') {
            return $fd->name;
        }
        return \ltrim($this->ct->classes[$best]->display(), '\\') . '::' . \substr($fd->name, \strlen($best) + 2);
    }

    /**
     * Argument `$a` for parameter `$pi` of `$fd` when either side is a cell: box into a cell param (an int
     * box or a fresh cell / string temp is given back after the call), or a cell into a typed param.
     */
    private function cellArg(FunctionDef $fd, int $pi, Node $a, int $line): int
    {
        $p = $fd->params[$pi];
        if (self::kind($p->type) === 'c') {
            [$c, $raw] = $this->boxNode($a);
            if ($this->cellOwned($a)) {
                $this->holdArg($c, 'c', $c);
            } elseif ($raw >= 0 && $this->rawRel($a) !== '') {
                $this->holdArg($c, $this->rawRel($a), $raw);
            }
            return $c;
        }
        [$c, $raw] = $this->boxNode($a);
        $own = $this->cellOwned($a);
        // a fresh typed value boxed for the coercion (a cell receiver's argument, {@see LowerCellObjects::cellRecvArgs})
        $rel = $own || self::kind(self::under($a)->type) === 'c' ? '' : $this->rawRel($a);
        $mark = \count($this->tmpV);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        if ($rel !== '') {
            $this->pushTmp($raw, $rel);
        }
        // php names the call site only for a user function: not for a stdlib / prelude body (an internal function)
        $cut = \strpos($fd->name, '$');
        $internal = $fd->isPrelude || isset(StdlibSource::$internal['f:' . \strtolower($cut === false ? $fd->name : \substr($fd->name, 0, $cut))]);
        $suffix = ' given' . (!$internal && $this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : '');
        $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
        if (self::typedElems($p->type)) {
            // a typed-element array parameter (`int[]`): the array's elements converted to that class, a +1
            // copy the call gives back
            $pre = $this->fnDisplay($fd) . '(): Argument #' . (string)($pi + 1 - (\count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0)) . ' ($' . $p->name . ') must be of type '
                . self::hintText($p->type, $nul);
            $arr = $this->unboxPtr($p->type, $c, $pre, $suffix);
            $this->claimCheck($fd, $pi, $arr);
            $this->raiseUsed['TypeError'] = true;
            $v = $this->typedConv($arr, $p->type, $this->lit($pre), $this->sfx($suffix));
            $this->checkExc($this->stmtLive);
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($c);
            }
            if ($rel !== '') {
                $this->releaseKind($rel, $raw);
            }
            $this->holdArg($v, 'a', $v);
            return $v;
        }
        $ak = self::kind(self::under($a)->type);
        if ($p->type->kind === Type::KIND_ARRAY && self::enumElems($p->type) && $ak !== 'a' && $ak !== 'c') {
            // an enum array parameter (ordinals) handed a scalar: a dispatch arm no run reaches (a cell receiver's
            // other class, `DateTimeImmutable|false` → `Io\Poll\Watcher::modify`); the tag check raises php's TypeError
            $v = $this->unboxPtr(Type::vec(Type::cell()), $c, $this->fnDisplay($fd) . '(): Argument #' . (string)($pi + 1 - (\count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0))
                . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, $nul), $suffix);
            $this->truncTmp($mark);
            if ($own || $rel !== '') {
                $this->holdArg($v, $own ? 'c' : $rel, $own ? $c : $raw);
            }
            return $v;
        }
        if (self::enumArrayParam($p->type) !== null) {
            // an enum array parameter (ordinals) handed a cell: its elements must be cases of the enum, converted to
            // ordinals in a +1 copy the call gives back ({@see ArrayRuntime::ENUM_ORDS})
            $en = self::enumArrayParam($p->type);
            $pre = $this->fnDisplay($fd) . '(): Argument #' . (string)($pi + 1 - (\count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0)) . ' ($' . $p->name . ') must be of type '
                . self::hintText($p->type, $nul);
            $arr = $this->unboxPtr($p->type, $c, $pre, $suffix);
            $this->raiseUsed['TypeError'] = true;
            $cid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            $v = $this->call(ArrayRuntime::ENUM_ORDS, [$arr, $this->kInt($cid), $this->lit($pre), $this->sfx($suffix)], 'i');
            $this->checkExc($this->stmtLive);
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($c);
            }
            if ($rel !== '') {
                $this->releaseKind($rel, $raw);
            }
            $this->holdArg($v, 'a', $v);
            return $v;
        }
        $borrow = $this->borrowStr && $p->type->kind === Type::KIND_STRING && !$own && $rel === '' && !$nul;
        $d = -1;
        $h = -1;
        if ($borrow) {
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            // a string cell is its own payload: read by borrow, nothing to give back (the held word is the immortal empty string)
            $d = $this->f->newVreg();
            $h = $this->f->newVreg();
            $fast = $this->f->newBlock();
            $tg = $this->f->newVreg();
            $this->emit(new LirOp('asri', $tg, [$c], MemoryAbi::CELL_TAG_SHIFT));
            $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'eq', $fast->id, $slow->id));
            $this->start($fast);
            $this->emit(new LirOp('mov', $d, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)]));
            $this->emit(new LirOp('mov', $h, [$this->nullStr()]));
            $this->br($join);
            $this->start($slow);
        }
        $this->looseObj = $p->docClassClaim;
        $v = $this->unboxTo($p->type, $c, $this->fnDisplay($fd) . '(): Argument #' . (string)($pi + 1 - (\count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0)) . ' ($' . $p->name . ') must be of type '
            . self::hintText($p->type, $nul), $suffix, $nul || $this->internalArg);
        $this->looseObj = false;
        if ($borrow) {
            $this->emit(new LirOp('mov', $d, [$v]));
            $this->emit(new LirOp('mov', $h, [$v]));
            $this->start($join);
            $this->truncTmp($mark);
            $this->holdArg($d, 's', $h);
            return $d;
        }
        $this->truncTmp($mark);
        if ($p->type->kind === Type::KIND_ARRAY && $p->type->element?->kind === Type::KIND_CELL && !$fd->isPrelude && !StdlibSource::owns($fd->name)
            && !\str_starts_with($fd->name, '__') && !$p->byRef) {
            // a user function's by-value cell-element parameter (`array<string, mixed>`) handed a typed buffer (a literal of strings through an
            // erased `array`): the callee reads its elements as cells, so it gets a cell-hinted copy; either way an owned
            // word the call gives back (internal callees, which may write through a borrowed buffer, are left alone)
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$v]));
            $conv = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $keep = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $join->id, $chk->id));
            $this->start($chk);
            if ($this->readsOnly($fd, $p->name)) {
                // a callee that only reads the param (element reads, isset, count, a by-value foreach) reads by the
                // buffer's hint: the typed buffer itself, no copy per call ({@see readsOnly})
                $this->br($keep);
            } else {
                $h = $this->aluK('andi', $this->ldw($v, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
                $chk2 = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $keep->id, $chk2->id));
                $this->start($chk2);
                $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $keep->id, $conv->id));
                $this->start($conv);
                $this->call(ArrayRuntime::RETAIN, [$v], '');
                $this->emit(new LirOp('call', $d, [$v], 0, false, ArrayRuntime::CELLIFY));
                $this->checkExc($this->stmtLive);
                $this->br($join);
            }
            $this->start($keep);
            $this->call(ArrayRuntime::RETAIN, [$v], '');
            $this->br($join);
            $this->start($join);
            if ($own) {
                $this->cellDrop($c);
            }
            if ($rel !== '') {
                $this->releaseKind($rel, $raw);
            }
            $this->holdArg($d, 'a', $d);
            return $d;
        }
        if (($p->type->kind === Type::KIND_ARRAY || $p->type->kind === Type::KIND_OBJ) && ($own || $rel !== '')) {
            // an array / object payload borrows the cell's (or the boxed temp's) count: given back after the call
            $this->holdArg($v, $own ? 'c' : $rel, $own ? $c : $raw);
            return $v;
        }
        if ($own) {
            $this->cellDrop($c);
        }
        if ($rel !== '') {
            $this->releaseKind($rel, $raw);
        }
        if ($p->type->kind === Type::KIND_STRING) {
            $this->holdArg($v, 's', $v);
        }
        return $v;
    }

    /** @var array<string, bool> {@see readsOnly}, by callee and param name */
    private array $readsOnlyMemo = [];

    /**
     * Does `$fd` only read its param `$name`: element reads, isset, count, a by-value foreach — never a write, a store
     * into another place, an argument, a return, a reference or a capture? Such a callee reads a cell-element param by
     * the buffer's hint, so a typed buffer is handed over as it is.
     */
    private function readsOnly(FunctionDef $fd, string $name): bool
    {
        return $this->readsOnlyMemo[$fd->name . '$' . $name] ??= $fd->body !== null && self::roWalk($fd->body, $name, 0);
    }

    /**
     * {@see readsOnly} over `$n`. `$ctx`: 0 a value position (a bare read of the param escapes), 1 the base of a read
     * (an element read, a foreach subject, count), 2 a write or argument position (an element chain rooted there may
     * be written).
     */
    private static function roWalk(Node $n, string $name, int $ctx): bool
    {
        if ($n instanceof LoadLocal) {
            return $n->name !== $name || $ctx === 1;
        }
        if ($n instanceof \Compile\Mir\MemoryOp_) {
            // the ownership plan's bookkeeping (`mem_own_local_b`, `mem_drop`): names the local, uses no value
            return true;
        }
        if ($n instanceof \Compile\Mir\ArrayAccess_) {
            return self::roWalk($n->array, $name, $ctx === 2 ? 2 : 1) && self::roWalk($n->index, $name, 0);
        }
        if ($n instanceof StoreLocal) {
            // the foreach lowering's subject temp is read only as the loop's subject
            return $n->name !== $name && self::roWalk($n->value, $name, \str_starts_with($n->name, '__fe_subj_') ? 1 : 0);
        }
        if ($n instanceof \Compile\Mir\StoreElement) {
            return self::roWalk($n->array, $name, 2) && self::roWalk($n->index, $name, 0) && self::roWalk($n->value, $name, 0);
        }
        if ($n instanceof \Compile\Mir\Unset_) {
            foreach ($n->targets as $t) {
                if (!self::roWalk($t, $name, 2)) {
                    return false;
                }
            }
            return true;
        }
        if ($n instanceof \Compile\Mir\Foreach_) {
            return $n->keyVar !== $name && $n->valueVar !== $name && self::roWalk($n->array, $name, $n->byRef ? 2 : 1)
                && self::roWalk($n->body, $name, 0);
        }
        if (($n instanceof IncDec && $n->name === $name) || ($n instanceof \Compile\Mir\MirCatch && $n->var === $name)
            || ($n instanceof \Compile\Mir\StaticLocalDecl_ && $n->name === $name)) {
            return false;
        }
        if ($n instanceof \Compile\Mir\RefAlias_ || $n instanceof \Compile\Mir\RefBind_ || $n instanceof \Compile\Mir\RefAddr_
            || $n instanceof \Compile\Mir\RefCell_ || $n instanceof \Compile\Mir\Closure_) {
            return false;
        }
        $args = null;
        if ($n instanceof \Compile\Mir\Call) {
            $fn = \strtolower($n->function);
            if (($fn === 'count' || $fn === 'sizeof') && \count($n->args) === 1) {
                return self::roWalk($n->args[0], $name, 1);
            }
            if ($fn === 'get_defined_vars' || $fn === 'func_get_args' || $fn === 'compact' || $fn === 'extract') {
                return false;
            }
            $args = $n->args;
        } elseif ($n instanceof \Compile\Mir\MethodCall_ || $n instanceof StaticCall_ || $n instanceof \Compile\Mir\NewObj || $n instanceof \Compile\Mir\Invoke_) {
            $args = $n->args;
        }
        foreach ($n->children() as $ch) {
            $inArgs = false;
            if ($args !== null) {
                foreach ($args as $a) {
                    if ($a === $ch) {
                        $inArgs = true;
                        break;
                    }
                }
            }
            if (!self::roWalk($ch, $name, $inArgs ? 2 : 0)) {
                return false;
            }
        }
        return true;
    }

    /**
     * An array type whose elements are one non-cell class {@see ArrayRuntime::TYPED} can convert cells into:
     * int / float / bool / string, a class (not an enum), an array of cells, an array of such arrays ({@see typedConv}).
     */
    private static function typedElems(Type $t): bool
    {
        if ($t->kind !== Type::KIND_ARRAY || self::cellElems($t)) {
            return false;
        }
        $el = $t->element;
        if ($el === null || self::enumOf($el) !== null) {
            return false;
        }
        $k = self::kind($el);
        return $k === 'i' || $k === 'f' || $k === 's' || ($k === 'o' && $el->kind === Type::KIND_OBJ) || ($k === 'a' && (self::cellElems($el) || self::typedElems($el)));
    }

    /** The enum of a one-level enum array type (`Level[]`, ordinals under the INT hint), else null. */
    private static function enumArrayParam(Type $t): ?EnumDef
    {
        return $t->kind === Type::KIND_ARRAY && $t->element !== null ? self::enumOf($t->element) : null;
    }

    /** The boundary message's prefix for a conversion with no argument of its own: `f(): <what> must be of type T, `. */
    private function convPre(Type $t, string $what = 'Value'): int
    {
        return $this->lit($this->fnDisplay($this->fd) . '(): ' . $what . ' must be of type ' . self::hintText($t, false) . ', ');
    }

    /**
     * Array `$a` (borrowed) converted to {@see typedElems} type `$t`: {@see ArrayRuntime::TYPED}, or TYPED_DEEP over the
     * level hints of a nested one (`array<string, int[]>`: ARR, INT). +1, or 0 with php's TypeError (`$site` . type . `$suffix`).
     * `$cells`: the arrays below that `$t` types cell-elemented have their raw elements boxed too.
     */
    private function typedConv(int $a, Type $t, int $site, int $suffix, bool $cells = false): int
    {
        /** @var int[] $hints */
        $hints = [];
        for ($el = $t->element; $el !== null && $el->kind === Type::KIND_ARRAY && !self::cellElems($el); $el = $el->element) {
            $hints[] = MemoryAbi::ARRAY_ELEM_HINT_ARR;
        }
        $hints[] = self::hintOf($el ?? Type::cell());
        if ($cells && $el !== null && $el->kind === Type::KIND_ARRAY) {
            $hints[] = MemoryAbi::ARRAY_ELEM_HINT_CELL;
        }
        if (\count($hints) === 1) {
            return $this->call(ArrayRuntime::TYPED, [$a, $this->kInt($hints[0]), $site, $suffix], 'i');
        }
        $desc = '';
        foreach ($hints as $h) {
            $desc .= \chr($h);
        }
        return $this->call(ArrayRuntime::TYPED_DEEP, [$a, $this->lit($desc . "\xFF"), $site, $suffix], 'i');
    }

    /**
     * The boundary message's suffix: literal `$s`, but in a thunk the call site record's (`" given, called in F on
     * line N"` for a user caller, `" given"` for an internal one, {@see LowerClosures::dynSiteRec}).
     */
    private function sfx(string $s): int
    {
        if (isset(self::$thunks[$this->fn]) && $s === ' given') {
            return $this->ldw($this->ldw($this->adrSym(self::DYN_SITE), 0), 8);
        }
        return $this->lit($s);
    }

    /** A string operand that may hold the `?string` null: a nullable param read, a nullable-result call. */
    private function mayNullStr(Node $n): bool
    {
        if ($n instanceof LoadLocal && isset($this->paramNames[$n->name])) {
            foreach ($this->fd->params as $p) {
                if ($p->name === $n->name) {
                    return $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
                }
            }
        }
        if ($n instanceof \Compile\Mir\Call) {
            $fd = $this->callees[$n->function] ?? null;
            return $fd !== null && $fd->returnNullHinted;
        }
        return false;
    }

    /** TypeCheck's `(string)` (keepNull) of a cell bound to a `string` param: the boundary helper does that conversion, with php's message. */
    private function peelArgCast(Node $a, string $pk): Node
    {
        if ($pk === 's' && $a instanceof Cast && $a->keepNull && self::kind($a->operand->type) === 'c') {
            return $a->operand;
        }
        return $a;
    }

    private function holdArg(int $v, string $rel, int $raw): void
    {
        $this->pushTmp($raw, $rel);
        $this->cellArgRel[$v] = $rel;
        $this->cellArgRaw[$v] = $raw;
    }

    /** After the call: give back what {@see cellArg} owns for arg vreg `$v`; true when it was one. */
    private function cellArgDone(int $v): bool
    {
        if (!isset($this->cellArgRel[$v])) {
            return false;
        }
        $this->releaseKind($this->cellArgRel[$v], $this->cellArgRaw[$v]);
        unset($this->cellArgRel[$v], $this->cellArgRaw[$v]);
        return true;
    }

    /** A cell ternary: owned on every arm ({@see Ownership::condOwnedTemp}): a fresh arm moves in, a borrowed one is co-owned. */
    private function cellTernary(Ternary $n): int
    {
        // an erased `Closure` conditional the plan borrowed: built owned, held by the site to the frame's exit (as
        // {@see cellCoalesce}) so the consumer borrows it
        $erased = isset($this->own->borrowedConds[\spl_object_id($n)]);
        if (!$erased && !$this->own->condOwnedTemp($n)) {
            return $this->cellTernaryBorrowed($n);
        }
        $d = $this->cellTernaryOwned($n);
        if ($erased) {
            $this->holdFrameResult($d);
        }
        return $d;
    }

    private function cellTernaryOwned(Ternary $n): int
    {
        if ($n->then === null) {
            return $this->cellElvis($n);
        }
        $d = $this->cellMark($this->f->newVreg());
        $thenB = $this->f->newBlock();
        $elseB = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->cond($n->cond, $thenB, $elseB);
        $this->start($thenB);
        $this->cellArm($n->then, $d);
        $this->br($join);
        $this->start($elseB);
        $this->cellArm($n->else_, $d);
        $this->start($join);
        return $d;
    }

    /**
     * A conditional the plan leaves borrowed (`$x = $c ? throw_error(...) : $x`, the prelude's synthesized
     * coercions): every arm a borrow or a raise that never completes.
     */
    /** Is every arm of `$n` a borrow or a raise, through nested conditionals (TypeCheck's array-property guard nests one)? */
    private function borrowedArms(Ternary $n): bool
    {
        foreach ([$n->then, $n->else_] as $arm) {
            while ($arm instanceof \Compile\Mir\Block && $arm->stmts !== []) {
                // TypeCheck's guard arm: the message built into a temp, then the raise
                $arm = $arm->stmts[\count($arm->stmts) - 1];
            }
            if ($arm instanceof Ternary && $arm->type->kind === Type::KIND_CELL && $arm->then !== null && !$this->own->condOwnedTemp($arm)) {
                if (!$this->borrowedArms($arm)) {
                    return false;
                }
                continue;
            }
            if ($arm === null || ($this->cellOwned($arm) && !($arm instanceof \Compile\Mir\Call && \str_starts_with($arm->function, '__mir_throw')))) {
                return false;
            }
        }
        return true;
    }

    private function cellTernaryBorrowed(Ternary $n): int
    {
        if (!$this->borrowedArms($n)) {
            // an owned arm in a conditional the plan leaves borrowed (an arm the front end could not type: a method
            // call on a string, an assignment): every arm boxed owned, the site holds the +1 (as {@see ternArm})
            $d = $this->cellTernaryOwned($n);
            $this->holdFrameResult($d);
            return $d;
        }
        $d = $this->cellMark($this->f->newVreg());
        $thenB = $this->f->newBlock();
        $elseB = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->cond($n->cond, $thenB, $elseB);
        $this->start($thenB);
        $this->emit(new LirOp('mov', $d, [$this->cellOf($n->then)]));
        $this->br($join);
        $this->start($elseB);
        $this->emit(new LirOp('mov', $d, [$this->cellOf($n->else_)]));
        $this->start($join);
        return $d;
    }

    /** `$c ?: $e` over a cell: the condition value IS the first arm (evaluated once); the else arm drops what it owned. */
    private function cellElvis(Ternary $n): int
    {
        $cond = $n->cond;
        $d = $this->cellMark($this->f->newVreg());
        [$c, $raw] = $this->boxNode($cond);
        $t = $this->cellTruthyOf($c, false);
        $thenB = $this->f->newBlock();
        $elseB = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'ne', $thenB->id, $elseB->id));
        $this->start($thenB);
        $this->cellArmOf($cond, $c, $raw, $d);
        $this->br($join);
        $this->start($elseB);
        $this->dropBoxed($cond, $c, $raw);
        $this->cellArm($n->else_, $d);
        $this->start($join);
        return $d;
    }

    /** What `boxNode($n)` made owns and nobody took: a fresh cell temp / int box, a fresh string / array / object. */
    private function dropBoxed(Node $n, int $c, int $raw): void
    {
        if ($this->cellOwned($n)) {
            $this->cellDrop($c);
        } elseif ($raw >= 0 && $this->rawRel($n) !== '') {
            $this->releaseKind($this->rawRel($n), $raw);
        }
    }

    /**
     * `$a ?? $b` over a cell result: a cell left is tested against null, a `$arr[$k]` left probes the
     * element (a missing key is not a read: no OutOfBoundsException) and tests the element. Owned on
     * every arm like {@see cellTernary}.
     */
    private function cellCoalesce(\Compile\Mir\NullCoalesce_ $n, bool $owned = false): int
    {
        // `$owned`: the caller takes the owned cell and converts it ({@see LowerArrays::coalesceViaCell})
        // a borrowed result (the plan drops nothing of it): built owned, then held by the site so the consumer borrows it
        $hold = !$owned && !$this->own->condOwnedTemp($n);
        $l = $n->left;
        $d = $this->cellMark($this->f->newVreg());
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        $freshB = false;
        $markB = 0;
        $ab = -1;
        $sv = -1;
        if ($l instanceof \Compile\Mir\ArrayAccess_) {
            // (an uninitialized typed array property holds the empty buffer: `$this->r[$k] ??= v` reads it as not set, no Error)
            $this->quietInit = $l->array instanceof \Compile\Mir\PropertyAccess_ && self::kind($l->array->type) === 'a';
            // `(array) $o)['k'] ?? d`: the fresh array is held across the probe and the arms, released at the join
            $freshB = $this->freshArr($l->array) && !($l->array instanceof \Compile\Mir\ArrayAccess_);
            $markB = \count($this->tmpV);
            if (self::kind($l->array->type) === 's' && $this->freshStr($l->array)) {
                // `f()[$i] ?? d` over a fresh string: held in a synthetic local across the probe and the arms, released at the join
                $sv = $this->expr($l->array);
                $this->pushTmp($sv, 's');
                $tn = "\0sbase" . (string)$this->kfN++;
                $this->locals[$tn] = $sv;
                $this->localKind[$tn] = 's';
                $l = new \Compile\Mir\ArrayAccess_(new LoadLocal($tn, $l->array->type), $l->index, $l->type);
            }
            if ($freshB) {
                $ab = $this->expr($l->array);
                $this->pushTmp($ab, 'a');
                $this->probeFresh = [$l->array, $ab];
            }
            [$c, $raw] = $this->probeElem($l, $no);
            $this->probeFresh = null;
            $this->quietInit = false;
            $this->cellArmOf($l, $c, $raw, $d);
        } else {
            // `$o->p ?? d` is php's isset: an undefined property reads as null, no Error
            $pc = $l instanceof \Compile\Mir\PropertyAccess_ ? \ltrim((string)($l->object->type->class ?? ''), '\\') : '';
            // (a cell slot too when it may be uninitialized, `?int $n;`: its zero word is no cell)
            if ($l instanceof \Compile\Mir\PropertyAccess_ && (self::kind($l->type) !== 'c' || $this->asksIsset($l) || ($this->ct->has($pc) && $this->ct->classes[$pc]->initChecked($l->property)))
                && self::kind($l->object->type) === 'o' && self::pureRecv($l->object)) {
                // a typed slot: uninitialized (or a subclass without it, or a null link of the receiver chain) is not set, no read
                $set = $this->f->newBlock();
                $quiet0 = $this->quietProp;
                $this->quietProp = true;
                $h = $this->propIsset($l);
                $this->quietProp = $quiet0;
                $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $set->id, $no->id));
                $this->start($set);
            } elseif ($l instanceof \Compile\Mir\StaticProp_ && self::kind($l->type) === 'a' && !\str_starts_with($l->global, '@g_')) {
                // `self::$table ??= require …` over an array static with no default: unset while its buffer is the null
                // one, as isset() and the typed `??` read it ({@see coalesce})
                $set = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->ldw($this->staticSlot($l->global, 'a'), 0)], 0, true, '', 'eq', $no->id, $set->id));
                $this->start($set);
            }
            $quiet = $this->quietProp;
            $this->quietProp = $quiet || $l instanceof \Compile\Mir\PropertyAccess_ || $l instanceof \Compile\Mir\DynProp_;
            [$c, $raw] = $this->boxNode($l);
            $this->quietProp = $quiet;
            $k = $this->kInt(MemoryAbi::CELL_NULL);
            $this->emit(new LirOp('cbr', -1, [$c, $k], 0, false, '', 'eq', $no->id, $yes->id));
            $this->start($yes);
            $this->cellArmOf($l, $c, $raw, $d);
        }
        $this->br($join);
        $this->start($no);
        $this->cellArm($n->right, $d);
        $this->start($join);
        if ($freshB) {
            $this->truncTmp($markB);
            $this->releaseKind('a', $ab);
        }
        if ($sv >= 0) {
            $this->truncTmp($markB);
            $this->releaseKind('s', $sv);
        }
        if ($hold) {
            $this->holdFrameResult($d);
        }
        return $d;
    }

    /**
     * The property level of a probed chain (`isset($a[$k]->l[…])`, `?? d`) whose receiver is an element {@see probeObjElem}
     * can probe: the base itself, or the property read SpillFreshBases spilled into a `__fb_` local. null otherwise.
     */
    private function probedProp(Node $base): ?\Compile\Mir\PropertyAccess_
    {
        if ($base instanceof \Compile\Mir\StoreLocal && \str_starts_with($base->name, '__fb_')) {
            $base = $base->value;
        }
        return $base instanceof \Compile\Mir\PropertyAccess_ && $base->object instanceof \Compile\Mir\ArrayAccess_ && $this->probeObjOk($base->object)
            ? $base : null;
    }

    /** Can {@see probeObjElem} probe `$oa` (an element of a held array: an erased one, or a raw object)? */
    private function probeObjOk(\Compile\Mir\ArrayAccess_ $oa): bool
    {
        if (self::kind($oa->array->type) !== 'a' || $this->freshArr($oa->array)) {
            return false;
        }
        $ok = self::kind($oa->type);
        return $ok === 'c' || ($ok === 'o' && self::elemKind($oa->array->type) === 'o');
    }

    /**
     * The receiver element of a probed property chain (`isset($a[$k]->p[...])`), a missing or null one going to `$no`:
     * [vreg, 'o'] of a raw object element, [cell, 'c'] of an erased one; null when the element is neither.
     * @return array{0: int, 1: string}|null
     */
    private function probeObjElem(\Compile\Mir\ArrayAccess_ $oa, LirBlock $no): ?array
    {
        if (!$this->probeObjOk($oa)) {
            return null;
        }
        if (self::kind($oa->type) === 'c') {
            return [$this->probeElem($oa, $no)[0], 'c'];
        }
        $a = $this->arrBase($oa->array);
        $kk = $this->keyKind($oa->index);
        $key = $this->expr($oa->index);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->freshKey($oa->index, $kk, $key);
        $hit = $this->f->newBlock();
        $nz = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $no->id, $hit->id));
        $this->start($hit);
        $o = $this->ldw($p, 0);
        $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $no->id, $nz->id));
        $this->start($nz);
        return [$o, 'o'];
    }

    /**
     * `$arr[$k]` as a probe: [element boxed as a cell, the raw value under it (-1 for a cell / float)];
     * control goes to `$no` when the key is missing or a cell element is null.
     * @return int[]
     */
    private function probeElem(\Compile\Mir\ArrayAccess_ $l, LirBlock $no): array
    {
        if ($l->array instanceof \Compile\Mir\ArrayAccess_ && $l->array->type->kind === Type::KIND_UNKNOWN && self::kind($l->array->type) === ''
            && self::cellElems($l->array->array->type)) {
            // a level of an erased-element array the front end left untyped (`isset($maps[$k][$v])`): a cell level
            $lv = clone $l->array;
            $lv->type = Type::cell();
            $l = clone $l;
            $l->array = $lv;
        }
        if (\in_array(self::kind($l->array->type), ['i', 'f'], true) && $l->array->type->class !== 'Ffi\\Ptr') {
            // an element of an int / float / bool (the arm of a dynamic name whose slot is a scalar): never set, nothing raised by the probe
            $this->br($no);
            $this->start($this->f->newBlock());
            return [$this->cellConst(MemoryAbi::CELL_NULL), $this->kInt(0)];
        }
        if ($this->unsetFetch && self::kind($l->array->type) === 'o') {
            // a nested unset's level of an object the front end typed: its offsetGet ({@see cellOffsetProbe} boxes it)
            return $this->cellOffsetProbe($l, $no);
        }
        $oc = \ltrim((string)($l->array->type->class ?? ''), '\\');
        if ((self::kind($l->array->type) === 'o' || self::enumOf($l->array->type) !== null) && $oc !== ''
            && (self::enumOf($l->array->type) !== null || ($this->ct->has($oc) && $this->ct->methodFn($oc, 'offsetGet') === ''))) {
            // `$o['k'] ?? d` / isset over an object that is no ArrayAccess (a monomorphized clone's arm, `array_column`
            // over enum cases): php's Error, the probe's value never reached
            $this->raiseUsed['Error'] = true;
            $this->raise('Error', $this->lit('Cannot use object of type ' . ($this->ct->has($oc) ? \ltrim($this->ct->classes[$oc]->display(), '\\') : $oc) . ' as array'), false);
            $this->start($this->f->newBlock());
            $this->br($no);
            $this->start($this->f->newBlock());
            return [$this->cellConst(MemoryAbi::CELL_NULL), $this->kInt(0)];
        }
        if (self::kind($l->array->type) === 'o' && $oc !== '' && (($this->ct->has($oc) && $this->ct->methodFn($oc, 'offsetGet') !== '') || $this->ct->isA($oc, 'ArrayAccess'))) {
            // `isset($o['a']['b'])` / `$o['a'] ?? d` over an ArrayAccess object the front end typed: offsetExists, then
            // offsetGet, as over a cell holding it
            return $this->cellOffsetProbe($l, $no);
        }
        if (self::kind($l->array->type) === 's' && !$this->freshStr($l->array) && self::pureRecv($l->array)) {
            // `$uri[$i] ?? null` with a cell key or a cell result: php's isset of the offset (its key rules), then the byte
            // (an immortal one-byte string)
            $k = $this->strKeyed($l, 'isset');
            if ($k === null) {
                $this->br($no);
                $this->start($this->f->newBlock());
                return [$this->cellConst(MemoryAbi::CELL_NULL), $this->kInt(0)];
            }
            $yes = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->strOffsetSet($k)], 0, true, '', 'ne', $yes->id, $no->id));
            $this->start($yes);
            $b = $this->call(StdRuntime::STR_AT, [$this->expr($k->array), $this->expr($k->index)], 's');
            return [$this->boxPayload($b, MemoryAbi::CELL_TAG_PTR), $b];
        }
        if (($pp = $this->probedProp($l->array)) !== null) {
            // `$a[$k]->l['x'] ?? d`: a missing / null element answers `$no`, never a property read of null; the
            // element is bound to a synthetic local and the probe goes on over the property read
            $oa = $pp->object;
            $o = $this->probeObjElem($oa, $no);
            $tmp = '__pe' . (string)$this->kfN++;
            $this->localKind[$tmp] = $o[1];
            $this->locals[$tmp] = $o[0];
            $pp->object = new LoadLocal($tmp, $oa->type);
            $r = $this->probeElem($l, $no);
            $pp->object = $oa;
            return $r;
        }        if (self::kind($l->array->type) === 'c' && $this->anyClassIs('ArrayAccess') && !($l->array instanceof LoadLocal && \str_starts_with($l->array->name, "\0crecv"))) {
            return $this->cellOffsetProbe($l, $no);
        }
        if (self::kind($l->array->type) === 'c') {
            // a nested probe (`isset($c['a']['b'])`): an absent outer level answers false too, never raises
            $inner = $l->array instanceof \Compile\Mir\ArrayAccess_ ? $this->probeElem($l->array, $no)[0] : -1;
            if ($this->unsetFetch) {
                // a level a nested unset fetches (FETCH_DIM_UNSET): null unsets nothing, an array goes on, another
                // class raises php's Error
                if ($inner < 0 && $this->cellOwned($l->array)) {
                    $this->reject('element read off a fresh cell temp', '');
                }
                $inner = $inner >= 0 ? $inner : $this->cellOf($l->array);
                $go = $this->f->newBlock();
                $chk = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$inner, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $chk->id));
                $this->start($chk);
                $this->unsetNonArray($inner, $this->aluK('asri', $inner, MemoryAbi::CELL_TAG_SHIFT), $go, $l->index);
            }
            $r = $this->cellElemCall($l, 16, $inner);
            $ok = $this->f->newBlock();
            $yes = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$r, $this->kInt(CellRuntime::MISSING)], 0, false, '', 'eq', $no->id, $yes->id));
            $this->start($yes);
            $this->emit(new LirOp('cbr', -1, [$r, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $ok->id));
            $this->start($ok);
            return [$r, -1];
        }
        if ($l->array instanceof \Compile\Mir\ArrayAccess_ && $l->array->type->kind === Type::KIND_ARRAY && self::kind($l->array->array->type) === 'a') {
            // a nested probe over typed levels (`$t[2]['f'] ?? d`): an absent outer level answers `$no` too, never raises
            $a = $this->probeElem($l->array, $no)[1];
        } else {
            if ($this->freshArr($l->array)) {
                if ($this->probeFresh === null || $this->probeFresh[0] !== $l->array) {
                    $this->reject('?? on a fresh array temp', '');
                }
                $a = $this->probeFresh[1];
            } else {
                $a = $this->arrBase($l->array);
            }
        }
        $kk = $this->keyKind($l->index);
        $key = $this->expr($l->index);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->freshKey($l->index, $kk, $key);
        $yes = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($yes);
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$p], 0));
        $t = $l->type;
        if ($t->kind === Type::KIND_CELL) {
            // a cell read: made by the buffer's hint — an erased array's element, and a typed one read as a cell (an
            // `assoc[string, assoc[…]]` holds raw array words; a `cell` element type does not prove a CELL buffer either,
            // {@see erasedRead})
            $c = $this->elemCellRead($w, $this->ldw($a, MemoryAbi::ARRAY_FLAGS_OFFSET));
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $ok->id));
            $this->start($ok);
            return [$c, -1];
        }
        $be = $l->array->type->element;
        if (($be === null || $be->kind === Type::KIND_CELL || $be->kind === Type::KIND_UNKNOWN) && self::enumOf($t) === null
            && ($t->kind === Type::KIND_ARRAY || $t->kind === Type::KIND_STRING || $t->kind === Type::KIND_OBJ || $t->kind === Type::KIND_INT)) {
            // a field the front end typed (a shape) over a cell buffer: the element is a cell, checked against the claim
            // ({@see shapeGuard}); its payload is the raw word a typed level goes on with
            $c = $this->elemCellRead($w, $this->ldw($a, MemoryAbi::ARRAY_FLAGS_OFFSET));
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $ok->id));
            $this->start($ok);
            if ($l->shapeCheck !== 0) {
                $this->shapeGuard($l, $c);
            }
            return [$c, $t->kind === Type::KIND_INT ? $this->call(CellRuntime::TO_INT, [$c], 'i') : $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)];
        }
        if ($t->kind === Type::KIND_FLOAT) {
            return [$this->boxFloat($this->fromWord($t, $w)), -1];
        }
        if ($t->kind === Type::KIND_INT) {
            return [$this->boxInt($w), $w];
        }
        if ($t->kind === Type::KIND_OBJ && self::enumOf($t) === null) {
            // an object element: a null slot (the null object) is not set
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $no->id, $ok->id));
            $this->start($ok);
            return [$this->boxPayload($w, MemoryAbi::CELL_TAG_OBJ), $w];
        }
        $tag = $t->kind === Type::KIND_BOOL ? MemoryAbi::CELL_TAG_BOOL : ($t->kind === Type::KIND_STRING ? MemoryAbi::CELL_TAG_PTR
            : ($t->kind === Type::KIND_ARRAY ? MemoryAbi::CELL_TAG_ARRAY : -1));
        if ($tag < 0) {
            $this->reject('?? over elements of', $t->toString());
        }
        return [$this->boxPayload($w, $tag), $w];
    }

    /**
     * `$base[$k]` over a cell base through {@see CellRuntime::ELEM}: the borrowed element cell, or
     * {@see CellRuntime::MISSING}. `$flags` 16: a probe. A fresh base temp is refused (the element is a
     * borrow of it, as with a typed array).
     */
    private function cellElemCall(\Compile\Mir\ArrayAccess_ $n, int $flags, int $c = -1): int
    {
        if ($c < 0) {
            $n = $this->heldBase($n);
        }
        if ($c < 0) {
            $c = $this->cellOf($n->array);
        }
        $kk = $this->keyKind($n->index);
        $key = $this->expr($n->index);
        $mark = \count($this->tmpV);
        if ($kk === 's' && $this->freshStr($n->index)) {
            $this->pushTmp($key, 's');
        }
        $this->raiseUsed['TypeError'] = true;
        $r = $this->call(CellRuntime::ELEM, [$c, $key, $this->kInt($flags | ($kk === 'i' ? 0 : ($kk === 's' ? 1 : 2)))], 'c');
        $this->holdMintedElem($r, -1, $c);
        $this->truncTmp($mark);
        $this->freshKey($n->index, $kk, $key);
        return $r;
    }

    /** `$cell[$k]` read: the element (a borrow), `OutOfBoundsException` for an absent key (php's warning text, as for typed arrays). */
    private function cellBaseGet(\Compile\Mir\ArrayAccess_ $n): int
    {
        $n = $this->heldBase($n);
        $c = $this->cellOf($n->array);
        $kk = $this->keyKind($n->index);
        $key = $this->expr($n->index);
        $mark = \count($this->tmpV);
        if ($kk === 's' && $this->freshStr($n->index)) {
            $this->pushTmp($key, 's');
        }
        $this->raiseUsed['TypeError'] = true;
        $r = $this->call(CellRuntime::ELEM, [$c, $key, $this->kInt(($kk === 'i' ? 0 : ($kk === 's' ? 1 : 2)) | ($n->destructure ? 32 : 0))], 'c');
        $this->holdMintedElem($r, -1, $c);
        $miss = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$r, $this->kInt(CellRuntime::MISSING)], 0, false, '', 'eq', $miss->id, $ok->id));
        $saved = $this->enterCold($miss);
        if (!$n->missThrows || $n->probe) {
            // a quiet read (`@$c[$k]`, a probe, a fetch the compiler made) answers null
            $this->emit(new LirOp('mov', $r, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            $this->br($ok);
        } else {
            if ($kk !== 's') {
                // a string base's offset past either end (php's `Uninitialized string offset N`)
                $t = $this->f->newVreg();
                $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
                $sB = $this->f->newBlock();
                $aB = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $sB->id, $aB->id));
                $this->start($sB);
                if ($kk === 'i') {
                    $num = $this->call(Runtime::ITOA, [$key], 's');
                    $sm = $this->call(Runtime::CONCAT, [$this->lit('Uninitialized string offset '), $num], 's');
                    $this->release($num);
                } else {
                    $sm = $this->call(ArrayRuntime::SOFF_MSG_C, [$key], 's');
                }
                $this->raise('OutOfBoundsException', $sm, true);
                $this->start($aB);
            }
            $msg = $this->call($this->keyed($kk, ArrayRuntime::KEY_MSG, ArrayRuntime::KEY_MSG_S, ArrayRuntime::KEY_MSG_C), [$key], 's');
            $this->raise('OutOfBoundsException', $msg, true);
        }
        $this->cur = $saved;
        $this->start($ok);
        $this->truncTmp($mark);
        $this->freshKey($n->index, $kk, $key);
        return $r;
    }

    /**
     * `$m[$k] = v` / `$m[] = v` with `$m` a cell local that owns its value (the plan retained it): key and value
     * first, then {@see CellRuntime::SEP} gives the array separated and cell-hinted, the store goes in, and the
     * local becomes the (possibly moved) array again. Null / false autovivify; an object or a scalar raises.
     */
    private function cellStoreElement(\Compile\Mir\StoreElement $n): int
    {
        $base = $n->array;
        if ($base instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->object->type) === 'c') {
            return $this->cellRecvStoreElement($n);
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->object->type) === 'o' && $this->bagProp($base->object->type, $base->property)) {
            return $this->bagStoreElement($n, $base);
        }
        if (($ch = $this->erasedChainRoot($base)) !== null) {
            return $this->erasedChainFork($ch, self::kind($n->type) === '' ? 'i' : self::kind($n->type), function (Node $b) use ($n): int {
                $se = clone $n;
                $se->array = $b;
                $se->value = self::under($n->value);
                return $this->storeElement($se);
            });
        }
        $this->cellBaseCheck($base);
        $append = $n->index->kind === Node::KIND_NULL_CONST;
        $kk = $append ? '' : $this->keyKind($n->index);
        $key = $append ? -1 : $this->expr($n->index);
        $w = $this->cellElemWord($n->value);
        $this->raiseUsed['Error'] = true;
        // held until the base is read: {@see trefInit} may throw there
        $held = \count($this->tmpV);
        $this->pushTmp($w, 'c');
        $join = null;
        $vkS = self::kind(self::under($n->value)->type);
        if (!$append && ($kk === 'i' || $kk === 'c') && $base instanceof LoadLocal && !$this->isRef($base->name) && ($vkS === 's' || $vkS === 'c')) {
            // `$b[$i] = $c` on a cell local holding a string at run time: php's string offset write (StdRuntime::STR_SET
            // on the payload, re-boxed), else the array write below
            $cur = $this->cellBaseRead($base);
            $strB = $this->f->newBlock();
            $arrB = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $cur, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $strB->id, $arrB->id));
            $this->start($strB);
            // (a mixed value: php's string conversion of it)
            $v = $vkS === 'c' ? $this->call(CellRuntime::STR, [$w], 's') : $this->aluK('andi', $w, MemoryAbi::CELL_PAYLOAD_MASK);
            $vl = $this->f->newVreg();
            $this->emit(new LirOp('ld', $vl, [$v], MemoryAbi::STRING_LEN_OFFSET));
            $this->raiseIf('eq', $vl, 0, true, 'Error', 'Cannot assign an empty string to a string offset');
            $ch = $this->f->newVreg();
            $this->emit(new LirOp('ldb', $ch, [$v]));
            // (a mixed key: its int, php's TypeError for another class)
            $ik = $kk === 'c' ? $this->cellStrOffsetOf($key) : $key;
            $r = $this->call(StdRuntime::STR_SET, [$this->aluK('andi', $cur, MemoryAbi::CELL_PAYLOAD_MASK), $ik, $ch], 's');
            $this->offsetRaise($r, 'eq', $ik, 'Illegal string offset ');
            $this->emit(new LirOp('mov', $this->local($base->name), [$this->boxPayload($r, MemoryAbi::CELL_TAG_PTR)]));
            if ($vkS === 'c') {
                $this->release($v);
            }
            $this->cellDrop($w);
            $this->br($join);
            $this->start($arrB);
        }
        $a = $this->call(CellRuntime::SEP, [$this->cellBaseRead($base)], 'i');
        $this->truncTmp($held);
        if (Program::$tref !== []) {
            // the store below may raise a typed source's TypeError: the separated base goes back first (0: null base)
            $moved = $this->f->newBlock();
            $kept = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $kept->id, $moved->id));
            $this->start($moved);
            if (!($base instanceof \Compile\Mir\ArrayAccess_)) {
                $this->cellBaseWrite($base, $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY));
            } elseif ($this->chainOpen !== null) {
                // the walk stays open for the write after the store
                $this->boxStore($this->nestSlot, $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY), 'c');
            }
            $this->br($kept);
            $this->start($kept);
        }
        if ($append) {
            $next = $this->call(ArrayRuntime::APPEND, [$a, $w], 'i');
        } else {
            $next = $this->cellSlotSet($a, $kk, $key, $w, $n->value instanceof \Compile\Mir\RefCell_);
            $this->freshKey($n->index, $kk, $key);
        }
        $this->stamp($next, MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $this->cellBaseWrite($base, $this->boxPayload($next, MemoryAbi::CELL_TAG_ARRAY));
        if ($join !== null) {
            $this->br($join);
            $this->start($join);
        }
        // the assignment's value as its own class (a typed value is the element's payload, borrowed)
        return $this->assignResult($n->value, $w);
    }

    /** `unset($c[$k])` on a cell base (an owned local, `$this->p`): separated, the element removed and dropped; null / empty stays. */
    /** A level of a nested unset reached through an ArrayAccess object (0 / 1 vreg; -1 = not in one): {@see cellUnsetElement}. */
    private int $unsetViaObj = -1;

    private int $nUnsetKey = 0;

    private function cellUnsetElement(\Compile\Mir\ArrayAccess_ $t): void
    {
        $base = $t->array;
        if ($base instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->object->type) === 'c') {
            // `unset($c->p[$k])` on a cell receiver (a local the front end boxed: Container::make's `$container`): per
            // class declaring `p`, the element unset on the narrowed receiver; another object or a non-object has no
            // such slot, and php's unset creates nothing
            $c = $this->cellOf($base->object);
            $prop = $base->property;
            $this->cellObjSwitch($c, '', fn(string $k): string => \in_array($prop, $this->ct->classes[$k]->propertyNames, true) ? 'p:' . $k : 'none',
                function (string $k, Node $recv, int $cid) use ($t, $base, $prop): int {
                    if (!\in_array($prop, $this->ct->classes[$k]->propertyNames, true)) {
                        return 0;
                    }
                    $st = $this->plainType($k, $prop);
                    $sk = self::kind($st);
                    if ($sk === 'a' || $sk === 'c' || $sk === 'o') {
                        $this->unsetStmt(new \Compile\Mir\Unset_([new \Compile\Mir\ArrayAccess_(new \Compile\Mir\PropertyAccess_($recv, $prop, $st), $t->index, $t->type)], Type::void()));
                    } else {
                        // a scalar slot of another class declaring the name (ponytail: a null `?int` slot raises too, php unsets nothing)
                        $this->raiseUsed['Error'] = true;
                        $this->raise('Error', $this->lit($sk === 's' ? 'Cannot unset string offsets' : 'Cannot unset offset in a non-array variable'), false);
                        $this->start($this->f->newBlock());
                    }
                    return 0;
                }, fn(): int => 0, '');
            if ($this->cellOwned($base->object)) {
                $this->cellDrop($c);
            }
            return;
        }
        if (($ch = $this->erasedChainRoot($t)) !== null) {
            $this->erasedChainFork($ch, '', function (Node $b): int {
                $this->unsetStmt(new \Compile\Mir\Unset_([$b], Type::void()));
                return 0;
            });
            return;
        }
        $skip = null;
        $after = null;
        $mark = \count($this->tmpV);
        /** @var array<int, array{0: string, 1: int}> $held */
        $held = [];
        if ($base instanceof \Compile\Mir\ArrayAccess_) {
            // the slot walk vivifies a missing level, and php's unset creates nothing: probe the levels first (an
            // absent / null / non-array outer level unsets nothing), then walk them. Both read the levels' keys: php
            // evaluates every key first, outermost first (the fetches are delayed), so a computed one is evaluated
            // once, up front, into a synthetic local.
            $t = $this->unsetLevels($t, $held);
            $base = $t->array;
            $aa = $this->anyClassIs('ArrayAccess');
            $skip = $this->f->newBlock();
            $after = $this->f->newBlock();
            $savedVia = $this->unsetViaObj;
            $via = -1;
            if ($aa) {
                // a level an ArrayAccess object answers (offsetGet) is a temporary: unsetting in it changes nothing
                $via = $this->f->newVreg();
                $this->emit(new LirOp('const', $via, [], 0));
                $this->unsetViaObj = $via;
            }
            $savedFetch = $this->unsetFetch;
            $this->unsetFetch = true;
            [$lvl] = $this->probeElem($base, $skip);
            $this->unsetFetch = $savedFetch;
            $this->unsetViaObj = $savedVia;
            $tg = $this->f->newVreg();
            $this->emit(new LirOp('asri', $tg, [$lvl], MemoryAbi::CELL_TAG_SHIFT));
            if ($aa) {
                // an ArrayAccess object at the outer level: its offsetUnset (another object: php's Error)
                $objB = $this->f->newBlock();
                $rest = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'eq', $objB->id, $rest->id));
                $this->start($objB);
                $this->cellOffsetCall($lvl, 'offsetUnset', $t, '');
                $this->br($after);
                $this->start($rest);
            }
            $isArr = $this->f->newBlock();
            $this->unsetNonArray($lvl, $tg, $isArr);
            for ($lv = $base; $lv instanceof \Compile\Mir\ArrayAccess_; $lv = $lv->array) {
                if (self::kind($lv->array->type) === 'o') {
                    // below an object the front end typed, the outer level is what an offsetGet answered: an object
                    // (handled above) or the notice raised; an array never reaches here
                    $this->br($skip);
                    $this->start($skip);
                    $this->br($after);
                    $this->start($after);
                    $this->truncTmp($mark);
                    foreach ($held as [$k, $v]) {
                        $this->releaseKind($k, $v);
                    }
                    return;
                }
            }
        }
        $this->cellBaseCheck($base);
        $kk = $this->keyKind($t->index);
        $key = $this->expr($t->index);
        $this->raiseUsed['Error'] = true;
        $a = $this->call(CellRuntime::SEP, [$this->cellBaseRead($base, false)], 'i');
        $go = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $done->id, $go->id));
        $this->start($go);
        $old = $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$a, $key], 'i');
        $next = $this->call($this->keyed($kk, ArrayRuntime::UNSET, ArrayRuntime::UNSET_S, ArrayRuntime::UNSET_C), [$a, $key], 'i');
        $this->cellDrop($old);
        $this->cellBaseWrite($base, $this->boxPayload($next, MemoryAbi::CELL_TAG_ARRAY));
        $this->start($done);
        $this->freshKey($t->index, $kk, $key);
        if ($skip !== null && $after !== null) {
            $this->br($after);
            $this->start($skip);
            $this->start($after);
        }
        $this->truncTmp($mark);
        foreach ($held as [$k, $v]) {
            $this->releaseKind($k, $v);
        }
    }

    /** The probe runs for a nested unset's levels ({@see probeElem}: each container is class-tested). */
    private bool $unsetFetch = false;

    /**
     * A level `$lvl` (tag `$tg`) of a nested unset: an array goes to `$isArr`; another class raises php's Error (cold).
     * `$key`: the level is a container the unset fetches `$key` from (not the final one), whose string message is php's
     * FETCH_DIM_UNSET one.
     */
    private function unsetNonArray(int $lvl, int $tg, LirBlock $isArr, ?Node $key = null): void
    {
        $notArr = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'eq', $isArr->id, $notArr->id));
        // a scalar / object outer level: php's Error (false's autovivification deprecation is one here)
        $saved = $this->enterCold($notArr);
        $this->raiseUsed['Error'] = true;
        $msgs = [MemoryAbi::CELL_TAG_PTR => 'Cannot unset string offsets', MemoryAbi::CELL_TAG_OBJ => ''];
        foreach ($msgs as $tag => $msg) {
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$tg, $this->kInt(MemoryAbi::cellHeader($tag) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'eq', $hit->id, $next->id));
            $this->start($hit);
            if ($tag === MemoryAbi::CELL_TAG_OBJ) {
                $o = $this->aluK('andi', $lvl, MemoryAbi::CELL_PAYLOAD_MASK);
                $desc = $this->f->newVreg();
                $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
                $cid = $this->f->newVreg();
                $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
                $this->raiseParts('Error', [[$this->lit('Cannot use object of type '), 's'], [$cid, 'n'], [$this->lit(' as array'), 's']]);
            } elseif ($key !== null) {
                $this->unsetStrFetch($key);
            } else {
                $this->raise('Error', $this->lit($msg), false);
            }
            $this->start($next);
        }
        $isFalse = $this->f->newBlock();
        $other = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$lvl, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL))], 0, false, '', 'eq', $isFalse->id, $other->id));
        $this->start($isFalse);
        $this->raise('Error', $this->lit('Automatic conversion of false to array is deprecated'), false);
        $this->start($other);
        $this->raise('Error', $this->lit('Cannot unset offset in a non-array variable'), false);
        $this->cur = $saved;
        $this->start($isArr);
    }

    /**
     * php's Error for a string an unset fetches `$key` from: an integer or integer-led key "Cannot use string offset as
     * an array", any other "Cannot unset string offsets" (zend_check_string_offset).
     */
    private function unsetStrFetch(Node $key): void
    {
        $arr = 'Cannot use string offset as an array';
        $kk = $this->keyKind($key);
        if ($kk === 'i') {
            $this->raise('Error', $this->lit($arr), false);
            return;
        }
        $k = $this->expr($key);
        if ($kk === 'c') {
            // ponytail: a float / bool / null key raises the Error php raises after its "String offset cast" warning
            $isStr = $this->f->newBlock();
            $other = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $k, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $isStr->id, $other->id));
            $this->start($other);
            $this->raise('Error', $this->lit($arr), false);
            $this->start($isStr);
            $k = $this->aluK('andi', $k, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        $n = $this->aluK('andi', $this->call(CellRuntime::STR_NUM, [$k], 'i'), 3);
        $intB = $this->f->newBlock();
        $strB = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$n], 1, true, '', 'eq', $intB->id, $strB->id));
        $this->start($intB);
        $this->raise('Error', $this->lit($arr), false);
        $this->start($strB);
        $this->raise('Error', $this->lit('Cannot unset string offsets'), false);
    }

    /**
     * Unset target `$base` with each level's computed key evaluated once (outermost level first, the target's own key
     * last) into a synthetic local; a fresh key is held in `$held` (released by the caller, and on an exceptional edge).
     * @param array<int, array{0: string, 1: int}> $held
     */
    private function unsetLevels(\Compile\Mir\ArrayAccess_ $base, array &$held): \Compile\Mir\ArrayAccess_
    {
        /** @var \Compile\Mir\ArrayAccess_[] $levels */
        $levels = [];
        $node = $base;
        while ($node instanceof \Compile\Mir\ArrayAccess_) {
            $levels[] = $node;
            $node = $node->array;
        }
        foreach (\array_reverse($levels) as $l) {
            $idx = $l->index;
            if (!($idx instanceof LoadLocal || $idx instanceof \Compile\Mir\IntConst || $idx instanceof \Compile\Mir\StringConst)) {
                $k = $this->keyKind($idx);
                $v = $this->expr($idx);
                if (($k === 's' && $this->freshStr($idx)) || ($k === 'c' && $this->cellOwned($idx))) {
                    $this->pushTmp($v, $k);
                    $held[] = [$k, $v];
                }
                $name = "\0ukey" . (string)$this->nUnsetKey++;
                $this->locals[$name] = $v;
                $this->localKind[$name] = $k;
                $idx = new LoadLocal($name, $idx->type);
            }
            $nl = clone $l;
            $nl->array = $node;
            $nl->index = $idx;
            $node = $nl;
        }
        /** @var \Compile\Mir\ArrayAccess_ $node */
        return $node;
    }

    /**
     * `$o->p[$k] = v` on a dynamic property of a bag class (`(object) [...]`'s stdClass): the bag's cell taken out (its slot
     * left null, so the write separates nothing it shares), written as an owned cell local, put back.
     * ponytail: a key or value that reads `$o->p` itself sees null while the write is under way.
     */
    private function bagStoreElement(\Compile\Mir\StoreElement $n, \Compile\Mir\PropertyAccess_ $base): int
    {
        $o = $this->bagRecv($base->object, 'store');
        $this->late[self::BAG_GET] = true;
        $this->late[self::BAG_SET] = true;
        $cur = $this->bagTake($o, $this->lit($base->property));
        $tn = "\0bagel" . (string)$this->nCellRecv++;
        $this->localKind[$tn] = 'c';
        $this->ownLocals[$tn] = true;
        $this->emit(new LirOp('mov', $this->local($tn), [$cur]));
        $sn = clone $n;
        $sn->array = new LoadLocal($tn, Type::cell());
        $r = $this->cellStoreElement($sn);
        $this->call(self::BAG_SET, [$o, $this->lit($base->property), $this->locals[$tn]], '');
        $this->checkExc($this->stmtLive);
        unset($this->ownLocals[$tn]);
        return $r;
    }

    /**
     * `$o->{$name}[$k][] = v` on a bag class past every declared name (AttributeAutoconfigurationPass's
     * `$this->{lcfirst($symbol).'AttributeConfigurators'}[$a][] = $c`): the bag's cell under the computed name taken out,
     * the levels written into it as an owned cell local, put back ({@see bagStoreElement}).
     */
    private function bagDynStoreElement(\Compile\Mir\StoreElement $n, \Compile\Mir\DynProp_ $dp): int
    {
        $o = $this->bagRecv($dp->object, 'store');
        $name = $this->strOperand($dp->name);
        if ($this->freshStr($dp->name) || self::kind($dp->name->type) !== 's') {
            $this->holdCellResult($this->boxPayload($name, MemoryAbi::CELL_TAG_PTR));
        }
        return $this->bagTakeStoreChain($n, $o, $name);
    }

    /**
     * `$o->p[$k][] = v` on a declared-nowhere (bag) property: the bag's cell taken out, the levels written into it, put back
     * (a level below the property is a nested write, not {@see bagStoreElement}'s single one).
     */
    private function bagPropStoreChain(\Compile\Mir\StoreElement $n, \Compile\Mir\PropertyAccess_ $root): int
    {
        return $this->bagTakeStoreChain($n, $this->bagRecv($root->object, 'store'), $this->lit($root->property));
    }

    private function bagTakeStoreChain(\Compile\Mir\StoreElement $n, int $o, int $name): int
    {
        $this->late[self::BAG_GET] = true;
        $this->late[self::BAG_SET] = true;
        $cur = $this->bagTake($o, $name);
        $tn = "\0bagel" . (string)$this->nCellRecv++;
        $this->localKind[$tn] = 'c';
        $this->ownLocals[$tn] = true;
        $this->emit(new LirOp('mov', $this->local($tn), [$cur]));
        /** @var \Compile\Mir\ArrayAccess_[] $chain innermost level first */
        $chain = [];
        for ($b = $n->array; $b instanceof \Compile\Mir\ArrayAccess_; $b = $b->array) {
            \array_unshift($chain, $b);
        }
        $inner = new LoadLocal($tn, Type::cell());
        foreach ($chain as $lv) {
            $c = clone $lv;
            $c->array = $inner;
            $inner = $c;
        }
        $sn = clone $n;
        $sn->array = $inner;
        $r = $this->storeElement($sn);
        $this->call(self::BAG_SET, [$o, $name, $this->locals[$tn]], '');
        $this->checkExc($this->stmtLive);
        unset($this->ownLocals[$tn]);
        return $r;
    }

    /** A cell base an element write may separate in place: an owned local, or a cell property of a local's object. */
    private function cellBaseCheck(Node $base): void
    {
        if ($base instanceof LoadLocal && $this->isRef($base->name) && ($this->localKind[$base->name] ?? '') === 'c') {
            // a name bound to a box (a `global`, a superglobal): the box's value word is the cell, as a property slot is
            return;
        }
        if ($base instanceof LoadLocal && !$this->isRef($base->name) && isset($this->ownLocals[$base->name])) {
            return;
        }
        if ($base instanceof LoadLocal && !$this->isRef($base->name) && $this->genPhase === 1 && isset($this->fd->ownGenParams[$base->name])) {
            // a generator's parameter / capture the frame owns (its +1 is given back by the drop fn, as an owned local's)
            return;
        }
        if ($base instanceof LoadLocal && $this->isRef($base->name) && ($this->localKind[$base->name] ?? '') === 'c') {
            // a cell reference: its value word (a box, a module cell, a by-ref param's slot) owns the cell
            return;
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && $base->object instanceof LoadLocal
            && self::kind($this->refSlotType($this->objClass($base->object), $base->property)) === 'c') {
            return;
        }
        if ($base instanceof \Compile\Mir\StaticProp_ && $this->staticKind($base->type, $base->global) === 'c' && !isset($this->globalBinding[$base->global])) {
            // an untyped static (`static::$stack[] = $x`): its global slot, read and written back like a property slot
            return;
        }
        if ($base instanceof \Compile\Mir\ArrayAccess_) {
            // a cell element (`$q['a'][] = 3`): its slot, reached through the levels {@see elemBox} separates (the
            // root checked there), read and written back like a property slot
            return;
        }
        $this->reject("element write through a cell base (not an owned local)" . ($base instanceof LoadLocal ? " [" . \json_encode([$this->genPhase, \array_keys($this->fd->ownGenParams), $base->name, $this->isRef($base->name)]) . "]" : ""), $base->kind);
    }

    /**
     * The cell {@see cellBaseCheck} accepted (its count moves to the separated array). `$init`: the write turns a null into
     * an array ({@see trefInit}); an unset creates nothing.
     */
    private function cellBaseRead(Node $base, bool $init = true): int
    {
        if ($base instanceof LoadLocal && $this->isRef($base->name)) {
            $box = $this->boxAt($base->name);
            if ($init) {
                $this->trefInit($box, $base->name);
            }
            return $this->boxLoad($box, 'c');
        }
        if ($base instanceof LoadLocal) {
            return $this->local($base->name);
        }
        if ($base instanceof \Compile\Mir\ArrayAccess_) {
            $this->nestSlot = $this->elemBox($base, $base, true, $init);
            if ($init) {
                $this->trefInit($this->nestSlot);
            }
            return $this->cellMark($this->boxLoad($this->nestSlot, 'c'));
        }
        if ($base instanceof \Compile\Mir\StaticProp_) {
            return $this->boxLoad($this->cellStaticSlot($base), 'c');
        }
        if (!($base instanceof \Compile\Mir\PropertyAccess_)) {
            throw new \LogicException('native: cell base ' . $base->kind);
        }
        $c = $this->objClass($base->object);
        if ($this->isBindable($c, $base->property)) {
            return $this->boundArrayCell($c, $base->property, $this->expr($base->object));
        }
        $slot = $this->cellPropSlot($base);
        if ($init) {
            $this->trefInit($slot);
        }
        return $this->boxLoad($slot, 'c');
    }

    /** The element slot of a nested cell base {@see cellBaseRead} opened. */
    private int $nestSlot = -1;

    /** The cell property slot an element write through `$p` reads and writes back (a REF slot: its box's value word). */
    private function cellPropSlot(\Compile\Mir\PropertyAccess_ $p): int
    {
        $a = $this->f->newVreg();
        $this->emit(new LirOp('addi', $a, [$this->expr($p->object)], $this->slotOf($this->objClass($p->object), $p->property), true));
        if (Program::$refCells) {
            $w = $this->ldw($a, 0);
            $box = $this->addrBox[$a] = $this->kInt(0);
            $ref = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->refTest($w, $ref, $go);
            $this->start($ref);
            $this->emit(new LirOp('mov', $box, [$this->refBoxOf($w)]));
            $this->emit(new LirOp('mov', $a, [$this->boxValueAt($box, 'c')]));
            $this->start($go);
        }
        return $a;
    }

    /** The slot of an untyped static an element write reads and writes back (a REF slot: its box's value word). */
    private function cellStaticSlot(\Compile\Mir\StaticProp_ $p): int
    {
        $a = $this->f->newVreg();
        $this->emit(new LirOp('mov', $a, [$this->staticSlot($p->global, 'c')]));
        if (Program::$refCells) {
            $w = $this->ldw($a, 0);
            $ref = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->refTest($w, $ref, $go);
            $this->start($ref);
            $this->emit(new LirOp('mov', $a, [$this->boxValueAt($this->refBoxOf($w), 'c')]));
            $this->start($go);
        }
        return $a;
    }

    private function cellBaseWrite(Node $base, int $cell): void
    {
        if ($base instanceof LoadLocal && $this->isRef($base->name)) {
            $this->boxStore($this->boxAt($base->name), $cell, 'c');
            return;
        }
        if ($base instanceof LoadLocal) {
            $this->emit(new LirOp('mov', $this->local($base->name), [$cell]));
            return;
        }
        if ($base instanceof \Compile\Mir\ArrayAccess_ && $this->chainOpen !== null) {
            $this->boxStore($this->nestSlot, $cell, 'c');
            $st = $this->chainOpen;
            $this->chainOpen = null;
            $this->elemChainClose($st);
            return;
        }
        if ($base instanceof \Compile\Mir\ArrayAccess_) {
            // the level {@see elemBox} opened raised (an object level, php's Error): what follows is dead
            return;
        }
        if ($base instanceof \Compile\Mir\StaticProp_) {
            $this->boxStore($this->cellStaticSlot($base), $cell, 'c');
            return;
        }
        if (!($base instanceof \Compile\Mir\PropertyAccess_)) {
            throw new \LogicException('native: cell base ' . $base->kind);
        }
        $c = $this->objClass($base->object);
        if ($this->isBindable($c, $base->property)) {
            $this->boundArrayPut($c, $base->property, $this->expr($base->object), $cell);
            return;
        }
        $this->boxStore($this->cellPropSlot($base), $cell, 'c');
    }

    /** `isset($cell)`: 1 unless the cell is null. */
    private function cellSet(Node $t): int
    {
        $c = $this->cellOf($t);
        $r = $this->f->newVreg();
        $this->emit(new LirOp('cset', $r, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
        return $r;
    }

    /** @var array{0: Node, 1: int}|null the fresh base array {@see cellElemSet} holds for the probe of `$base[k]` */
    private ?array $probeFresh = null;

    /** `isset($arr[$k])` over cell elements: the key exists and holds a non-null cell. */
    private function cellElemSet(\Compile\Mir\ArrayAccess_ $t): int
    {
        $r = $this->f->newVreg();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        // `isset(((array) $o)['k'])`: the fresh array is held across the probe, released at the join
        $fresh = $this->freshArr($t->array) && !($t->array instanceof \Compile\Mir\ArrayAccess_);
        $mark = \count($this->tmpV);
        if ($fresh) {
            $a = $this->expr($t->array);
            $this->pushTmp($a, 'a');
            $this->probeFresh = [$t->array, $a];
        }
        $this->probeElem($t, $no);
        $this->probeFresh = null;
        $this->emit(new LirOp('const', $r, [], 1));
        $this->br($join);
        $this->start($no);
        $this->emit(new LirOp('const', $r, [], 0));
        $this->start($join);
        if ($fresh) {
            $this->truncTmp($mark);
            $this->releaseKind('a', $a);
        }
        return $r;
    }

    /** Arm `$arm` already boxed (`$c`, `$raw`): take it into `$d` with the +1 the conditional hands out. */
    private function cellArmOf(Node $arm, int $c, int $raw, int $d): void
    {
        if ($arm instanceof Box_) {
            // a sink box: the plan named the +1 the conditional hands out
            $this->boxSinkRetain($arm, $c, $raw);
        } elseif (self::kind($arm->type) === 'c') {
            if (!$this->cellFresh($arm)) {
                $this->cellRetain($c);
            }
        } else {
            $this->cellCoOwn($arm, $c, $raw);
        }
        $this->emit(new LirOp('mov', $d, [$c]));
    }

    private function cellArm(Node $arm, int $d): void
    {
        if ($arm instanceof \Compile\Mir\Throw_) {
            // `$c ? $v : throw …`: the arm never completes; lowering goes on in a dead block
            $this->expr($arm);
            return;
        }
        while ($arm instanceof \Compile\Mir\Block && $arm->stmts !== []) {
            // `self::$c[$k] ??= f() + g()`: the arm's value, and who owns it, is its last node's
            $last = \count($arm->stmts) - 1;
            for ($i = 0; $i < $last; $i++) {
                $this->stmt($arm->stmts[$i]);
            }
            $arm = $arm->stmts[$last];
        }
        [$c, $raw] = $this->boxNode($arm);
        $this->cellArmOf($arm, $c, $raw, $d);
    }

    /**
     * Throwables a cell helper may raise from node `$n` (for {@see Lower::reachable}: their constructors
     * must be compiled): any node with a cell value or a cell operand.
     * @return string[]
     */
    private static function cellRaiseClasses(Node $n): array
    {
        if ($n->kind === Node::KIND_CONCAT || $n->kind === Node::KIND_ECHO) {
            foreach ($n->children() as $c) {
                if ($c->type->kind === Type::KIND_ARRAY) {
                    return ['TypeError'];
                }
            }
        }
        if ($n->type->kind === Type::KIND_CELL) {
            return ['TypeError', 'DivisionByZeroError', 'Error'];
        }
        foreach ($n->children() as $c) {
            if ($c->type->kind === Type::KIND_CELL) {
                return ['TypeError', 'DivisionByZeroError', 'Error'];
            }
        }
        return [];
    }

    /** Does a user class define `__toString`? */
    public function hasToString(): bool
    {
        foreach ($this->ct->classes as $c => $cd) {
            if ($this->ct->userToString($c) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * `nrt_tostr(obj)` → the object's `__toString()` string (+1) through its runtime class, 0 when its class
     * has none; a pending exception returns 0 with x28 set (the callers check). A compare chain over the
     * class ids of every instantiated class that defines it.
     */
    public function tostrFunction(): LirFunc
    {
        $b = new LirBuilder(CellRuntime::TOSTR);
        $o = $b->param();
        $cid = $b->ld($b->ld($o, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        foreach ($this->usedClasses as $c => $_) {
            $m = $this->ct->userToString($c);
            if ($m === '' || !isset($this->callees[$m])) {
                // (a class only a clone's arm names, never instantiated: its __toString was not reached, no object has it)
                continue;
            }
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $cid, $b->k($this->ct->classId($c)), false, $y, $n);
            $b->at($y);
            $s = $b->call(self::symbol($m), [$o]);
            $prop = $b->block();
            $cont = $b->block();
            $b->chkexc($prop, $cont);
            $b->at($prop);
            $b->ret($b->k(0));
            $b->at($cont);
            $b->ret($s);
            $b->at($n);
        }
        $b->ret($b->k(0));
        return $b->f;
    }

    /** `#[Manticore\Attr\Uncomparable]` / `#[Manticore\Attr\CompareNone]` on class `$c` or an ancestor (EmitLlvm's classCmpMark), else ''. */
    private function cmpMark(string $c): string
    {
        for ($k = $c, $g = 0; $k !== '' && $this->ct->has($k) && $g < 64; $k = $this->ct->classes[$k]->parent, $g++) {
            foreach ($this->ct->classes[$k]->attributes as $an) {
                $bare = \ltrim((string)$an, '\\');
                if ($bare === 'Manticore\Attr\Uncomparable' || $bare === 'Manticore\Attr\CompareNone') {
                    return \substr($bare, 15);
                }
            }
        }
        return '';
    }

    /**
     * `nrt_ocmp(a, b, mode)`: two distinct objects of one class compare property by property in declaration
     * order (`==`: all equal; `<=>`: the first difference decides); different classes are unequal and
     * uncomparable (2). Values go through {@see CellRuntime::EQ} / {@see CellRuntime::CMP} by the slot's kind.
     */
    public function ocmpFunction(): LirFunc
    {
        $b = new LirBuilder(CellRuntime::OCMP . '_in');
        $x = $b->param();
        $y = $b->param();
        $mode = $b->param();
        $order = $b->f->newVreg();
        $b->emit(new LirOp('cset', $order, [$mode], ArrayRuntime::CMP_ORDER, true, '', 'eq'));
        $same = $b->f->newVreg();
        $b->emit(new LirOp('cset', $same, [$mode], ArrayRuntime::CMP_ORDER, true, '', 'ne'));
        $cx = $b->ld($b->ld($x, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $cy = $b->ld($b->ld($y, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $cls = $b->block();
        $diff = $b->block();
        $b->cbr('eq', $cx, $cy, false, $cls, $diff);
        $b->at($diff);
        /** @var string[] $keyed */
        $keyed = [];
        foreach ($this->usedClasses as $c => $_) {
            if ($this->cmpKeys((string)$c) !== []) {
                $keyed[] = (string)$c;
            }
        }
        if (\count($keyed) > 1) {
            // two classes that both mark compare keys compare by them (php's DateTime handler across DateTimeImmutable)
            foreach ($keyed as $kx) {
                $hx = $b->block();
                $nx = $b->block();
                $b->cbr('eq', $cx, $b->k($this->ct->classId($kx)), false, $hx, $nx);
                $b->at($hx);
                foreach ($keyed as $ky) {
                    if ($ky === $kx) {
                        continue;
                    }
                    $hy = $b->block();
                    $ny = $b->block();
                    $b->cbr('eq', $cy, $b->k($this->ct->classId($ky)), false, $hy, $ny);
                    $b->at($hy);
                    $this->ocmpKeyed($b, $x, $y, $kx, $ky, $mode, $same);
                    $b->at($ny);
                }
                $b->br($nx);
                $b->at($nx);
            }
        }
        $two = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $two, [$order], 1));
        $b->ret($two);
        $b->at($cls);
        if ($this->usedClosures !== []) {
            // closures: the same object is equal, as are two first-class callables of one function and receiver
            // (php's fake closures); any two others are not (php's uncomparable)
            $clo = $b->block();
            $notClo = $b->block();
            $b->cbr('eq', $cx, $b->k($this->ct->closureId), false, $clo, $notClo);
            $b->at($clo);
            $id = $b->block();
            $other = $b->block();
            $b->cbr('eq', $x, $y, false, $id, $other);
            $b->at($id);
            $b->ret($same);
            $b->at($other);
            $fake = $b->block();
            $sameId = $b->block();
            $recv = $b->block();
            $uncmp = $b->block();
            $wx = $b->ld($b->ld($x, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::fccAt());
            $b->cbr('ne', $wx, 0, true, $fake, $uncmp);
            $b->at($fake);
            $b->cbr('eq', $wx, $b->ld($b->ld($y, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::fccAt()), false, $sameId, $uncmp);
            $b->at($sameId);
            $one = $b->f->newVreg();
            $b->emit(new LirOp('andi', $one, [$wx], 1));
            $b->cbr('eq', $one, 0, true, $id, $recv);
            $b->at($recv);
            // (the receiver is an object word at one site, a cell of it at another)
            $rx = $b->op('and', $b->ld($x, MemoryAbi::OBJECT_HEADER_SIZE), $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
            $ry = $b->op('and', $b->ld($y, MemoryAbi::OBJECT_HEADER_SIZE), $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
            $b->cbr('eq', $rx, $ry, false, $id, $uncmp);
            $b->at($uncmp);
            $two2 = $b->f->newVreg();
            $b->emit(new LirOp('lsli', $two2, [$order], 1));
            $b->ret($two2);
            $b->at($notClo);
        }
        /** @var array<int, string> $plain class id → its property table symbol */
        $plain = [];
        foreach ($this->usedClasses as $c => $_) {
            $mark = $this->cmpMark((string)$c);
            $view = $this->ct->methodFn((string)$c, '__mcCompareView');
            if ($mark === '' && $view === '' && $this->cmpKeys((string)$c) === []) {
                $plain[$this->ct->classId($c)] = $this->ocmpTable((string)$c);
                continue;
            }
            $y1 = $b->block();
            $n1 = $b->block();
            $b->cbr('eq', $cx, $b->k($this->ct->classId($c)), false, $y1, $n1);
            $b->at($y1);
            if ($mark === 'CompareNone') {
                // php's class has no properties: two instances are equal whatever hidden state this one keeps (a HashContext)
                $b->ret($same);
                $b->at($n1);
                continue;
            }
            if ($mark === 'Uncomparable') {
                // a class php declares uncomparable (a CurlHandle, a DeflateContext): identity alone
                $u0 = $b->block();
                $u1b = $b->block();
                $b->cbr('eq', $x, $y, false, $u0, $u1b);
                $b->at($u0);
                $b->ret($same);
                $b->at($u1b);
                $ux = $b->f->newVreg();
                $b->emit(new LirOp('lsli', $ux, [$order], 1));
                $b->ret($ux);
                $b->at($n1);
                continue;
            }
            if ($view !== '') {
                $this->ocmpView($b, $x, $y, $view, $mode);
            } else {
                $this->ocmpKeyed($b, $x, $y, (string)$c, (string)$c, $mode, $same);
            }
            $b->at($n1);
        }
        if ($plain !== []) {
            $this->ocmpWalk($b, $x, $y, $cx, $mode, $order, $same, $plain);
        }
        // no class arm: an enum case singleton, equal only to itself, else uncomparable (php's enum handler)
        $self = $b->block();
        $other = $b->block();
        $b->cbr('eq', $x, $y, false, $self, $other);
        $b->at($self);
        $b->ret($same);
        $b->at($other);
        $unc = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $unc, [$order], 1));
        $b->ret($unc);
        return $b->f;
    }

    /** A class with its own compare handler (`__mcCompareView`, Time\Duration): compare the two arrays it builds. */
    private function ocmpView(LirBuilder $b, int $x, int $y, string $view, int $mode): void
    {
        $vx = $b->call(self::symbol($view), [$x]);
        $this->ocmpLeave($b);
        $vy = $b->call(self::symbol($view), [$y]);
        $this->ocmpLeave($b);
        $ax = $this->ocmpBox($b, $vx, $b->k(1));
        $ay = $this->ocmpBox($b, $vy, $b->k(1));
        $m = $b->k((CellRuntime::K_CELL << 4) | (CellRuntime::K_CELL << 8));
        $isO = $b->block();
        $isE = $b->block();
        $b->cbr('eq', $mode, ArrayRuntime::CMP_ORDER, true, $isO, $isE);
        foreach ([[$isE, CellRuntime::EQ], [$isO, CellRuntime::CMP]] as [$blk, $fn]) {
            $b->at($blk);
            $r = $b->call($fn, [$ax, $ay, $m]);
            // ponytail: an int view cannot throw; an exception here would only leak the two arrays.
            $this->ocmpLeave($b);
            $b->call(CellRuntime::DROP, [$ax]);
            $this->ocmpLeave($b);
            $b->call(CellRuntime::DROP, [$ay]);
            $this->ocmpLeave($b);
            $b->ret($r);
        }
    }

    private const OCMP_ROW = 40;

    /**
     * Class `$c`'s compare layout for {@see ocmpWalk}: `{n}` then per property in declaration order
     * `{slot offset, CellRuntime kind, box (0 none / 1 array / 2 object; of a bindable slot | byte offset of its bound word
     * << 8), init-map word offset (0 = none), init bit}`.
     * Identical layouts share one symbol.
     */
    private function ocmpTable(string $c): string
    {
        $cd = $this->ct->classes[$c];
        $t = \pack('P', \count($cd->propertyNames));
        foreach ($cd->propertyNames as $prop) {
            $pt = $this->plainType($c, $prop);
            $pk = self::kind($pt);
            $kind = match ($pk) {
                'f' => CellRuntime::K_FLOAT,
                's' => CellRuntime::K_STR,
                'i' => $pt->kind === Type::KIND_BOOL ? CellRuntime::K_BOOL : CellRuntime::K_INT,
                default => CellRuntime::K_CELL,
            };
            $box = $pk === 'a' ? 1 : (\in_array($pk, ['f', 's', 'c', 'i'], true) ? 0 : 2);
            $bit = $cd->initMapBit($prop);
            $io = $bit >= 0 ? $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS) : 0;
            $mk = $bit >= 0 ? 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS) : 0;
            if ($this->isBindable($c, $prop)) {
                $box |= $cd->boundMapAt($bit) << 8;
            }
            $t .= \pack('P5', $this->plainOf($c, $prop), $kind, $box, $io, $mk);
        }
        $sym = 'nrt_ocp_' . \substr(\sha1($t), 0, 16);
        $this->data[$sym] = $t;
        return $sym;
    }

    /**
     * The plain classes of {@see ocmpFunction} (no compare mark, no compare keys): class id `$cx` finds its
     * {@see ocmpTable} by binary search and one loop compares the properties — the same steps a per-class arm
     * took (an uninitialized typed property: both sides skip it, one side alone is uncomparable). A class the
     * search misses falls through to the caller's next arm.
     * @param array<int, string> $plain
     */
    private function ocmpWalk(LirBuilder $b, int $x, int $y, int $cx, int $mode, int $order, int $same, array $plain): void
    {
        \ksort($plain);
        $tab = '';
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($plain as $id => $sym) {
            $rel[\strlen($tab) + 8] = $sym;
            $tab .= \pack('P', $id) . \pack('P', 0);
        }
        $this->ptrData['nrt_ocmp_tab'] = $tab;
        $this->relocs['nrt_ocmp_tab'] = $rel;
        $p = $b->f->newVreg();
        $b->mov($p, $b->call(ObjectRuntime::FIND, [$b->adr('nrt_ocmp_tab'), $b->k(\count($plain)), $cx]));
        $found = $b->block();
        $miss = $b->block();
        $b->cbr('eq', $p, 0, true, $miss, $found);
        $b->at($found);
        $n = $b->ld($p, 0);
        $i = $b->k(0);
        $row = $b->addi($p, 8);
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('lt', $i, $n, false, $body, $done);
        $b->at($body);
        $off = $b->ld($row, 0);
        $kind = $b->ld($row, 8);
        $box = $b->ld($row, 16);
        $io = $b->ld($row, 24);
        $bx = $by = -1;
        if (Program::$bindable !== []) {
            // a bound slot holds a value whatever its init bit, as a cell
            $bw = $b->f->newVreg();
            $b->emit(new LirOp('lsri', $bw, [$box], 8));
            $bx = $b->k(0);
            $by = $b->k(0);
            $bs = $b->block();
            $nb = $b->block();
            $b->cbr('eq', $bw, 0, true, $nb, $bs);
            $b->at($bs);
            $bm = $b->ld($row, 32);
            $b->op('and', $b->ld($b->op('add', $x, $bw), 0), $bm, $bx);
            $b->op('and', $b->ld($b->op('add', $y, $bw), 0), $bm, $by);
            $b->br($nb);
            $b->at($nb);
            $box = $b->op('and', $box, $b->k(255));
        }
        $chk = $b->block();
        $init = $b->block();
        $b->cbr('eq', $io, 0, true, $chk, $init);
        $b->at($init);
        $mk = $b->ld($row, 32);
        $ix = $b->op('and', $b->ld($b->op('add', $x, $io), 0), $mk);
        $iy = $b->op('and', $b->ld($b->op('add', $y, $io), 0), $mk);
        if ($bx >= 0) {
            $ix = $b->op('orr', $ix, $bx);
            $iy = $b->op('orr', $iy, $by);
        }
        $both = $b->block();
        $one = $b->block();
        $set = $b->block();
        $b->cbr('eq', $ix, $iy, false, $both, $one);
        $b->at($one);
        $u = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $u, [$order], 1));
        $b->ret($u);
        $b->at($both);
        $b->cbr('eq', $ix, 0, true, $next, $set);
        $b->at($set);
        $b->br($chk);
        $b->at($chk);
        [$ax, $kx] = $this->ocmpSide($b, $x, $off, $box, $kind, $bx);
        [$ay, $ky] = $this->ocmpSide($b, $y, $off, $box, $kind, $by);
        $k4 = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $k4, [$kx], 4));
        $k8 = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $k8, [$ky], 8));
        $m = $b->op('orr', $k4, $k8);
        $isO = $b->block();
        $isE = $b->block();
        $b->cbr('eq', $mode, ArrayRuntime::CMP_ORDER, true, $isO, $isE);
        $b->at($isE);
        $e = $b->call(CellRuntime::EQ, [$ax, $ay, $m]);
        $this->ocmpLeave($b);
        $eBad = $b->block();
        $b->cbr('ne', $e, 0, true, $next, $eBad);
        $b->at($eBad);
        $b->ret($b->k(0));
        $b->at($isO);
        $o = $b->call(CellRuntime::CMP, [$ax, $ay, $m]);
        $this->ocmpLeave($b);
        $oBad = $b->block();
        $b->cbr('eq', $o, 0, true, $next, $oBad);
        $b->at($oBad);
        $b->ret($o);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->addi($row, self::OCMP_ROW, $row);
        $b->br($test);
        $b->at($done);
        $b->ret($same);
        $b->at($miss);
    }

    /**
     * Object `$o`'s side of an {@see ocmpWalk} row: [operand, kind]. `$bound` (-1: no slot of the program is bindable) nonzero
     * says the slot holds a cell.
     * @return int[]
     */
    private function ocmpSide(LirBuilder $b, int $o, int $off, int $box, int $kind, int $bound): array
    {
        $w = $b->ld($b->op('add', $o, $off), 0);
        if ($bound < 0) {
            return [$this->ocmpDeref($b, $this->ocmpBox($b, $w, $box), $kind), $kind];
        }
        $d = $b->f->newVreg();
        $k = $b->f->newVreg();
        $b->mov($d, $w);
        $b->mov($k, $b->k(CellRuntime::K_CELL));
        $raw = $b->block();
        $done = $b->block();
        $b->cbr('eq', $bound, 0, true, $raw, $done);
        $b->at($raw);
        $b->mov($d, $this->ocmpBox($b, $w, $box));
        $b->mov($k, $kind);
        $b->br($done);
        $b->at($done);
        return [$this->ocmpDeref($b, $d, $k), $k];
    }

    /** Operand `$w` of run-time kind `$kind`: a cell slot a reference is taken to counts by the value in its box. */
    private function ocmpDeref(LirBuilder $b, int $w, int $kind): int
    {
        if (!Program::$refCells) {
            return $w;
        }
        $d = $b->f->newVreg();
        $b->mov($d, $w);
        $cell = $b->block();
        $ref = $b->block();
        $done = $b->block();
        $b->cbr('eq', $kind, CellRuntime::K_CELL, true, $cell, $done);
        $b->at($cell);
        RefRuntime::isRef($b, $w, $ref, $done);
        $b->at($ref);
        $b->mov($d, RefRuntime::load($b, RefRuntime::boxOf($b, $w)));
        $b->br($done);
        $b->at($done);
        return $d;
    }

    /** Slot word `$w` as a cell operand by run-time `$box` ({@see ocmpTable}); a null object slot is the null cell. */
    private function ocmpBox(LirBuilder $b, int $w, int $box): int
    {
        $d = $b->f->newVreg();
        $b->mov($d, $w);
        $boxed = $b->block();
        $arr = $b->block();
        $obj = $b->block();
        $live = $b->block();
        $null = $b->block();
        $done = $b->block();
        $b->cbr('eq', $box, 0, true, $done, $boxed);
        $b->at($boxed);
        $m = $b->k(MemoryAbi::CELL_PAYLOAD_MASK);
        $b->cbr('eq', $box, 1, true, $arr, $obj);
        $b->at($arr);
        $b->mov($d, $b->op('orr', $b->op('and', $w, $m), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))));
        $b->br($done);
        $b->at($obj);
        $b->cbr('eq', $w, 0, true, $null, $live);
        $b->at($null);
        $b->mov($d, $b->k(MemoryAbi::CELL_NULL));
        $b->br($done);
        $b->at($live);
        $b->mov($d, $b->op('orr', $b->op('and', $w, $m), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ))));
        $b->br($done);
        $b->at($done);
        return $d;
    }

    /** One property of {@see ocmpFunction}: words `$wx` / `$wy` of slot type `$pt` compared; a difference returns. */
    private function ocmpProp(LirBuilder $b, int $wx, int $wy, Type $pt, string $pk, int $mode): void
    {
        [$ax, $kind] = $this->propOperand($b, $wx, $pt, $pk);
        [$ay] = $this->propOperand($b, $wy, $pt, $pk);
        if ($pk === 'c' && Program::$refCells) {
            $ax = $this->ocmpDeref($b, $ax, $b->k($kind));
            $ay = $this->ocmpDeref($b, $ay, $b->k($kind));
        }
        $this->ocmpPair($b, $ax, $ay, $b->k(($kind << 4) | ($kind << 8)), $mode);
    }

    /** Operands `$ax` / `$ay` of kinds `$m` compared; a difference returns. */
    private function ocmpPair(LirBuilder $b, int $ax, int $ay, int $m, int $mode): void
    {
        $isO = $b->block();
        $isE = $b->block();
        $next = $b->block();
        $b->cbr('eq', $mode, ArrayRuntime::CMP_ORDER, true, $isO, $isE);
        $b->at($isE);
        $e = $b->call(CellRuntime::EQ, [$ax, $ay, $m]);
        $this->ocmpLeave($b);
        $eOk = $b->block();
        $eBad = $b->block();
        $b->cbr('ne', $e, 0, true, $eOk, $eBad);
        $b->at($eBad);
        $b->ret($b->k(0));
        $b->at($eOk);
        $b->br($next);
        $b->at($isO);
        $o = $b->call(CellRuntime::CMP, [$ax, $ay, $m]);
        $this->ocmpLeave($b);
        $oBad = $b->block();
        $b->cbr('eq', $o, 0, true, $next, $oBad);
        $b->at($oBad);
        $b->ret($o);
        $b->at($next);
    }

    /**
     * The properties class `$c` marks `#[Manticore\Attr\CompareKey]` (EmitLlvm's cmpKeyProps): its compare view, which
     * also compares against another keyed class (a DateTime against a DateTimeImmutable, by instant).
     * @return string[]
     */
    private function cmpKeys(string $c): array
    {
        $out = [];
        foreach ($this->ct->classes[$c]->propertyMeta as $pn => $pm) {
            foreach ($pm->attributes as $an) {
                if (\ltrim((string)$an, '\\') === 'Manticore\Attr\CompareKey') {
                    $out[] = (string)$pn;
                }
            }
        }
        return $out;
    }

    /** The keys of `$cx` (x) against the same-named keys of `$cy` (y), then equal (`$same`). */
    private function ocmpKeyed(LirBuilder $b, int $x, int $y, string $cx, string $cy, int $mode, int $same): void
    {
        foreach ($this->cmpKeys($cx) as $pn) {
            if ($this->isBindable($cx, $pn) || $this->isBindable($cy, $pn)) {
                [$ax, $kx] = $this->keyOperand($b, $x, $cx, $pn);
                [$ay, $ky] = $this->keyOperand($b, $y, $cy, $pn);
                $k4 = $b->f->newVreg();
                $b->emit(new LirOp('lsli', $k4, [$kx], 4));
                $k8 = $b->f->newVreg();
                $b->emit(new LirOp('lsli', $k8, [$ky], 8));
                $this->ocmpPair($b, $ax, $ay, $b->op('orr', $k4, $k8), $mode);
                continue;
            }
            $pt = $this->slotType($cx, $pn);
            $this->ocmpProp($b, $b->ld($x, $this->slotOf($cx, $pn)), $b->ld($y, $this->slotOf($cy, $pn)), $pt, self::kind($pt), $mode);
        }
        $b->ret($same);
    }

    /**
     * Slot `$c::$prop` of object `$o`, bindable or not, as an operand: [word, its kind in a vreg].
     * @return int[]
     */
    private function keyOperand(LirBuilder $b, int $o, string $c, string $prop): array
    {
        $w = $b->ld($o, $this->plainOf($c, $prop));
        $pt = $this->plainType($c, $prop);
        $d = $b->f->newVreg();
        $k = $b->f->newVreg();
        $b->mov($d, $w);
        $b->mov($k, $b->k(CellRuntime::K_CELL));
        $raw = $b->block();
        $done = $b->block();
        if ($this->isBindable($c, $prop)) {
            $b->cbr('eq', $this->boundBit($b, $o, $c, $prop), 0, true, $raw, $done);
        } else {
            $b->br($raw);
        }
        $b->at($raw);
        [$rw, $rk] = $this->propOperand($b, $w, $pt, self::kind($pt));
        $b->mov($d, $rw);
        $b->mov($k, $b->k($rk));
        $b->br($done);
        $b->at($done);
        return [$this->ocmpDeref($b, $d, $k), $k];
    }

    /**
     * `nrt_ocmp`: php's recursion protection around {@see ocmpFunction}. The left objects of the compares in flight
     * sit on a stack; meeting one again raises "Nesting level too deep - recursive dependency?". No depth limit
     * (a stack past its capacity stops recording). ponytail: one stack, not per fiber.
     */
    public function ocmpGuardFunction(): LirFunc
    {
        $cap = 1024;
        $this->rt->bss['nrt_ocmp_stk'] = 8 * $cap;
        $this->rt->bss['nrt_ocmp_n'] = 8;
        $b = new LirBuilder(CellRuntime::OCMP);
        $x = $b->param();
        $y = $b->param();
        $mode = $b->param();
        $stk = $b->adr('nrt_ocmp_stk');
        $na = $b->adr('nrt_ocmp_n');
        $n = $b->ld($na, 0);
        $i = $b->f->newVreg();
        $b->mov($i, $b->k(0));
        $loop = $b->block();
        $body = $b->block();
        $hit = $b->block();
        $next = $b->block();
        $push = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $n, false, $push, $body);
        $b->at($body);
        $sh = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $sh, [$i], 3));
        $b->cbr('eq', $b->ld($b->op('add', $stk, $sh), 0), $x, false, $hit, $next);
        $b->at($hit);
        $b->call(CellRuntime::NEST_ERR, [], false);
        $h2 = $b->block();
        $b->chkexc($h2, $h2);
        $b->at($h2);
        $b->ret($b->k(0));
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($push);
        $room = $b->block();
        $full = $b->block();
        $b->cbr('ge', $n, $b->k($cap), false, $full, $room);
        $b->at($full);
        $r0 = $b->call(CellRuntime::OCMP . '_in', [$x, $y, $mode]);
        $f1 = $b->block();
        $b->chkexc($f1, $f1);
        $b->at($f1);
        $b->ret($r0);
        $b->at($room);
        $sh2 = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $sh2, [$n], 3));
        $b->st($x, $b->op('add', $stk, $sh2), 0);
        $b->st($b->addi($n, 1), $na, 0);
        $r = $b->call(CellRuntime::OCMP . '_in', [$x, $y, $mode]);
        $d = $b->block();
        $b->chkexc($d, $d);
        $b->at($d);
        $b->st($n, $na, 0);
        $b->ret($r);
        return $b->f;
    }

    /** A property compare that raised (a __toString, a nested compare): `nrt_ocmp` leaves with it pending. */
    private function ocmpLeave(LirBuilder $b): void
    {
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->ret($b->k(0));
        $b->at($ok);
    }

    /**
     * Property word `$w` of declared type `$pt` (value class `$pk`) as a {@see CellRuntime} operand:
     * [word, kind]. An array / object / cell slot is boxed (a null object slot is the null cell).
     * @return int[]
     */
    private function propOperand(LirBuilder $b, int $w, Type $pt, string $pk): array
    {
        if ($pk === 'f') {
            return [$w, CellRuntime::K_FLOAT];
        }
        if ($pk === 's') {
            return [$w, CellRuntime::K_STR];
        }
        if ($pk === 'c') {
            return [$w, CellRuntime::K_CELL];
        }
        if ($pk === 'i') {
            return [$w, $pt->kind === Type::KIND_BOOL ? CellRuntime::K_BOOL : CellRuntime::K_INT];
        }
        $m = $b->k(MemoryAbi::CELL_PAYLOAD_MASK);
        if ($pk === 'a') {
            return [$b->op('orr', $b->op('and', $w, $m), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))), CellRuntime::K_CELL];
        }
        // an object slot: the null object is the null cell
        $d = $b->f->newVreg();
        $b->mov($d, $b->k(MemoryAbi::CELL_NULL));
        $yes = $b->block();
        $done = $b->block();
        $b->cbr('ne', $w, 0, true, $yes, $done);
        $b->at($yes);
        $b->mov($d, $b->op('orr', $b->op('and', $w, $m), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ))));
        $b->at($done);
        return [$d, CellRuntime::K_CELL];
    }

    /**
     * `nrt_cname(cid)` → the class's name as an immortal string ({@see CellRuntime::CNAME}), over every instantiated
     * class: a binary search of `{i64 cid, ptr name}` rows sorted by class id ({@see ObjectRuntime::FIND}; ids are
     * hashes of the name, too sparse for a direct table), "object" for an id the table does not name. A chain of
     * compares per class cost 3 % of a symfony request.
     */
    public function cnameFunction(): LirFunc
    {
        $b = new LirBuilder(CellRuntime::CNAME);
        $cid = $b->param();
        $this->data['nrt_cn_object'] = Runtime::literal('object');
        /** @var array<int, string> $names */
        $names = [];
        foreach ($this->usedClasses as $c => $_) {
            $names[$this->ct->classId($c)] = \ltrim($this->ct->classes[$c]->display(), '\\');
        }
        foreach ($this->usedEnums as $en => $_) {
            $e = self::$enumDefs[$en];
            if (!isset($this->usedClasses[$e->name])) {
                $names[$e->classId] = \ltrim($e->name, '\\');
            }
        }
        if ($this->usedClosures !== []) {
            $names[$this->ct->closureId] = 'Closure';
        }
        \ksort($names);
        $tab = '';
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($names as $id => $name) {
            $sym = 'nrt_cn_' . (string)$id;
            $this->data[$sym] = Runtime::literal($name);
            $rel[\strlen($tab) + 8] = $sym;
            $tab .= \pack('P', $id) . \pack('P', MemoryAbi::STRING_HEADER_SIZE);
        }
        $hit = $b->block();
        $miss = $b->block();
        if ($names !== []) {
            $this->ptrData['nrt_cn_tab'] = $tab;
            $this->relocs['nrt_cn_tab'] = $rel;
            $r = $b->call(ObjectRuntime::FIND, [$b->adr('nrt_cn_tab'), $b->k(\count($names)), $cid]);
            $b->cbr('eq', $r, 0, true, $miss, $hit);
            $b->at($hit);
            $b->ret($r);
        } else {
            $b->br($miss);
        }
        $b->at($miss);
        $b->ret($b->adr('nrt_cn_object', MemoryAbi::STRING_HEADER_SIZE));
        return $b->f;
    }


    // ── comparisons ───────────────────────────────────────────────────

    private const CELL_CONDS = ['<' => 'lt', '<=' => 'le', '>' => 'gt', '>=' => 'ge', '==' => 'eq', '!=' => 'ne', '<>' => 'ne'];


    /**
     * 1 when the string `$p` equals `$q`, else 0. A literal `$q` of 1..8 bytes is compared in place: the length, then
     * the word ending at the last byte with the header bytes it starts in shifted out ({@see ArrayRuntime::strEqInline}).
     */
    private function strEqLit(int $p, int $q, ?string $lit): int
    {
        $n = $lit === null ? 0 : \strlen($lit);
        if ($n < 1 || $n > 8) {
            return $this->call(ArrayRuntime::STR_EQ, [$p, $q], 'i');
        }
        $word = 0;
        for ($i = 0; $i < $n; $i = $i + 1) {
            $word = $word | (\ord($lit[$i]) << (8 * $i));
        }
        $e = $this->f->newVreg();
        $this->emit(new LirOp('cset', $e, [$this->ldw($p, MemoryAbi::STRING_LEN_OFFSET)], $n, true, '', 'eq'));
        $bytes = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$e], 0, true, '', 'eq', $done->id, $bytes->id));
        $this->start($bytes);
        $w = $this->ldw($p, $n - 8);
        if ($n < 8) {
            $w = $this->aluK('lsri', $w, 8 * (8 - $n));
        }
        $this->emit(new LirOp('cset', $e, [$w, $this->kInt($word)], 0, false, '', 'eq'));
        $this->br($done);
        $this->start($done);
        return $e;
    }
    /**
     * A comparison with a cell operand: `=== null` inline, two inline ints compared inline, the rest by
     * `EQ` / `SAME` / `CMP` (php 8's juggling). `$dst` as {@see Lower::cmp}.
     */
    private function cellCmp(Cmp $n, string $dst, int $t1, int $t2): int
    {
        $op = $n->op;
        $l = $n->left;
        $r = $n->right;
        if ($l->type->kind === Type::KIND_NULL && $r->type->kind === Type::KIND_NULL) {
            // a local the front end narrowed to null at this read: null against null
            $same = $op === '===' || $op === '==' || $op === '<=' || $op === '>=';
            return $this->branchOn($this->kInt($same ? 1 : 0), $dst, $t1, $t2);
        }
        if (self::isNull($l)) {
            $l = $n->right;
            $r = $n->left;
        }
        if (($op === '===' || $op === '!==') && self::isNull($r)) {
            $c = $this->cellOf($l);
            $own = $this->cellOwned($l);
            $k = $this->kInt(MemoryAbi::CELL_NULL);
            $res = $this->f->newVreg();
            $this->emit(new LirOp('cset', $res, [$c, $k], 0, false, '', $op === '===' ? 'eq' : 'ne'));
            if ($own) {
                $this->cellDrop($c);
            }
            return $this->branchOn($res, $dst, $t1, $t2);
        }
        $mark = \count($this->tmpV);
        [$a, $ka, $ra, $xa] = $this->operand($n->left);
        $this->holdOperand($ra, $xa);
        [$b, $kb, $rb, $xb] = $this->operand($n->right);
        $this->holdOperand($rb, $xb);
        $mode = ($ka << 4) | ($kb << 8);
        $res = $this->f->newVreg();
        $strict = $op === '===' || $op === '!==';
        $intable = ($ka === CellRuntime::K_CELL || $ka === CellRuntime::K_INT) && ($kb === CellRuntime::K_CELL || $kb === CellRuntime::K_INT)
            && !self::isNull($n->left) && !self::isNull($n->right);
        $la = self::under($n->left) instanceof \Compile\Mir\StringConst;
        $lb = self::under($n->right) instanceof \Compile\Mir\StringConst;
        // (two non-literal strings stay with the helper: either may be php's null, Runtime::NULL_STR or a never-written 0)
        $strable = $strict && ($ka === CellRuntime::K_STR || $kb === CellRuntime::K_STR)
            && ($ka === CellRuntime::K_STR || $ka === CellRuntime::K_CELL) && ($kb === CellRuntime::K_STR || $kb === CellRuntime::K_CELL)
            && ($ka !== CellRuntime::K_STR || $kb !== CellRuntime::K_STR || $la || $lb)
            && !self::isNull($n->left) && !self::isNull($n->right);
        $join = $this->f->newBlock();
        if ($strable) {
            // a string against a literal, or against a cell holding a string (tag PTR): the bytes over the header lengths;
            // a null string, a reference cell, another kind: the helper
            $slow = $this->f->newBlock();
            if ($ka === CellRuntime::K_STR && $kb === CellRuntime::K_STR) {
                [$p, $q, $ql] = $la ? [$a, $b, $lb] : [$b, $a, $la];
            } else {
                $c = $ka === CellRuntime::K_CELL ? $a : $b;
                $q = $ka === CellRuntime::K_CELL ? $b : $a;
                $ql = $ka === CellRuntime::K_CELL ? $lb : $la;
                $yes = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $slow->id, $yes->id));
                $this->start($yes);
                $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            }
            if (!$ql) {
                $chk = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$q], 0, true, '', 'eq', $slow->id, $chk->id));
                $this->start($chk);
                $this->emit(new LirOp('cbr', -1, [$q, $this->nullStr()], 0, false, '', 'eq', $slow->id, $go->id));
                $this->start($go);
            }
            $lit = $la ? self::under($n->left) : ($lb ? self::under($n->right) : null);
            $v = $lit instanceof \Compile\Mir\StringConst ? $lit->value : null;
            // of two string operands `$p` is the literal one; against a cell it is `$q`
            $e = $ka === CellRuntime::K_STR && $kb === CellRuntime::K_STR
                ? $this->strEqLit($q, $p, $v) : $this->strEqLit($p, $q, $ql ? $v : null);
            $this->emit(new LirOp('cset', $res, [$e], 0, true, '', $op === '===' ? 'ne' : 'eq'));
            $saved = $this->enterCold($slow);
            // (a non-literal string goes to the helper boxed: a null one, either representation, as php's null)
            $sa = $ka === CellRuntime::K_STR && !$la ? ($this->boxTyped($a, Type::string_()) ?? [$a])[0] : $a;
            $sb = $kb === CellRuntime::K_STR && !$lb ? ($this->boxTyped($b, Type::string_()) ?? [$b])[0] : $b;
            $ma = $ka === CellRuntime::K_STR && !$la ? CellRuntime::K_CELL : $ka;
            $mb = $kb === CellRuntime::K_STR && !$lb ? CellRuntime::K_CELL : $kb;
            $this->cmpHelper($op, $sa, $sb, ($ma << 4) | ($mb << 8), $res);
            $this->br($join);
            $this->cur = $saved;
        } elseif ($intable) {
            $slow = $this->f->newBlock();
            $ia = $ka === CellRuntime::K_INT ? $a : $this->intPayloadOr($a, $slow);
            $ib = $kb === CellRuntime::K_INT ? $b : $this->intPayloadOr($b, $slow);
            $cond = $strict ? ($op === '===' ? 'eq' : 'ne') : self::CELL_CONDS[$op];
            $this->emit(new LirOp('cset', $res, [$ia, $ib], 0, false, '', $cond));
            $saved = $this->enterCold($slow);
            $this->cmpHelper($op, $a, $b, $mode, $res);
            $this->br($join);
            $this->cur = $saved;
        } else {
            $this->cmpHelper($op, $a, $b, $mode, $res);
        }
        $this->start($join);
        $this->truncTmp($mark);
        $this->releaseOperand($ra, $xa);
        $this->releaseOperand($rb, $xb);
        return $this->branchOn($res, $dst, $t1, $t2);
    }

    /** `res` = 0/1 for `$op` through the helper. */
    private function cmpHelper(string $op, int $a, int $b, int $mode, int $res): void
    {
        $m = $this->kInt($mode);
        if ($op === '===' || $op === '!==') {
            $s = $this->call(CellRuntime::SAME, [$a, $b, $m], 'i');
            $this->emit(new LirOp('cset', $res, [$s], 0, true, '', $op === '===' ? 'ne' : 'eq'));
            return;
        }
        if ($op === '==' || $op === '!=' || $op === '<>') {
            $s = $this->call(CellRuntime::EQ, [$a, $b, $m], 'i');
            $this->emit(new LirOp('cset', $res, [$s], 0, true, '', $op === '==' ? 'ne' : 'eq'));
            return;
        }
        // CMP: -1 / 0 / 1, 2 = uncomparable (NaN): false for every ordering
        $c = $this->call(CellRuntime::CMP, [$a, $b, $m], 'i');
        $conds = ['<' => 'eq', '<=' => 'le', '>' => 'eq', '>=' => 'ls'];
        $imms = ['<' => -1, '<=' => 0, '>' => 1, '>=' => 1];
        if (!isset($conds[$op])) {
            $this->reject('cmp ' . $op, 'cell');
        }
        $this->emit(new LirOp('cset', $res, [$c], $imms[$op], true, '', $conds[$op]));
    }

    private function branchOn(int $res, string $dst, int $t1, int $t2): int
    {
        if ($dst === '') {
            $this->emit(new LirOp('cbr', -1, [$res], 0, true, '', 'ne', $t1, $t2));
            return -1;
        }
        return $res;
    }

    /** `a <=> b`: ints and floats inline, a cell operand through `CMP` (an uncomparable 2 reads as 1, php's answer for NaN). */
    private function spaceship(Spaceship $n): int
    {
        $lk = self::kind($n->left->type);
        $rk = self::kind($n->right->type);
        if ($lk === 'a' && $rk === 'a') {
            return $this->arrayCmpValue('<=>', $n->left, $n->right, true);
        }
        if ($lk === 'i' && $rk === 'i' && self::enumOf($n->left->type) !== null && self::enumOf($n->right->type) !== null) {
            // two enum cases: the same case is 0, any other pair uncomparable (php's enum handler answers 1)
            $ne = $this->f->newVreg();
            $this->emit(new LirOp('cset', $ne, [$this->expr($n->left), $this->expr($n->right)], 0, false, '', 'ne'));
            return $ne;
        }
        if (($lk === 'i' || $lk === 'f') && ($rk === 'i' || $rk === 'f')
            && ($n->left->type->kind === Type::KIND_BOOL) === ($n->right->type->kind === Type::KIND_BOOL)) {
            // (a bool beside a number compares as two bools: the cell helper)
            $f = $lk === 'f' || $rk === 'f';
            $a = $f ? $this->asF($n->left) : $this->expr($n->left);
            $b = $f ? $this->asF($n->right) : $this->expr($n->right);
            $gt = $this->f->newVreg();
            $lt = $this->f->newVreg();
            $this->emit(new LirOp('cset', $gt, [$a, $b], 0, false, '', 'gt'));
            $this->emit(new LirOp('cset', $lt, [$a, $b], 0, false, '', $f ? 'mi' : 'lt'));
            $d = $this->alu('sub', $gt, $lt);
            if ($f) {
                // NaN: neither gt nor lt → php answers 1
                $un = $this->f->newVreg();
                $this->emit(new LirOp('cset', $un, [$a, $b], 0, false, '', 'vs'));
                $d = $this->alu('orr', $d, $un);
            }
            return $d;
        }
        $mark = \count($this->tmpV);
        [$a, $ka, $ra, $xa] = $this->operand($n->left);
        $this->holdOperand($ra, $xa);
        [$b, $kb, $rb, $xb] = $this->operand($n->right);
        $this->holdOperand($rb, $xb);
        $c = $this->call(CellRuntime::CMP, [$a, $b, $this->kInt(($ka << 4) | ($kb << 8))], 'i');
        $this->truncTmp($mark);
        $this->releaseOperand($ra, $xa);
        $this->releaseOperand($rb, $xb);
        $two = $this->f->newVreg();
        $this->emit(new LirOp('cset', $two, [$c], 2, true, '', 'eq'));
        return $this->alu('sub', $c, $two);
    }
}
