<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\AllocationKind;
use Compile\Mir\ArenaContext;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Call;
use Compile\Mir\Foreach_;
use Compile\Mir\IntConst;
use Compile\Mir\Isset_;
use Compile\Mir\LoadLocal;
use Compile\Mir\Node;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Ownership;
use Compile\Mir\Passes\InsertMemoryOps;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Type;
use Compile\Mir\Unset_;
use Compile\Mir\VecCopyOnAssign;

/**
 * Arrays for {@see Lower}: the MIR array nodes onto {@see ArrayRuntime}, executing the
 * same ownership plan EmitLlvm executes — `VecCopyOnAssign` copies, the alias and
 * element-read co-owner retains of `InsertMemoryOps`, the element store's co-owner
 * retain (`rcRetainByType`: a fresh value moves in, a borrowed one is retained), the
 * displaced element's slot drop, COW before every write, foreach co-ownership and the
 * snapshot copy of a loop whose body writes its subject.
 *
 * An array value is an X vreg holding the header pointer (NULL = empty array). An element
 * is one i64 word: int / bool raw, float as its bits, string / nested array by pointer.
 */
trait LowerArrays
{
    /** @var array<string, bool> locals some store / unset / by-ref builtin writes through */
    private array $mutatedArrays = [];
    /** @var int[] arrays the enclosing foreach loops own (a snapshot or a fresh subject), released on exit */
    private array $iterOwned = [];
    /** The `(array)` view a cell's plain-object foreach arm walks: its keys become php's property names. */
    private ?\Compile\Mir\Node $propWalkView = null;

    /** The element value class of array type `$t`: i, f, s, a, or '' when not one of ours. */
    private static function elemKind(?Type $t): string
    {
        if ($t === null || !$t->isArray() || $t->element === null) {
            return '';
        }
        return self::kind($t->element);
    }

    /** An array of plain ints or floats (no enum: its elements are ordinals): `implode` writes their digits natively. */
    private static function numElems(Type $t): bool
    {
        $el = $t->isArray() ? $t->element : null;
        return $el !== null && ($el->kind === Type::KIND_INT || $el->kind === Type::KIND_FLOAT) && self::enumOf($el) === null;
    }

    /** MemoryAbi element hint for a value class. */
    private static function hintOf(Type $t): int
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT || self::enumOf($t) !== null || ($k === Type::KIND_OBJ && $t->class === 'Ffi\\Ptr')) {
            // (an `Ffi\Ptr` is its address word natively: an int element)
            return MemoryAbi::ARRAY_ELEM_HINT_INT;
        }
        if ($k === Type::KIND_FLOAT) {
            return MemoryAbi::ARRAY_ELEM_HINT_FLOAT;
        }
        if ($k === Type::KIND_BOOL) {
            return MemoryAbi::ARRAY_ELEM_HINT_BOOL;
        }
        if ($k === Type::KIND_STRING) {
            return MemoryAbi::ARRAY_ELEM_HINT_STR;
        }
        if ($k === Type::KIND_CELL || $k === Type::KIND_NULL) {
            // (a null value is stored as the null cell)
            return MemoryAbi::ARRAY_ELEM_HINT_CELL;
        }
        if (($k === Type::KIND_OBJ || $k === Type::KIND_UNION) && self::kind($t) === 'o') {
            return MemoryAbi::ARRAY_ELEM_HINT_OBJ;
        }
        return $k === Type::KIND_ARRAY ? MemoryAbi::ARRAY_ELEM_HINT_ARR : -1;
    }

    /** The hint a store into `$base` stamps: the declared element, else what the value is. */
    private function storeHint(Type $base, Type $value): int
    {
        $el = $base->element;
        $h = ($el !== null && $el->kind !== Type::KIND_UNKNOWN) ? self::hintOf($el) : self::hintOf($value);
        if ($h < 0) {
            $this->reject('array element', $base->toString() . ' <- ' . $value->toString());
        }
        return $h;
    }

    /** flags = (flags & ~hint) | hint, the `__mir_elem_stamp_raw` of a buffer that is never CELL here. */
    private function stamp(int $a, int $hint): void
    {
        $f = $this->f->newVreg();
        $this->emit(new LirOp('ld', $f, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $m = $this->f->newVreg();
        $this->emit(new LirOp('const', $m, [], ~MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $c = $this->f->newVreg();
        $this->emit(new LirOp('and', $c, [$f, $m]));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], $hint));
        $n = $this->f->newVreg();
        $this->emit(new LirOp('orr', $n, [$c, $h]));
        $this->emit(new LirOp('st', -1, [$n, $a], MemoryAbi::ARRAY_FLAGS_OFFSET));
    }

    /** A fresh array temp this consumer owns: a literal, a call (every return hands back +1), a conditional the plan owns (+1 on every arm). */
    private function freshArr(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\Cast && $n->type->isArray()) {
            // `(array)` passes an array through with its ownership, and builds a fresh one from anything else
            return $n->operand->type->isArray() ? $this->freshArr($n->operand) : true;
        }
        return $n->type->isArray() && ($n instanceof ArrayLit || $n instanceof Call || $n instanceof \Compile\Mir\Add
            || $n instanceof \Compile\Mir\StaticCall_ || $n instanceof \Compile\Mir\MethodCall_ || $this->own->condOwnedTemp($n));
    }

    /** Array temp `$a` of `$n` held by the site (released when it runs again or at return) when it is fresh. */
    private function holdFreshArr(Node $n, int $a): void
    {
        if ($this->freshArr($n)) {
            $this->holdFrameResult($this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY));
        }
    }

    /** The element type of a union / compare operand as text; null for an empty literal (it fits any shape). */
    private static function unionShape(Node $n): ?string
    {
        if ($n instanceof ArrayLit && \count($n->elements) === 0) {
            return null;
        }
        $el = $n->type->element;
        return $el === null ? '?' : $el->toString();
    }

    /**
     * `$a + $b` over arrays: {@see ArrayRuntime::UNION}, a fresh +1 array. Operands and result must share one
     * element type (the buffers are copied word for word); a mixed-shape union (the front end's cell
     * result over typed operands) is refused. A fresh operand is released after.
     */
    private function arrayUnion(\Compile\Mir\Add $n): int
    {
        $lk = self::kind($n->left->type);
        $rk = self::kind($n->right->type);
        if (($lk === 'c' || $rk === 'c') && \in_array($lk, ['a', 'c'], true) && \in_array($rk, ['a', 'c'], true) && self::cellElems($n->type)) {
            // a mixed operand: the cell `+` (php's union of two arrays, its TypeError otherwise); the array cell's payload
            return $this->aluK('andi', $this->cellArith($n->left, $n->right, CellRuntime::OP_ADD), MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if (!\in_array($lk, ['a', 'c'], true) || !\in_array($rk, ['a', 'c'], true)) {
            // an operand that is no array (`$this->redirect(...) + $ret` where the one implementation answers an object): php's
            // TypeError once both are evaluated
            $nm = fn(Node $o): string => ['a' => 'array', 'i' => 'int', 'f' => 'float', 's' => 'string', 'c' => 'mixed'][self::kind($o->type)]
                ?? (self::kind($o->type) === 'o' ? \ltrim((string)($o->type->class ?? 'object'), '\\') : 'null');
            $this->stmt($n->left);
            $this->stmt($n->right);
            $this->raise('TypeError', $this->lit('Unsupported operand types: ' . $nm($n->left) . ' + ' . $nm($n->right)), false);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if ($lk !== 'a' || $rk !== 'a') {
            $this->reject('add of ' . $n->left->type->toString() . ' and ' . $n->right->type->toString(), $n->type->toString());
        }
        if (self::cellElems($n->type)) {
            // (cell operands too: their buffers may carry another hint, {@see cellUnion})
            return $this->cellUnion($n);
        }
        $shapes = [self::unionShape($n->left), self::unionShape($n->right), $n->type->element === null ? '?' : $n->type->element->toString()];
        if ($shapes[2] === '?') {
            $this->reject('array union of different element shapes', $n->type->toString());
        }
        $mark = \count($this->tmpV);
        /** @var int[] $rel */
        $rel = [];
        /** @var int[] $vals */
        $vals = [];
        foreach ([$n->left, $n->right] as $i => $op) {
            $v = $this->expr($op);
            if ($this->freshArr($op)) {
                $this->pushTmp($v, 'a');
                $rel[] = $v;
            }
            $sh = $shapes[$i];
            if ($sh !== null && $sh !== $shapes[2]) {
                // an operand of another element shape (a cell list into a typed union, or the reverse): converted to the
                // result's, a +1 copy released after (the buffers are copied word for word)
                if (self::typedElems($n->type) && self::cellElems($op->type)) {
                    $this->raiseUsed['TypeError'] = true;
                    $v = $this->typedConv($v, $n->type, $this->lit('array union: element must be of type '), $this->lit(''));
                    $this->checkExc($this->stmtLive);
                } elseif (self::cellElems($n->type) && self::typedElems($op->type)) {
                    $this->call(ArrayRuntime::RETAIN, [$v], '');
                    $v = $this->call(ArrayRuntime::CELLIFY, [$v], 'a');
                } else {
                    $this->reject('array union of different element shapes', $n->type->toString());
                }
                $this->pushTmp($v, 'a');
                $rel[] = $v;
            }
            $vals[] = $v;
        }
        $d = $this->call(ArrayRuntime::UNION, $vals, 'a');
        $this->truncTmp($mark);
        foreach (\array_reverse($rel) as $v) {
            $this->arrRelease($v);
        }
        return $d;
    }

    /**
     * `$a + $b` into a cell-element result over operands of other element shapes: each typed operand as a cell copy
     * ({@see ArrayRuntime::CELLIFY}, by its buffer's hint), then the union.
     */
    private function cellUnion(\Compile\Mir\Add $n): int
    {
        foreach ([$n->left, $n->right] as $o) {
            $el = $o->type->element;
            if ($el !== null && self::enumOf($el) !== null) {
                $this->reject('array union of an enum array into cells', $n->type->toString());
            }
        }
        $mark = \count($this->tmpV);
        /** @var int[] $vs */
        $vs = [];
        /** @var bool[] $fr */
        $fr = [];
        foreach ([$n->left, $n->right] as $o) {
            $v = $this->expr($o);
            $fresh = $this->freshArr($o);
            if (!($o instanceof ArrayLit && ($o->elements === [] || $o->type->element?->kind === Type::KIND_CELL))) {
                // a +1 of its own, converted (CELLIFY consumes it); a cell-typed operand too: a buffer stored into a cell
                // slot keeps the hint it was built with (`$o->opts = ['a' => false]`), and UNION copies words. CELLIFY
                // boxes by the run-time hint. ponytail: a copy even of a cell-hinted buffer; a hint test when unions get hot
                if (!$fresh) {
                    $this->call(ArrayRuntime::RETAIN, [$v], '');
                }
                $v = $this->call(ArrayRuntime::CELLIFY, [$v], 'a');
                $fresh = true;
            }
            if ($fresh) {
                $this->pushTmp($v, 'a');
            }
            $vs[] = $v;
            $fr[] = $fresh;
        }
        $d = $this->call(ArrayRuntime::UNION, [$vs[0], $vs[1]], 'a');
        $this->truncTmp($mark);
        for ($i = 1; $i >= 0; $i--) {
            if ($fr[$i]) {
                $this->arrRelease($vs[$i]);
            }
        }
        return $d;
    }

    /** `$a == $b` / `===` / `<` ... between typed arrays through {@see ArrayRuntime::CMP}; `$dst` as {@see cmp}. */
    private function arrayCmp(\Compile\Mir\Cmp $n, string $dst, int $t1, int $t2): int
    {
        $res = $this->arrayCmpValue($n->op, $n->left, $n->right, false);
        return $this->branchOn($res, $dst, $t1, $t2);
    }

    /**
     * 0/1 for comparison `$op` of two arrays; `$spaceship`: the `<=>` value (-1 / 0 / 1) instead. Fresh
     * operands are released after the call.
     */
    private function arrayCmpValue(string $op, Node $l, Node $r, bool $spaceship): int
    {
        $mode = $spaceship || !($op === '==' || $op === '!=' || $op === '<>' || $op === '===' || $op === '!==')
            ? ArrayRuntime::CMP_ORDER : ($op === '===' || $op === '!==' ? ArrayRuntime::CMP_SAME : ArrayRuntime::CMP_EQ);
        $mark = \count($this->tmpV);
        $a = $this->expr($l);
        $fa = $this->freshArr($l);
        if ($fa) {
            $this->pushTmp($a, 'a');
        }
        $b = $this->expr($r);
        $fb = $this->freshArr($r);
        if ($fb) {
            $this->pushTmp($b, 'a');
        }
        $c = $this->call(ArrayRuntime::CMP, [$a, $b, $this->kInt($mode)], 'i');
        $this->truncTmp($mark);
        if ($fb) {
            $this->arrRelease($b);
        }
        if ($fa) {
            $this->arrRelease($a);
        }
        if ($spaceship) {
            $two = $this->f->newVreg();
            $this->emit(new LirOp('cset', $two, [$c], 2, true, '', 'eq'));
            return $this->alu('sub', $c, $two);
        }
        $res = $this->f->newVreg();
        if ($mode !== ArrayRuntime::CMP_ORDER) {
            $this->emit(new LirOp('cset', $res, [$c], 0, true, '', $op === '!=' || $op === '<>' || $op === '!==' ? 'eq' : 'ne'));
            return $res;
        }
        $conds = ['<' => 'eq', '<=' => 'le', '>' => 'eq', '>=' => 'ls'];
        $imms = ['<' => -1, '<=' => 0, '>' => 1, '>=' => 1];
        if (!isset($conds[$op])) {
            $this->reject('cmp ' . $op, 'array');
        }
        $this->emit(new LirOp('cset', $res, [$c], $imms[$op], true, '', $conds[$op]));
        return $res;
    }

    private function arrRelease(int $a): void
    {
        $this->call(ArrayRuntime::RELEASE, [$a], '');
    }

    /**
     * The co-owner retain of a value a container (element, literal) now holds
     * ({@see \Compile\Mir\Passes\EmitLlvmMemory::rcRetainByType}): a fresh string / array moves
     * in, a borrowed one takes +1.
     */
    private function coOwn(Node $v, int $r): void
    {
        $k = self::kind($v->type);
        if ($k === 's' && !($v instanceof StringConst) && !$this->own->tempStrOwned($v)) {
            $this->call(Runtime::RETAIN, [$r], '');
        } elseif ($k === 'a' && !$this->freshArr($v)) {
            $this->call(ArrayRuntime::RETAIN, [$r], '');
        } elseif ($k === 'o' && !$this->freshObj($v)) {
            $this->call(ObjectRuntime::RETAIN, [$r], '');
        }
    }

    /** `$v` as the element word a container slot of class `$slot` co-owns ('' = the value's class; a cell slot boxes). */
    private function slotWord(Node $v, string $slot): int
    {
        if ($slot === 'c') {
            return $this->cellElemWord($v);
        }
        if (self::kind($v->type) === 'c' && ($slot === 'o' || $slot === 'a' || $slot === 's')) {
            // a cell into a typed object / array / string slot (`$live[] = $s`, `$s` read from an erased `T|null`
            // list): its payload; an owned cell hands its count over, a borrowed one is co-owned
            $own = $this->cellOwned($v);
            $c = $this->cellOf($v);
            if ($slot === 's') {
                // a string slot: a cell holding anything but a string or null (an int array key) is converted, +1
                $w = $this->f->newVreg();
                $conv = $this->f->newBlock();
                $asIs = $this->f->newBlock();
                $chk = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $asIs->id, $chk->id));
                $this->start($chk);
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $asIs->id, $conv->id));
                $this->start($conv);
                $this->emit(new LirOp('mov', $w, [$this->call(CellRuntime::STR, [$c], 's')]));
                if ($own) {
                    $this->cellDrop($c);
                }
                $this->br($join);
                $this->start($asIs);
                $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
                $this->emit(new LirOp('mov', $w, [$p]));
                if (!$own) {
                    $has = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $has->id));
                    $this->start($has);
                    $this->call(Runtime::RETAIN, [$p], '');
                }
                $this->start($join);
                return $w;
            }
            $w = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
            if (!$own) {
                // a null cell's payload is 0 (the null object / the empty array): nothing to count
                $has = $this->f->newBlock();
                $done = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $done->id, $has->id));
                $this->start($has);
                $this->call($slot === 'o' ? ObjectRuntime::RETAIN : ($slot === 'a' ? ArrayRuntime::RETAIN : Runtime::RETAIN), [$w], '');
                $this->start($done);
            }
            return $w;
        }
        if (self::kind($v->type) === 'c' && $slot === 'i') {
            // a cell into an int slot (`$o->ids[] = $n`, `$n` an erased list's element): its integer value
            $own = $this->cellOwned($v);
            $c = $this->cellOf($v);
            $w = $this->call(CellRuntime::TO_INT, [$c], 'i');
            if ($own) {
                $this->cellDrop($c);
            }
            return $w;
        }
        if (self::kind($v->type) === 'c' && $slot === 'f') {
            // a cell into a float slot (`$a[$k] = $d += 1.5`, `$d` a float widened to a cell): its float value
            $own = $this->cellOwned($v);
            $c = $this->cellOf($v);
            $fv = $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
            if ($own) {
                $this->cellDrop($c);
            }
            $w = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $w, [$fv]));
            return $w;
        }
        $w = $this->elemWord($v, $slot);
        $this->coOwn($v, $w);
        return $w;
    }

    /** `$v` as the element word of a slot whose element class is `$slot` ('' = take the value's). */
    private function elemWord(Node $v, string $slot): int
    {
        $k = self::kind($v->type);
        if ($k === '' && ($slot === 'o' || $slot === 's') && $v instanceof \Compile\Mir\NullConst) {
            // a null into an object / string slot (`static::$cache[$k] = null` of an `array<string, C>`): the null object / string (0)
            return $this->kInt(0);
        }
        if ($k === '' || $k === 'c') {
            $this->rejectNode($v);
        }
        if ($slot === 'f' || $k === 'f') {
            $d = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $d, [$this->asF($v)]));
            return $d;
        }
        return $this->expr($v);
    }

    /** An element word read back as a value of type `$t`. */
    private function fromWord(Type $t, int $w): int
    {
        if (self::kind($t) === 'c') {
            return $this->cellElemRead($w);
        }
        if (self::kind($t) !== 'f') {
            return $w;
        }
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('bitsf', $d, [$w]));
        return $d;
    }

    /** Key class of an index node: i (int / bool), s (string), c (cell); rejects the rest. */
    private function keyKind(Node $idx): string
    {
        $e = self::enumOf($idx->type);
        if ($e !== null) {
            // an enum case is an object: never an array key (php's TypeError)
            $this->raise('TypeError', $this->lit('Cannot access offset of type ' . \ltrim($e->name, '\\') . ' on array'), false);
            $this->start($this->f->newBlock());
        }
        $k = self::kind($idx->type);
        if ($k === 'i' || $k === 's' || $k === 'c') {
            return $k;
        }
        if (($k === 'a' || $k === 'o') && ($k === 'a' || (string)$idx->type->class !== '')) {
            // an array / object key (a monomorphized clone's arm no run reaches): php's TypeError; the dead block goes on
            // with the word as an int key
            $this->raiseUsed['TypeError'] = true;
            $this->raise('TypeError', $this->lit('Cannot access offset of type ' . ($k === 'a' ? 'array' : \ltrim((string)$idx->type->class, '\\')) . ' on array'), false);
            $this->start($this->f->newBlock());
            return 'i';
        }
        $this->reject('array key', $idx->type->toString());
    }

    /** A key evaluated more than once (nested write-back) must be side-effect free. */
    private function pureKey(Node $idx): void
    {
        if ($idx instanceof \Compile\Mir\Cast && $idx->target === 'int' && self::kind($idx->operand->type) === 'f' && $idx->operand instanceof LoadLocal) {
            // a float key truncated (MirFixups::castKey): the same int every time it is evaluated
            return;
        }
        if (!self::pureKeyExpr($idx)) {
            $this->reject('nested array write with a computed key', $idx->kind);
        }
    }

    /**
     * `$this->p` in a closure whose lexical class declares no `p` (and no `__get`): the closure only runs bound to another
     * object (its bind site may be gone with a dead branch: `$redis instanceof \Predis\ClientInterface` of an absent package)
     */
    private function closureThisLacks(\Compile\Mir\PropertyAccess_ $pa): bool
    {
        if (!\str_starts_with($this->fn, '__closure_') || !($pa->object instanceof LoadLocal) || $pa->object->name !== 'this'
            || self::kind($pa->object->type) !== 'o') {
            return false;
        }
        $c = \ltrim((string)$pa->object->type->class, '\\');
        return $this->ct->has($c) && !$this->ct->isInterface($c) && $this->ct->classes[$c]->propertyOffset($pa->property) < 0
            && $this->magicFn($pa->object->type, $pa->property, '__get') === '';
    }

    /** A local, a literal, or int arithmetic over them (`&$refs[-$rid]`): the same word every time, nothing to free. */
    private static function pureKeyExpr(Node $idx): bool
    {
        if ($idx instanceof LoadLocal || $idx instanceof IntConst || $idx instanceof StringConst) {
            return true;
        }
        if ($idx instanceof ArrayAccess_ && $idx->array instanceof LoadLocal && self::pureKeyExpr($idx->index)) {
            // an element of a local (`&$refs[$slots[$i]]`): a borrowed word, the same each time it is read
            return true;
        }
        if (self::kind($idx->type) !== 'i' || !\in_array($idx->kind, [Node::KIND_NEG, Node::KIND_ADD, Node::KIND_SUB, Node::KIND_MUL], true)) {
            return false;
        }
        foreach ($idx->children() as $c) {
            if ($c === null || !self::pureKeyExpr($c)) {
                return false;
            }
        }
        return true;
    }

    /** `[sym_int, sym_str, sym_cell]` by key class. */
    private function keyed(string $kk, string $i, string $s, string $c): string
    {
        return $kk === 'i' ? $i : ($kk === 's' ? $s : $c);
    }

    private function freshKey(Node $idx, string $kk, int $key): void
    {
        if ($kk === 's' && $this->freshStr($idx)) {
            $this->release($key);
        } elseif ($kk === 'c' && $this->cellOwned($idx)) {
            $this->cellDrop($key);
        }
    }

    // ── values ────────────────────────────────────────────────────────

    private function arrayLit(ArrayLit $n): int
    {
        foreach ($n->elements as $el) {
            if ($el->value instanceof \Compile\Mir\Spread_) {
                return $this->spreadLit($n);
            }
        }
        $el0 = $n->type->isArray() ? $n->type->element : null;
        if ($n->type->isArray() && !$n->type->isShape() && ($el0 === null || $el0->kind === Type::KIND_UNKNOWN)) {
            // an erased literal whose elements are of several kinds (a synthesized pack in symfony's
            // EarlyExpirationDispatcher::__invoke), or holding a cell (a cell receiver's variadic arm): a cell buffer, each
            // element boxed, as its readers decode an erased array by the buffer's hint
            $h0 = -2;
            foreach ($n->elements as $el) {
                $h = self::hintOf($el->value->type);
                if (($h0 !== -2 && $h !== $h0) || self::kind($el->value->type) === 'c') {
                    $n->type = $n->type->key === null ? Type::vec(Type::cell()) : Type::assoc($n->type->key, Type::cell());
                    break;
                }
                $h0 = $h;
            }
        }
        $arena = $n->allocKind === AllocationKind::ARENA;
        $cnt = \count($n->elements);
        if ($cnt === 0) {
            if (!$arena) {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('const', $d, [], 0));
                return $d;
            }
            return $this->callK($arena ? ArrayRuntime::ALLOC_A : ArrayRuntime::ALLOC, [0, 0]);
        }
        if (!$arena) {
            $sym = $this->constArray($n);
            if ($sym !== '') {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('adr', $d, [], -MemoryAbi::RC_TAG_OFFSET, false, $sym));
                return $d;
            }
        }
        $dense = $cnt <= 4000;
        $strKey = false;
        foreach ($n->elements as $i => $el) {
            if ($el->key !== null && !($el->key instanceof IntConst && $el->key->value === $i)) {
                $dense = false;
            }
            if ($el->key !== null && self::kind($el->key->type) !== 'i') {
                $strKey = true;
            }
        }
        $a = $this->callK($arena ? ArrayRuntime::ALLOC_A : ArrayRuntime::ALLOC, [$cnt, $strKey ? 1 : 0]);
        if ($strKey && !$dense && self::distinctStrLitKeys($n)) {
            // every key a distinct non-numeric string literal (`['id' => $i, 'name' => …]`): the entries written in
            // order, as the hashed layout holds them (the immortal key needs no count; the index is built by the
            // first lookup that wants one), instead of a find-then-push per key
            $hint = -2;
            foreach ($n->elements as $i => $el) {
                $h = $this->storeHint($n->type, $el->value->type);
                $hint = ($hint === -2 || $hint === $h) ? $h : -1;
                $w = $this->slotWord($el->value, self::elemKind($n->type));
                $e = MemoryAbi::ARRAY_HEADER_SIZE + $i * MemoryAbi::ARRAY_ENTRY_SIZE;
                $this->emit(new LirOp('st', -1, [$this->kInt(MemoryAbi::ARRAY_KIND_STRING), $a], $e + MemoryAbi::ARRAY_ENTRY_KIND_OFFSET));
                $this->emit(new LirOp('st', -1, [$this->lit($el->key instanceof StringConst ? $el->key->value : ''), $a], $e + MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
                $this->emit(new LirOp('st', -1, [$w, $a], $e + MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
                // (counted per entry: a later value that throws leaves the entries so far for the cleanup to drop)
                $this->emit(new LirOp('st', -1, [$this->kInt($i + 1), $a], MemoryAbi::ARRAY_LENGTH_OFFSET));
            }
            if ($hint < 0) {
                $this->reject('array literal of mixed element kinds', $n->type->toString());
            }
            $this->stamp($a, $hint);
            return $a;
        }
        $hint = -2;
        $dropF = $dense || self::distinctConstKeys($n) ? '' : $this->slotDropFlavor($n->type);
        foreach ($n->elements as $i => $el) {
            $h = $this->storeHint($n->type, $el->value->type);
            $hint = ($hint === -2 || $hint === $h) ? $h : -1;
            if ($dense) {
                $w = $this->slotWord($el->value, self::elemKind($n->type));
                $this->emit(new LirOp('st', -1, [$w, $a], MemoryAbi::ARRAY_HEADER_SIZE + $i * 8));
                continue;
            }
            if ($el->key === null) {
                $w = $this->slotWord($el->value, self::elemKind($n->type));
                $this->emit(new LirOp('call', $a, [$a, $w], 0, false, ArrayRuntime::APPEND));
                continue;
            }
            $kk = $this->keyKind($el->key);
            $key = $this->expr($el->key);
            $w = $this->slotWord($el->value, self::elemKind($n->type));
            $old = $dropF === '' || $i === 0 ? -1 : $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$a, $key], 'i');
            $this->emit(new LirOp('call', $a, [$a, $key, $w], 0, false, $this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C)));
            if ($old >= 0) {
                $this->elemSlotDrop($dropF, $old, $n, $this->kInt(\max($h, 0)));
            }
            $this->freshKey($el->key, $kk, $key);
        }
        if ($dense) {
            $len = $this->f->newVreg();
            $this->emit(new LirOp('const', $len, [], $cnt));
            $this->emit(new LirOp('st', -1, [$len, $a], MemoryAbi::ARRAY_LENGTH_OFFSET));
            $this->emit(new LirOp('st', -1, [$len, $a], MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        }
        if ($hint < 0) {
            $this->reject('array literal of mixed element kinds', $n->type->toString());
        }
        $this->stamp($a, $hint);
        return $a;
    }

    /**
     * A constant literal as static data (LLVM's immortalLitPtr): tag, header and entries in the writable data section,
     * rc {@see MemoryAbi::IMMORTAL_ARRAY_RC}, so every writer copies first and no release frees it; the hash index is
     * built lazily into the static header, as for any buffer. Qualifies: a non-empty, non-arena literal whose keys are
     * all absent or all distinct int / canonical string constants and whose values are constants of the element's slot
     * class (int, bool, float, string, a nested such literal; in a cell buffer int, bool, float, null — a tagged
     * pointer is not a relocation). Answers the data symbol ('' when the literal does not qualify).
     */
    private function constArray(ArrayLit $n): string
    {
        $cnt = \count($n->elements);
        $slot = self::elemKind($n->type);
        if ($cnt === 0 || ($slot !== 'i' && $slot !== 'f' && $slot !== 's' && $slot !== 'a' && $slot !== 'c')) {
            return '';
        }
        $keyed = 0;
        $packed = true;
        $next = 0;
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($n->elements as $i => $el) {
            $k = $el->key;
            if ($k === null) {
                continue;
            }
            $keyed++;
            // (a PHP_INT_MAX key has no next free index to precompute: the run-time store handles it)
            if ($k instanceof IntConst && self::kind($k->type) === 'i' && $k->value !== \PHP_INT_MAX) {
                $id = 'i' . (string)$k->value;
                $packed = $packed && $k->value === $i;
                $next = $k->value >= $next ? $k->value + 1 : $next;
            } elseif ($k instanceof StringConst && !\Compile\Mir\Type::isIntKey($k->value)) {
                $id = 's' . $k->value;
                $packed = false;
            } else {
                return '';
            }
            if (isset($seen[$id])) {
                return '';
            }
            $seen[$id] = true;
        }
        if ($keyed !== 0 && $keyed !== $cnt) {
            return '';
        }
        $hdr = -MemoryAbi::RC_TAG_OFFSET + MemoryAbi::ARRAY_HEADER_SIZE;
        $stride = $packed ? MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE : MemoryAbi::ARRAY_ENTRY_SIZE;
        /** @var array<int, int> $words byte offset / 8 → word */
        $words = \array_fill(0, \intdiv($hdr + $cnt * $stride, 8), 0);
        /** @var array<int, string> $rel */
        $rel = [];
        $hint = -2;
        foreach ($n->elements as $i => $el) {
            $v = $el->value;
            $at = $hdr + $i * $stride;
            if (!$packed) {
                $k = $el->key;
                $w = \intdiv($at + MemoryAbi::ARRAY_ENTRY_KEY_OFFSET, 8);
                if ($k instanceof StringConst) {
                    $words[\intdiv($at + MemoryAbi::ARRAY_ENTRY_KIND_OFFSET, 8)] = MemoryAbi::ARRAY_KIND_STRING;
                    $words[$w] = MemoryAbi::STRING_HEADER_SIZE;
                    $rel[$w * 8] = $this->litSym($k->value);
                } elseif ($k instanceof IntConst) {
                    $words[\intdiv($at + MemoryAbi::ARRAY_ENTRY_KIND_OFFSET, 8)] = MemoryAbi::ARRAY_KIND_INT;
                    $words[$w] = $k->value;
                }
                $at += MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET;
            }
            $w = \intdiv($at, 8);
            $vk = self::kind($v->type);
            if ($slot === 'c') {
                if ($v instanceof \Compile\Mir\NullConst) {
                    $words[$w] = MemoryAbi::CELL_NULL;
                } elseif ($v instanceof \Compile\Mir\BoolConst) {
                    $words[$w] = MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL) | ($v->value ? 1 : 0);
                } elseif ($v instanceof IntConst && $vk === 'i' && $v->type->kind === Type::KIND_INT
                    && $v->value >= -(1 << 47) && $v->value < (1 << 47)) {
                    $words[$w] = MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) | ($v->value & MemoryAbi::CELL_PAYLOAD_MASK);
                } elseif ($v instanceof \Compile\Mir\FloatConst && !\is_nan($v->value) && ((\__float_bits($v->value) >> 48) & 0xffff) !== 0) {
                    // (a NaN and a top-16-zero double are boxed at run time, boxFloat's cold arm)
                    $words[$w] = \__float_bits($v->value);
                } else {
                    return '';
                }
            } elseif ($slot === 'i' && $v instanceof IntConst && $vk === 'i') {
                $words[$w] = $v->value;
            } elseif ($slot === 'i' && $v instanceof \Compile\Mir\BoolConst) {
                $words[$w] = $v->value ? 1 : 0;
            } elseif ($slot === 'f' && $v instanceof \Compile\Mir\FloatConst) {
                $words[$w] = \__float_bits($v->value);
            } elseif ($slot === 's' && $v instanceof StringConst) {
                $words[$w] = MemoryAbi::STRING_HEADER_SIZE;
                $rel[$w * 8] = $this->litSym($v->value);
            } elseif ($slot === 'a' && $v instanceof ArrayLit && $vk === 'a') {
                // (an empty array is the null word natively)
                if ($v->elements !== []) {
                    $child = $this->constArray($v);
                    if ($child === '') {
                        return '';
                    }
                    $words[$w] = -MemoryAbi::RC_TAG_OFFSET;
                    $rel[$w * 8] = $child;
                }
            } else {
                return '';
            }
            $h = $this->storeHint($n->type, $v->type);
            if ($hint !== -2 && $hint !== $h) {
                return '';
            }
            $hint = $h;
        }
        $at = -MemoryAbi::RC_TAG_OFFSET;
        $words[0] = MemoryAbi::ARRAY_TAG_MAGIC;
        $words[\intdiv($at + MemoryAbi::ARRAY_LENGTH_OFFSET, 8)] = $cnt;
        $words[\intdiv($at + MemoryAbi::ARRAY_CAPACITY_OFFSET, 8)] = $cnt;
        $words[\intdiv($at + MemoryAbi::ARRAY_NEXT_INT_OFFSET, 8)] = $packed ? $cnt : $next;
        $words[\intdiv($at + MemoryAbi::ARRAY_RC_OFFSET, 8)] = MemoryAbi::IMMORTAL_ARRAY_RC;
        $words[\intdiv($at + MemoryAbi::ARRAY_FLAGS_OFFSET, 8)] = $hint | ($packed ? 0 : MemoryAbi::ARRAY_FLAG_HASHED);
        $bytes = '';
        foreach ($words as $x) {
            $bytes .= \pack('P', $x);
        }
        // named by content, like a string literal ({@see litSym})
        $s = $bytes;
        foreach ($rel as $off => $t) {
            $s .= ' ' . (string)$off . ' ' . $t;
        }
        $sym = 'ka' . \sha1($s);
        $this->rwData[$sym] = $bytes;
        if ($rel !== []) {
            $this->relocs[$sym] = $rel;
        }
        return $sym;
    }

    /** Every key of literal `$n` a string literal php keeps as a string (not `"12"`), no two alike. */
    private static function distinctStrLitKeys(ArrayLit $n): bool
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($n->elements as $el) {
            $k = $el->key;
            if (!($k instanceof StringConst) || \Compile\Mir\Type::isIntKey($k->value) || isset($seen["\0" . $k->value])) {
                return false;
            }
            $seen["\0" . $k->value] = true;
        }
        return true;
    }

    /** Every element of `$n` keyed by an int or string constant, no two alike: no store of it replaces another. */
    private static function distinctConstKeys(ArrayLit $n): bool
    {
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($n->elements as $el) {
            $k = $el->key;
            $s = $k instanceof IntConst ? (string)$k->value : ($k instanceof StringConst ? $k->value : null);
            if ($s === null || isset($seen["\0" . $s])) {
                return false;
            }
            $seen["\0" . $s] = true;
        }
        return true;
    }

    /** @param int[] $consts */
    private function callK(string $sym, array $consts): int
    {
        /** @var int[] $args */
        $args = [];
        foreach ($consts as $c) {
            $v = $this->f->newVreg();
            $this->emit(new LirOp('const', $v, [], $c));
            $args[] = $v;
        }
        return $this->call($sym, $args, 'i');
    }

    /** An array-valued operand (a local, a nested read, a call, a literal). */
    private function arrBase(Node $base): int
    {
        if (self::kind($base->type) !== 'a') {
            $this->rejectNode($base);
        }
        return $this->expr($base);
    }

    /**
     * `$a[$k]` read. A missing key raises `\OutOfBoundsException` with php's warning text (where php
     * warns and reads null, the superset throws — issue #718); isset / ?? / array_key_exists do not read.
     */
    private function arrayGet(ArrayAccess_ $n): int
    {
        if ($n->array instanceof ArrayAccess_ && $n->array->type->kind === Type::KIND_UNKNOWN && self::kind($n->array->type) === ''
            && self::cellElems($n->array->array->type)) {
            // a level of an erased-element array the front end left untyped (`$maps[$k][$v]`): a cell level
            $lv = clone $n->array;
            $lv->type = Type::cell();
            $n = clone $n;
            $n->array = $lv;
        }
        if (self::kind($n->array->type) === 'o') {
            return $this->offsetCall($n->array, 'offsetGet', $n->index, null, $n->type);
        }
        if (self::kind($n->array->type) === 'c') {
            $r = $this->anyClassIs('ArrayAccess') ? $this->cellOffsetGet($n) : $this->cellBaseGet($n);
            $rk = self::kind($n->type);
            if ($rk !== 'c' && $rk !== '' && $n->type->kind !== Type::KIND_UNION) {
                // a read the front end typed from the array's doc type (`?string[]`) over a local native keeps as a cell
                // (a null-or-array local, MirFixups): the element is a cell, unboxed to the node's class
                return $this->unboxTo($n->type, $r, '', '', true);
            }
            return $r;
        }
        if ($this->freshArr($n->array)) {
            $rk = self::kind($n->type);
            if ($rk === 'c' && $n->type->kind !== Type::KIND_UNION) {
                // `f()['k']` of a cell: the element taken out with a count of its own before the temp goes, held by the site
                // to the end of the statement as the borrow the read answers
                $mark = \count($this->tmpV);
                $a = $this->arrBase($n->array);
                $this->pushTmp($a, 'a');
                $r = $this->arrayGetFrom($n, $a);
                $this->truncTmp($mark);
                $this->cellRetain($r);
                $this->arrRelease($a);
                $this->holdCellResult($r);
                return $r;
            }
            if (($rk !== 'i' && $rk !== 'f') || $n->type->kind === Type::KIND_UNION) {
                // a counted element is a borrow of the temp: the site holds the temp to the frame's exit
                $a = $this->arrBase($n->array);
                $this->holdFreshArr($n->array, $a);
                return $this->arrayGetFrom($n, $a);
            }
            // `stats()['fires']`: a scalar copied out, then the temp released (held across a missing-key raise)
            $mark = \count($this->tmpV);
            $a = $this->arrBase($n->array);
            $this->pushTmp($a, 'a');
            $r = $this->arrayGetFrom($n, $a);
            $this->truncTmp($mark);
            $this->arrRelease($a);
            return $r;
        }
        return $this->arrayGetFrom($n, $this->arrBase($n->array));
    }

    /** {@see arrayGet} of array `$a` (evaluated). */
    private function arrayGetFrom(ArrayAccess_ $n, int $a): int
    {
        $kk = $this->keyKind($n->index);
        $key = $this->expr($n->index);
        if (($n->probe || !$n->missThrows) && \in_array(self::kind($n->type), ['i', 'f', 'a', 'o', 'c', 's'], true) && self::enumOf($n->type) === null) {
            // (a quiet read, `@$a[$k]` or a fetch the compiler made: null, as a probe)
            return $this->probeRead($n, $a, $kk, $key);
        }
        if ($n->probe || !$n->missThrows) {
            // a probed level of no known class (a key a shape does not name: `isset($doc['m'][$k])`): a miss reads 0
            $mark = \count($this->tmpV);
            if ($kk === 's' && $this->freshStr($n->index)) {
                $this->pushTmp($key, 's');
            }
            $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
            $this->truncTmp($mark);
            $this->freshKey($n->index, $kk, $key);
            $d = $this->f->newVreg();
            $hit = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('const', $d, [], 0));
            $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $hit->id));
            $this->start($hit);
            $this->emit(new LirOp('mov', $d, [$this->erasedRead($n, $a, $this->ldw($p, 0))]));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        if ($kk === 'i') {
            if (self::kind($n->type) === 'c' && \str_starts_with($this->fn, '__mc_rtramp_') && self::enumOf($n->array->type->element ?? Type::cell()) === null) {
                // a trampoline's argument `$a[i]` (cold code, ~30k bodies in an app): one call for the lookup, the hint
                // conversion and the reference unwrap; the miss raises here
                $c = $this->cellMark($this->call(StdRuntime::ELEM_AT, [$a, $key], 'c'));
                $miss = $this->f->newBlock();
                $ok = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(StdRuntime::ELEM_MISS)], 0, false, '', 'eq', $miss->id, $ok->id));
                $saved = $this->enterCold($miss);
                $this->raise('OutOfBoundsException', $this->call(ArrayRuntime::KEY_MSG, [$key], 's'), true);
                $this->cur = $saved;
                $this->start($ok);
                return $c;
            }
            return $this->erasedRead($n, $a, $this->getInt($a, $key));
        }
        $mark = \count($this->tmpV);
        if ($kk === 's' && $this->freshStr($n->index)) {
            $this->pushTmp($key, 's');
        }
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->missRaise($p, $kk, $key);
        $this->truncTmp($mark);
        $w = $this->ldw($p, 0);
        $this->freshKey($n->index, $kk, $key);
        return $this->erasedRead($n, $a, $w);
    }

    private int $kfN = 0;

    /**
     * php's delayed fetch under `??` / a one-target isset ({@see ArrayAccess_::keyBeforeBase}): over a variable base the
     * key runs before the base is read (`$this->a[$this->key()] ?? d` reads the array key() left), as EmitLlvm orders
     * it. A key that can run code is evaluated here and bound to a synthetic local for the probe; {@see keysDone} puts
     * the node back and releases the key. @return array<int, array{0: ArrayAccess_, 1: Node, 2: int, 3: string}>
     */
    private function keysFirst(Node $n): array
    {
        $targets = $n instanceof NullCoalesce_ ? [$n->left] : ($n instanceof Isset_ && \count($n->targets) === 1 ? $n->targets : []);
        $out = [];
        foreach ($targets as $aa) {
            if (!($aa instanceof ArrayAccess_)) {
                continue;
            }
            $old = $aa->index;
            $ik = $old->kind;
            $kk = self::kind($old->type);
            if ($ik === Node::KIND_LOAD_LOCAL || $ik === Node::KIND_INT_CONST || $ik === Node::KIND_STRING_CONST || self::isNull($old)
                || !\in_array($kk, ['i', 's', 'c'], true) || !\in_array(self::kind($aa->array->type), ['a', 'c'], true) || !ArrayAccess_::keyBeforeBase($aa->array)) {
                continue;
            }
            $v = $this->expr($old);
            $rel = $kk === 's' ? ($this->freshStr($old) ? 's' : '') : ($kk === 'c' && $this->cellOwned($old) ? 'c' : '');
            if ($rel !== '') {
                $this->pushTmp($v, $rel);
            }
            $tmp = '__kf' . (string)$this->kfN++;
            $this->localKind[$tmp] = $kk;
            $this->locals[$tmp] = $v;
            $aa->index = new LoadLocal($tmp, $old->type);
            $out[] = [$aa, $old, $v, $rel];
        }
        return $out;
    }

    /** @param array<int, array{0: ArrayAccess_, 1: Node, 2: int, 3: string}> $held */
    private function keysDone(array $held, int $mark): void
    {
        $this->truncTmp($mark);
        foreach ($held as $h) {
            $h[0]->index = $h[1];
            if ($h[3] === 's') {
                $this->release($h[2]);
            } elseif ($h[3] === 'c') {
                $this->cellDrop($h[2]);
            }
        }
    }

    /**
     * A probe read (the element under isset / empty / `??`, or the base of one: `$a['x']['y'] ?? d`): a missing
     * key reads php's null in the read's own class (0, 0.0, `[]`, a null object, CELL_NULL, NULL_STR), never raises.
     */
    private function probeRead(ArrayAccess_ $n, int $a, string $kk, int $key): int
    {
        $k = self::kind($n->type);
        $d = $k === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
        if ($k === 'c') {
            $this->f->cellVregs[$d] = true;
        }
        $mark = \count($this->tmpV);
        if ($kk === 's' && $this->freshStr($n->index)) {
            $this->pushTmp($key, 's');
        }
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->truncTmp($mark);
        $this->freshKey($n->index, $kk, $key);
        $ok = $this->f->newBlock();
        $miss = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $miss->id, $ok->id));
        $this->start($ok);
        $w = $this->ldw($p, 0);
        $this->emit(new LirOp('mov', $d, [$this->erasedRead($n, $a, $w)]));
        $this->br($join);
        $this->start($miss);
        $def = match ($k) {
            'f' => $this->toF($this->kInt(0)),
            'c' => $this->cellConst(MemoryAbi::CELL_NULL),
            's' => $this->nullStr(),
            default => $this->kInt(0),
        };
        $this->emit(new LirOp('mov', $d, [$def]));
        $this->br($join);
        $this->start($join);
        return $d;
    }

    /**
     * The word of `$l`'s element (just loaded from its slot) in `$l`'s own class. Over a cell buffer (an erased base whose
     * field the front end typed: a shape key, a literal's key) the element is a cell: decoded by the buffer's hint, a null
     * element goes to `$no` (`??`). ponytail: a cell of another class than the claim reads its payload, as {@see erasedRead}.
     */
    private function typedElemWord(ArrayAccess_ $l, int $a, int $w, \Compile\Native\LirBlock $no): int
    {
        $el = $l->array->type->element;
        $k = self::kind($l->type);
        if (!($el === null || $el->kind === Type::KIND_UNKNOWN || $el->kind === Type::KIND_CELL) || $k === 'c' || $k === '' || self::enumOf($l->type) !== null) {
            return $w;
        }
        $c = $this->elemCellRead($w, $this->ldw($a, MemoryAbi::ARRAY_FLAGS_OFFSET));
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $ok->id));
        $this->start($ok);
        if ($k === 'i') {
            return $this->call($l->type->kind === Type::KIND_BOOL ? CellRuntime::TRUTHY : CellRuntime::TO_INT, [$c], 'i');
        }
        if ($k === 'f') {
            $bits = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $bits, [$this->call(CellRuntime::TO_FLOAT, [$c], 'f')]));
            return $bits;
        }
        return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** `$p` (an element address from `lookup*`) is 0: raise the missing-key exception in a cold block. */
    private function missRaise(int $p, string $kk, int $key): void
    {
        $miss = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $miss->id, $ok->id));
        $saved = $this->enterCold($miss);
        $msg = $this->call($this->keyed($kk, ArrayRuntime::KEY_MSG, ArrayRuntime::KEY_MSG_S, ArrayRuntime::KEY_MSG_C), [$key], 's');
        $this->raise('OutOfBoundsException', $msg, true);
        $this->cur = $saved;
        $this->start($ok);
    }

    /**
     * The packed arm inline, the way `__mir_array_get_int`'s is inlined on the LLVM path:
     * non-NULL, not hashed, `i < len` (unsigned) → the slot address (value at +H); else `$slow`.
     */
    private function packedSlot(int $a, int $i, LirBlock $slow): int
    {
        $c1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $slow->id, $c1->id));
        $this->start($c1);
        $fl = $this->f->newVreg();
        $this->emit(new LirOp('ld', $fl, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('andi', $h, [$fl], MemoryAbi::ARRAY_FLAG_HASHED));
        $c2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $slow->id, $c2->id));
        $this->start($c2);
        $len = $this->f->newVreg();
        $this->emit(new LirOp('ld', $len, [$a], MemoryAbi::ARRAY_LENGTH_OFFSET));
        $c3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$i, $len], 0, false, '', 'hs', $slow->id, $c3->id));
        $this->start($c3);
        $sh = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $sh, [$i], 3));
        $p = $this->f->newVreg();
        $this->emit(new LirOp('add', $p, [$a, $sh]));
        return $p;
    }

    /** `get(a, i)` with the packed arm inline. */
    private function getInt(int $a, int $i): int
    {
        $w = $this->f->newVreg();
        $slow = $this->f->newBlock();
        $join = $this->f->newBlock();
        $p = $this->packedSlot($a, $i, $slow);
        $this->emit(new LirOp('ld', $w, [$p], MemoryAbi::ARRAY_HEADER_SIZE));
        $this->br($join);
        $this->start($slow);
        $q = $this->call(ArrayRuntime::LOOKUP, [$a, $i], 'i');
        $this->missRaise($q, 'i', $i);
        $this->emit(new LirOp('ld', $w, [$q], 0));
        $this->start($join);
        return $w;
    }

    /** COW only when shared: the call is skipped for NULL and rc ≤ 1 (an rc-1 or arena buffer). */
    private function cowInline(int $l): void
    {
        $chk = $this->f->newBlock();
        $do = $this->f->newBlock();
        $skip = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$l], 0, true, '', 'eq', $skip->id, $chk->id));
        $this->start($chk);
        $rc = $this->f->newVreg();
        $this->emit(new LirOp('ld', $rc, [$l], MemoryAbi::ARRAY_RC_OFFSET));
        $this->emit(new LirOp('cbr', -1, [$rc], 1, true, '', 'le', $skip->id, $do->id));
        $this->start($do);
        $this->emit(new LirOp('call', $l, [$l], 0, false, ArrayRuntime::COW));
        $this->start($skip);
    }

    /** isset / array_key_exists of one element: 1 / 0 (typed elements are never null). */
    private function arrayHas(ArrayAccess_ $n): int
    {
        $fresh = $this->freshArr($n->array);
        $mark = \count($this->tmpV);
        if ($fresh) {
            // `isset(self::MAP[$k])`, `isset(f()[$k])`: the temp held while the key evaluates, released after the probe
            $a = $this->expr($n->array);
            $this->pushTmp($a, 'a');
        } else {
            $a = $this->arrBase($n->array);
        }
        $kk = $this->keyKind($n->index);
        $key = $this->expr($n->index);
        $r = $this->call($this->keyed($kk, ArrayRuntime::HAS, ArrayRuntime::HAS_S, ArrayRuntime::HAS_C), [$a, $key], 'i');
        $this->freshKey($n->index, $kk, $key);
        if ($fresh) {
            $this->truncTmp($mark);
            $this->releaseKind('a', $a);
        }
        return $r;
    }

    /** `isset($s[$i])` of a string: `$i` (from the end when negative) inside the string; a null string has no offsets. */
    private function strOffsetSet(ArrayAccess_ $t): int
    {
        $s = $this->expr($t->array);
        $i = $this->expr($t->index);
        $h = $this->f->newVreg();
        $this->emit(new LirOp('const', $h, [], 0));
        $live = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$s], 0, true, '', 'eq', $join->id, $chk->id));
        $this->start($chk);
        $this->emit(new LirOp('cbr', -1, [$s, $this->nullStr()], 0, false, '', 'eq', $join->id, $live->id));
        $this->start($live);
        $len = $this->f->newVreg();
        $this->emit(new LirOp('ld', $len, [$s], MemoryAbi::STRING_LEN_OFFSET));
        $neg = $this->f->newVreg();
        $this->emit(new LirOp('cset', $neg, [$i], 0, true, '', 'lt'));
        // `$i < 0`: `$i + len`; then 0 <= idx < len, one unsigned compare
        $idx = $this->alu('add', $i, $this->alu('mul', $neg, $len));
        $this->emit(new LirOp('cset', $h, [$idx, $len], 0, false, '', 'lo'));
        $this->start($join);
        return $h;
    }

    /**
     * `isset($s[$k][$j])` over a string: the inner offset probed ({@see strKeyed}, php's isset key rules), and only when
     * it is set the one-byte string it reads is probed at `$j`.
     */
    private function nestedStrOffsetSet(ArrayAccess_ $t): int
    {
        /** @var ArrayAccess_ $in */
        $in = $t->array;
        $d = $this->kInt(0);
        $ik = $this->strKeyed($in, 'coalesce');
        if ($ik === null) {
            return $d;
        }
        $yes = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->strOffsetSet($ik)], 0, true, '', 'eq', $join->id, $yes->id));
        $this->start($yes);
        $s1 = $this->expr($ik);
        $tmp = "\0nso" . (string)$this->nCellRecv++;
        $this->locals[$tmp] = $s1;
        $this->localKind[$tmp] = 's';
        $o = new ArrayAccess_(new LoadLocal($tmp, Type::string_()), $t->index, $t->type);
        $o->line = $t->line;
        $o->probe = true;
        $ok = $this->strKeyed($o, 'isset');
        $this->emit(new LirOp('mov', $d, [$ok === null ? $this->kInt(0) : $this->strOffsetSet($ok)]));
        $this->release($s1);
        $this->br($join);
        $this->start($join);
        return $d;
    }

    /** @var array<string, bool> `fn:name` of locals the function being lowered names in an `unset` ({@see unsetsLocal}) */
    private array $unsetNames = [];
    private string $unsetFn = '';

    /** Is every store into local `$name` of the function being lowered an array literal? */
    private function literalArrayLocal(string $name): bool
    {
        /** @var Node[] $st */
        $st = [$this->fd->body];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof StoreLocal && $x->name === $name && !($x->value instanceof ArrayLit)) {
                return false;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $st[] = $c;
                }
            }
        }
        return true;
    }

    /** Is `$name` a static the function declares null (`static $d = null;`, typed by its stores)? */
    private function nullStatic(string $name): bool
    {
        $this->unsetsLocal($name);
        return isset($this->unsetNames['static:' . $name]);
    }

    /** Does the function being lowered `unset($name)` anywhere? */
    private function unsetsLocal(string $name): bool
    {
        if ($this->unsetFn !== $this->fn) {
            $this->unsetFn = $this->fn;
            $this->unsetNames = [];
            /** @var Node[] $st */
            $st = [$this->fd->body];
            while ($st !== []) {
                $x = \array_pop($st);
                if ($x instanceof Unset_) {
                    foreach ($x->targets as $u) {
                        if ($u instanceof LoadLocal) {
                            $this->unsetNames[$u->name] = true;
                        }
                    }
                }
                if ($x instanceof \Compile\Mir\StaticLocalDecl_ && ($x->init === null || $x->init->kind === Node::KIND_NULL_CONST)) {
                    $this->unsetNames['static:' . $x->name] = true;
                }
                foreach ($x->children() as $c) {
                    if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                        $st[] = $c;
                    }
                }
            }
        }
        return isset($this->unsetNames[$name]);
    }

    private function issetExpr(Isset_ $n): int
    {
        $d = $this->f->newVreg();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('const', $d, [], 0));
        foreach ($n->targets as $t) {
            for ($ib = $t instanceof ArrayAccess_ ? $t->array : null; $ib instanceof ArrayAccess_; $ib = $ib->array) {
                // an inner level of `isset($a['m'][$k])` is probed too: a missing one makes the isset false, never raises
                $ib->probe = true;
            }
            $pe = null;
            $pb = $t instanceof ArrayAccess_ ? $t->array : null;
            while ($pb instanceof ArrayAccess_) {
                $pb = $pb->array;
            }
            $pp = $pb === null ? null : $this->probedProp($pb);
            if ($pp !== null) {
                // `isset($a[$k]->l['x'])`: a missing / null element is not set, no property read of null
                $pe = [$this->f->newBlock(), $pp, $pp->object];
                $o = $this->probeObjElem($pe[2], $pe[0]);
                $tmp = '__pe' . (string)$this->kfN++;
                $this->localKind[$tmp] = $o[1];
                $this->locals[$tmp] = $o[0];
                $pe[1]->object = new LoadLocal($tmp, $pe[2]->type);
            }
            // `isset($this->undeclared[$k])`: the property level reads quietly (php's isset raises nothing)
            $q0 = $this->quietProp;
            $qi0 = $this->quietInit;
            // the co-owned base temp (SpillFreshBases) of `isset($this->p[$k])` tests the property, it does not read it
            if ($pb instanceof \Compile\Mir\StoreLocal && \str_starts_with($pb->name, '__fb_')) { $pb = $pb->value; }
            if ($t instanceof ArrayAccess_ && $pb instanceof \Compile\Mir\PropertyAccess_) {
                $this->quietProp = true;
                // (an uninitialized typed array property holds the empty buffer: not set, no Error)
                $this->quietInit = \in_array(self::kind($pb->type), ['a', 'c', 'o'], true);
            }
            if ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'o') {
                $h = $this->offsetCall($t->array, 'offsetExists', $t->index, null, Type::bool_());
            } elseif ($t instanceof LoadLocal && self::kind($t->type) === 'c') {
                $h = $this->cellSet($t);
            } elseif ($t instanceof LoadLocal && ($this->localKind[$t->name] ?? '') === 'c' && (!$this->isRef($t->name) || !isset($this->unboundFlag[$t->name]))) {
                // a cell local the front end typed otherwise at this read (`$a = 'old'` then extract() rebinds it, a name
                // only extract() defines; a global made a cell, MirFixups::refCellGlobals): its cell
                $h = $this->cellSet(new LoadLocal($t->name, Type::cell()));
            } elseif ($t instanceof LoadLocal && ($this->isRef($t->name) || isset($this->locals[$t->name])) && self::enumOf($t->type) === null
                && \in_array(self::kind($t->type), ['s', 'o'], true) && ($this->localKind[$t->name] ?? '') === self::kind($t->type)) {
                // a string / object local (a static / global one through its box): set unless it holds null (0, or the
                // null string `unset` leaves)
                $v = $this->isRef($t->name) ? $this->boxLoad($this->boxAt($t->name), self::kind($t->type)) : $this->locals[$t->name];
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$v], 0, true, '', 'ne'));
                if (self::kind($t->type) === 's') {
                    $h2 = $this->f->newVreg();
                    $this->emit(new LirOp('cset', $h2, [$v, $this->nullStr()], 0, false, '', 'ne'));
                    $h = $this->alu('and', $h, $h2);
                }
                if ($this->isRef($t->name) && isset($this->unboundFlag[$t->name])) {
                    // an unset static / global binding (its fresh box holds the empty string, not null)
                    $h3 = $this->f->newVreg();
                    $this->emit(new LirOp('cset', $h3, [$this->unboundFlag[$t->name]], 0, true, '', 'eq'));
                    $h = $this->alu('and', $h, $h3);
                }
            } elseif ($t instanceof LoadLocal && !$this->isRef($t->name) && isset($this->locals[$t->name]) && self::kind($t->type) === 'a'
                && ($this->localKind[$t->name] ?? '') === 'a' && !$this->unsetsLocal($t->name) && $this->literalArrayLocal($t->name)) {
                // an array local every store of which is a literal (compact()'s isset over `$pieces = [...]`): set. One
                // a call fills may be a null the front end typed as its array (native `[]` is the null buffer): refused
                $h = $this->kInt(1);
            } elseif ($t instanceof LoadLocal && ($this->isRef($t->name) || isset($this->locals[$t->name])) && self::enumOf($t->type) === null
                && \in_array(self::kind($t->type), ['i', 'f'], true) && ($this->localKind[$t->name] ?? '') === self::kind($t->type)) {
                // a raw int / float / bool local holds a value (0 and false are set) unless the function unsets it (`unset`
                // zeroes the slot / binds a fresh zero box) or it is a static declared null: then the word is the test
                // (EmitLlvm's rule)
                if ($this->isRef($t->name) && ($this->nullStatic($t->name) || isset($this->unboundFlag[$t->name]))) {
                    // a static declared null: its zero word; an unset binding: the flag
                    $h = $this->kInt(1);
                    if ($this->nullStatic($t->name)) {
                        $h = $this->f->newVreg();
                        $w = $this->boxLoad($this->boxAt($t->name), $this->localKind[$t->name]);
                        if ($this->localKind[$t->name] === 'f') {
                            $fv = $w;
                            $w = $this->f->newVreg();
                            $this->emit(new LirOp('fbits', $w, [$fv]));
                        }
                        $this->emit(new LirOp('cset', $h, [$w], 0, true, '', 'ne'));
                    }
                    if (isset($this->unboundFlag[$t->name])) {
                        $b2 = $this->f->newVreg();
                        $this->emit(new LirOp('cset', $b2, [$this->unboundFlag[$t->name]], 0, true, '', 'eq'));
                        $h = $this->alu('and', $h, $b2);
                    }
                } elseif ($this->isRef($t->name)) {
                    $h = $this->kInt(1);
                } elseif ($this->unsetsLocal($t->name)) {
                    $w = $this->locals[$t->name];
                    if (self::kind($t->type) === 'f') {
                        $w = $this->f->newVreg();
                        $this->emit(new LirOp('fbits', $w, [$this->locals[$t->name]]));
                    }
                    $h = $this->f->newVreg();
                    $this->emit(new LirOp('cset', $h, [$w], 0, true, '', 'ne'));
                } else {
                    $h = $this->kInt(1);
                }
            } elseif ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'c' && $this->anyClassIs('ArrayAccess')) {
                $h = $this->cellOffsetExists($t);
            } elseif ($t instanceof ArrayAccess_ && $t->type->kind === Type::KIND_NULL && self::pureIndex($t->index) && self::pureRecv($t->array)) {
                // an element the front end proved null (`["x" => null]`): never set
                $h = $this->kInt(0);
            } elseif ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 's' && !$this->freshStr($t->array)
                && ($t->index->type->kind === Type::KIND_INT || isset($this->callees['__mir_str_offset_isset_key']))) {
                // (a key of another type: php's isset key, PHP_INT_MIN when no string has it)
                $h = $this->strOffsetSet($this->strKeyed($t, 'isset') ?? $t);
            } elseif ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 's' && $t->array instanceof ArrayAccess_
                && self::kind($t->array->array->type) === 's' && self::pureRecv($t->array->array) && self::pureIndex($t->array->index)
                && self::pureIndex($t->index)) {
                $h = $this->nestedStrOffsetSet($t);
            } elseif ($t instanceof ArrayAccess_ && ($t->type->kind === Type::KIND_CELL || self::kind($t->array->type) === 'c')) {
                // (a cell base too, `isset($t[1])` of a `null|array` local whose element the front end typed: the cell probe)
                $h = $this->cellElemSet($t);
            } elseif ($t instanceof ArrayAccess_) {
                $h = $this->arrayHas($t);
            } elseif ($t instanceof \Compile\Mir\PropertyAccess_) {
                $h = $this->propIsset($t);
            } elseif ($t instanceof \Compile\Mir\DynProp_) {
                $h = $this->dynPropIsset($t);
            } elseif ($t instanceof \Compile\Mir\StaticProp_ && self::kind($t->type) === 'c') {
                // a cell static / `$GLOBALS['x']`: set unless it holds null
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$this->expr($t), $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
            } elseif ($t instanceof \Compile\Mir\StaticProp_ && self::kind($t->type) === 'a' && !\str_starts_with($t->global, '@g_')) {
                // an array static (`isset(self::$roots)` before a lazy init): set unless its buffer is the null one.
                // ponytail: native's `[]` is the null buffer too, so an initialized empty array reads unset (#846's ceiling,
                // as a `?array` static's null); a lazy init then runs again
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$this->ldw($this->staticSlot($t->global, 'a'), 0), $this->kInt(0)], 0, false, '', 'ne'));
            } elseif ($t instanceof \Compile\Mir\StaticProp_ && self::kind($t->type) === 'o' && self::enumOf($t->type) === null) {
                // an object static (`isset(self::$reader)` before a lazy init): set unless null
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$this->expr($t), $this->kInt(0)], 0, false, '', 'ne'));
            } elseif ($t instanceof LoadLocal && $t->type->kind === Type::KIND_UNKNOWN && !$this->isRef($t->name) && isset($this->locals[$t->name])
                && \in_array($this->localKind[$t->name] ?? '', ['c', 'o'], true)) {
                // a local the front end left untyped (`isset($e)` of a catch variable): set unless its word is null
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$this->locals[$t->name], $this->kInt($this->localKind[$t->name] === 'c' ? MemoryAbi::CELL_NULL : 0)], 0, false, '', 'ne'));
            } elseif ($t instanceof \Compile\Mir\Call && self::kind($t->type) === 'c') {
                // a desugared read the front end hands isset as a call (`isset($GLOBALS[$k])`: `__mc_globals`): set unless null
                $c = $this->expr($t);
                $h = $this->f->newVreg();
                $this->emit(new LirOp('cset', $h, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
                if ($this->cellOwned($t)) {
                    $this->cellDrop($c);
                }
            } else {
                $this->rejectNode($t);
            }
            $this->quietProp = $q0;
            $this->quietInit = $qi0;
            if ($pe !== null) {
                $pe[1]->object = $pe[2];
                $hv = $this->f->newVreg();
                $this->emit(new LirOp('mov', $hv, [$h]));
                $m = $this->f->newBlock();
                $this->br($m);
                $this->start($pe[0]);
                $this->emit(new LirOp('const', $hv, [], 0));
                $this->start($m);
                $h = $hv;
            }
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $join->id, $next->id));
            $this->start($next);
        }
        $this->emit(new LirOp('const', $d, [], 1));
        $this->start($join);
        return $d;
    }

    /**
     * `$c ?? d` over a cell left the front end types int / float / string / array (its arms agree): the coalesce as an
     * owned cell, converted (an array with typed elements to a converted copy).
     */
    /** `$o->p` over an undeclared name the class answers through __isset: `??` asks it before reading. */
    private function asksIsset(Node $l): bool
    {
        return $l instanceof \Compile\Mir\PropertyAccess_ && self::kind($l->object->type) === 'o' && self::pureRecv($l->object) && !$this->openProp($l->object, $l->property)
            && $this->magicFn($l->object->type, $l->property, '__isset') !== '';
    }
    private function coalesceViaCell(NullCoalesce_ $n, string $fk): int
    {
        $t = $n->type;
        // a string / array result the consumer borrows (the plan did not own the conditional): the site holds it
        $hold = ($fk === 's' || $fk === 'a') && !$this->own->condOwnedTemp($n);
        if ($fk === 'a' && !self::cellElems($t) && !self::typedElems($t)) {
            $this->rejectNode($n);
        }
        $c = $this->cellCoalesce($n, true);
        $pre = '?? result must be of type ' . $t->toString() . ', ';
        if ($fk === 'a') {
            $p = $this->unboxPtr(Type::vec(Type::cell()), $c, $pre, ' given');
            if (self::cellElems($t)) {
                // the cell's count moves to the result
                if ($hold) {
                    $this->holdFrameResult($c);
                }
                return $p;
            }
            $this->raiseUsed['TypeError'] = true;
            $v = $this->typedConv($p, $t, $this->lit($pre), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            $this->cellDrop($c);
            if ($hold) {
                $this->holdFrameResult($this->boxPayload($v, MemoryAbi::CELL_TAG_ARRAY));
            }
            return $v;
        }
        $v = $this->unboxTo($t, $c, $pre, ' given');
        $this->cellDrop($c);
        if ($hold) {
            $this->holdFrameResult($this->boxPayload($v, MemoryAbi::CELL_TAG_PTR));
        }
        return $v;
    }

    /** An index evaluating it twice (or not at all) cannot be told: a literal or a local. */
    private static function pureIndex(Node $i): bool
    {
        return $i instanceof IntConst || $i instanceof StringConst || $i instanceof LoadLocal;
    }

    /** A key evaluated twice to the same value: a constant, a local, `+ - *` over those. */
    private static function pureArith(Node $i): bool
    {
        if ($i instanceof \Compile\Mir\Add || $i instanceof \Compile\Mir\Sub || $i instanceof \Compile\Mir\Mul) {
            return self::pureArith($i->left) && self::pureArith($i->right);
        }
        return self::pureIndex($i);
    }

    /** A receiver chain of locals and property reads (no call, no side effect). */
    private static function pureRecv(Node $o): bool
    {
        while ($o instanceof \Compile\Mir\PropertyAccess_) {
            $o = $o->object;
        }
        return $o instanceof LoadLocal;
    }

    /**
     * Is local `$name` assigned by a top-level statement of the function before the one holding `$at`, and never
     * unset? Then a read at `$at` is defined (an int local php could see undefined reads 0 natively).
     */
    private function definedBefore(string $name, Node $at): bool
    {
        if (self::unsets($this->fd->body, $name)) {
            return false;
        }
        foreach ($this->fd->params as $p) {
            if ($p->name === $name) {
                return true;
            }
        }
        foreach ($this->fd->body->stmts as $st) {
            if (self::holds($st, $at)) {
                return false;
            }
            if ($st instanceof StoreLocal && $st->name === $name) {
                return true;
            }
        }
        return false;
    }

    private static function holds(Node $n, Node $at): bool
    {
        if ($n === $at) {
            return true;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null && self::holds($c, $at)) {
                return true;
            }
        }
        return false;
    }

    private static function unsets(Node $n, string $name): bool
    {
        if ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof LoadLocal && $t->name === $name) {
                    return true;
                }
            }
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null && self::unsets($c, $name)) {
                return true;
            }
        }
        return false;
    }

    /** `$a[$k] ?? $default` over a scalar element: one probe, the element when present, else the default. */
    private function coalesce(NullCoalesce_ $n): int
    {
        $l = $n->left;
        if ($l instanceof ArrayAccess_ && self::kind($l->array->type) === 'o' && self::enumOf($l->array->type) === null
            && (!self::pureRecv($l->array) || !self::pureIndex($l->index)) && $this->ct->isA(\ltrim((string)($l->array->type->class ?? ''), '\\'), 'ArrayAccess')
            && \in_array(self::kind($l->index->type), ['i', 's', 'c'], true)) {
            // `f()[g()] ?? d` on an ArrayAccess object: the receiver and the key evaluated once (php), into synthetic
            // locals the probe below reads twice (offsetExists, offsetGet)
            $mark = \count($this->tmpV);
            /** @var array<int, string> $own vreg → kind released after */
            $own = [];
            $nl = clone $l;
            if (!self::pureRecv($l->array)) {
                $o = $this->expr($l->array);
                if ($this->freshObj($l->array)) {
                    $this->pushTmp($o, 'o');
                    $own[$o] = 'o';
                }
                $tn = '__aar' . (string)$this->kfN++;
                $this->localKind[$tn] = 'o';
                $this->locals[$tn] = $o;
                $nl->array = new LoadLocal($tn, $l->array->type);
            }
            if (!self::pureIndex($l->index)) {
                $ik = self::kind($l->index->type);
                $kv = $ik === 'c' ? $this->cellOf($l->index) : $this->expr($l->index);
                if ($ik === 'c' ? $this->cellOwned($l->index) : ($ik === 's' && $this->freshStr($l->index))) {
                    $this->pushTmp($kv, $ik);
                    $own[$kv] = $ik;
                }
                $tn = '__aak' . (string)$this->kfN++;
                $this->localKind[$tn] = $ik;
                $this->locals[$tn] = $kv;
                $nl->index = new LoadLocal($tn, $l->index->type);
            }
            $nc = clone $n;
            $nc->left = $nl;
            $r = $this->coalesce($nc);
            $this->truncTmp($mark);
            foreach ($own as $v => $k) {
                $this->releaseKind($k, $v);
            }
            return $r;
        }
        if ($l instanceof ArrayAccess_ && self::kind($l->array->type) === 'o' && self::enumOf($l->array->type) === null
            && self::pureRecv($l->array) && self::pureIndex($l->index) && $this->ct->isA(\ltrim((string)($l->array->type->class ?? ''), '\\'), 'ArrayAccess')) {
            // `$o[$k] ?? d` on an ArrayAccess object: php's offsetExists, then offsetGet; a null value is not set. The
            // probe's owned cell (null when absent) is the left of a cell `??`
            $c = $this->cellMark($this->f->newVreg());
            $this->emit(new LirOp('const', $c, [], MemoryAbi::CELL_NULL));
            $yes = $this->f->newBlock();
            $done = $this->f->newBlock();
            $h = $this->offsetCall($l->array, 'offsetExists', $l->index, null, Type::bool_());
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $yes->id, $done->id));
            $this->start($yes);
            $this->emit(new LirOp('mov', $c, [$this->offsetCall($l->array, 'offsetGet', $l->index, null, Type::cell())]));
            $this->start($done);
            $mark = \count($this->tmpV);
            $this->pushTmp($c, 'c');
            $tmp = '__aac' . (string)$this->kfN++;
            $this->localKind[$tmp] = 'c';
            $this->locals[$tmp] = $c;
            $nc = clone $n;
            $nc->left = new LoadLocal($tmp, Type::cell());
            $r = $this->coalesce($nc);
            $this->truncTmp($mark);
            if (self::kind($n->type) === 'c' && !$this->own->condOwnedTemp($n)) {
                // a borrowed result may be the probe's value: held to the end of the statement
                $this->holdCellResult($c);
            } else {
                $this->cellDrop($c);
            }
            return $r;
        }
        if ($l instanceof \Compile\Mir\PropertyAccess_ && self::kind($l->type) === '' && $l->type->kind === Type::KIND_UNKNOWN && self::kind($l->object->type) === 'c') {
            // a property of a mixed receiver the front end left untyped: read as a cell
            $pa = new \Compile\Mir\PropertyAccess_($l->object, $l->property, Type::cell());
            $pa->line = $l->line;
            $nc = clone $n;
            $nc->left = $pa;
            return $this->coalesce($nc);
        }
        if ($l instanceof LoadLocal && self::kind($l->type) === '' && ($this->localKind[$l->name] ?? '') === 'c' && !$this->isRef($l->name)) {
            // an untyped read of a cell local (an arrow fn's own `$u ?? 'unset'` before its store): the cell
            $nc = clone $n;
            $nc->left = new LoadLocal($l->name, Type::cell());
            return $this->coalesce($nc);
        }
        if ($l instanceof LoadLocal && self::kind($l->type) === '' && ($this->localKind[$l->name] ?? '') === 's' && !$this->isRef($l->name)) {
            // an untyped read of a string local before its first store (`$enumClass ??= $value::class` in a loop): the
            // string slot, its null the null pointer
            $nc = clone $n;
            $nc->left = new LoadLocal($l->name, Type::string_());
            return $this->coalesce($nc);
        }
        if ($l instanceof LoadLocal && self::kind($l->type) === '' && self::kind($n->type) === 'o' && ($this->localKind[$l->name] ?? '') === 'o' && !$this->isRef($l->name)) {
            // an untyped read of an object local before its first store (`$r ??= f()` in a loop): the object slot, its null the zero word
            $nc = clone $n;
            $nc->left = new LoadLocal($l->name, $n->type);
            return $this->coalesce($nc);
        }
        $fk = self::kind($n->type);
        if ($fk === 'c') {
            return $this->cellCoalesce($n);
        }
        if ($fk !== 'c' && $fk !== '' && $this->asksIsset($l)) {
            return $this->coalesceViaCell($n, $fk);
        }
        if ($fk === 'a' && $l instanceof \Compile\Mir\StaticProp_ && self::kind($l->type) === 'a' && !\str_starts_with($l->global, '@g_')) {
            // `self::$formatters ??= init()` over an array static with no default (a lazy init, symfony ProgressIndicator):
            // set unless its buffer is the null one, as isset() reads it (ponytail: an initialized `[]` reads unset too)
            $d = $this->f->newVreg();
            $fl = $this->own->condOwnedTemp($n) ? $this->own->condFlavor($n->type) : '';
            $set = $this->f->newBlock();
            $unset = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->ldw($this->staticSlot($l->global, 'a'), 0)], 0, true, '', 'eq', $unset->id, $set->id));
            $this->start($set);
            $this->ternArm($l, 'a', $fl, $d);
            $this->br($join);
            $this->start($unset);
            $this->ternArm($n->right, 'a', $fl, $d);
            $this->br($join);
            $this->start($join);
            return $d;
        }
        if ($fk === 'a' && self::kind($l->type) === 'a' && $n->right instanceof \Compile\Mir\ArrayLit && $n->right->elements === []
            && !($l instanceof ArrayAccess_) && !($l instanceof \Compile\Mir\PropertyAccess_)) {
            // `$a ?? []` over an array value: natively a null array is the empty buffer, so the left is the answer
            $d = $this->f->newVreg();
            $this->ternArm($l, 'a', $this->own->condOwnedTemp($n) ? $this->own->condFlavor($n->type) : '', $d);
            return $d;
        }
        if ($fk !== '' && $l->type->kind === Type::KIND_NULL && ($l instanceof LoadLocal
            || ($l instanceof ArrayAccess_ && $l->array instanceof LoadLocal && self::pureIndex($l->index)))) {
            // a left the front end proved null (`$x = null; … $x ?? d`, an element of a null-typed array): the default
            $d = $fk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $this->ternArm($n->right, $fk, $this->own->condOwnedTemp($n) ? $this->own->condFlavor($n->type) : '', $d);
            return $d;
        }
        if ($fk === 's' && $l instanceof ArrayAccess_ && self::kind($l->array->type) === 's' && $this->freshStr($l->array) && (self::kind($n->right->type) === 's' || self::isNull($n->right))) {
            // `sb()[si()] ?? d`: the fresh base held in a temp (evaluated once, before the key), released after
            $mark = \count($this->tmpV);
            $sv = $this->expr($l->array);
            $this->pushTmp($sv, 's');
            $tmp = "\0sbase" . (string)$this->kfN++;
            $this->locals[$tmp] = $sv;
            $this->localKind[$tmp] = 's';
            $n->left = new ArrayAccess_(new LoadLocal($tmp, Type::string_()), $l->index, $l->type);
            $r = $this->coalesce($n);
            $n->left = $l;
            $this->truncTmp($mark);
            $this->release($sv);
            return $r;
        }
        if ($fk === 's' && $l instanceof ArrayAccess_ && self::kind($l->array->type) === 's' && ($l->index->type->kind !== Type::KIND_INT || !self::pureArith($l->index))
            && !$this->freshStr($l->array) && self::pureRecv($l->array) && (self::kind($n->right->type) === 's' || self::isNull($n->right))) {
            // an offset of another type (a cell `$i = $s->col - 1`, a string): php's `??` key, then the typed probe below
            $l = $this->strKeyed($l, 'coalesce') ?? $l;
        }
        if ($fk === 's' && $l instanceof ArrayAccess_ && self::kind($l->array->type) === 's' && $l->index->type->kind === Type::KIND_INT
            && !$this->freshStr($l->array) && self::pureArith($l->index) && (self::kind($n->right->type) === 's' || self::isNull($n->right))) {
            // `$s[$i] ?? d`: the byte (an immortal one-byte string) when the offset is inside the string, else the default
            $fl = $this->own->condOwnedTemp($n) ? $this->own->condFlavor($n->type) : '';
            $d = $this->f->newVreg();
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            $h = $this->strOffsetSet($l);
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $yes->id, $no->id));
            $this->start($yes);
            $this->emit(new LirOp('mov', $d, [$this->call(StdRuntime::STR_AT, [$this->expr($l->array), $this->expr($l->index)], 's')]));
            $this->br($join);
            $this->start($no);
            $this->ternArm($n->right, 's', $fl, $d);
            $this->start($join);
            return $d;
        }
        if (($fk === 'i' || $fk === 'f') && self::kind($l->type) === $fk && $l->type->kind !== Type::KIND_NULL
            && ($l instanceof IntConst || $l instanceof \Compile\Mir\FloatConst || $l instanceof \Compile\Mir\BoolConst || $l instanceof Call
            || $l instanceof \Compile\Mir\MethodCall_ || $l instanceof \Compile\Mir\StaticCall_
            || \in_array($l->kind, [Node::KIND_TERNARY, Node::KIND_NOT, Node::KIND_CMP], true)
            || ($l instanceof LoadLocal && !$this->isRef($l->name) && $this->definedBefore($l->name, $n))
            || ($fk === 'i' && $l instanceof LoadLocal && !$this->isRef($l->name) && !self::unsets($this->fd->body, $l->name)
                && (($n->right instanceof \Compile\Mir\BoolConst && !$n->right->value) || ($n->right instanceof IntConst && $n->right->value === 0))))) {
            // an int / float / bool value is never null (a nullable one is a cell): the left itself
            // (`$d && $d['k'] ?? null`: `??` binds below `&&`, its left a bool)
            // (an int / bool local maybe never stored, `$failed ?? false` after a `catch` that sets it: its slot reads 0
            // natively, which is the default)
            return $fk === 'f' ? $this->asF($l) : $this->expr($l);
        }
        if ((\in_array($fk, ['i', 'f', 's'], true) || (\in_array($fk, ['a', 'o'], true) && $l instanceof \Compile\Mir\PropertyAccess_ && $this->polyProp($l->object->type, $l->property, '__get'))
            || ($fk === 'a' && self::kind($n->right->type) === 'a'))
            && $l instanceof \Compile\Mir\PropertyAccess_ && self::kind($l->type) === $fk
            && $l->type->kind === $n->type->kind && self::kind($l->object->type) === 'o' && (self::pureRecv($l->object)
            || ($l->object instanceof ArrayAccess_ && self::pureRecv($l->object->array) && self::pureArith($l->object->index)))) {
            // (`$a[$k]->p ?? d`: the isset probes the element, the read takes it again: a pure key reads it twice)
            // (an array / object property only some subclasses declare too: the class decides isset, then the read)
            // `$o->p ?? d` over a typed property: php's isset (uninitialized, null, a null receiver), then the read
            $own = $this->own->condOwnedTemp($n);
            $fl = $own ? $this->own->condFlavor($n->type) : '';
            $d = $fk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            // (a receiver chain `$a->next->v`: a null link reads as null, so isset is false)
            $quiet = $this->quietProp;
            $this->quietProp = true;
            $h = $this->propIsset($l);
            $this->quietProp = $quiet;
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $yes->id, $no->id));
            $this->start($yes);
            $this->ternArm($l, $fk, $fl, $d);
            $this->br($join);
            $this->start($no);
            $this->ternArm($n->right, $fk, $fl, $d);
            $this->start($join);
            return $d;
        }
        if ((self::kind($l->type) === 'c' || ($l instanceof ArrayAccess_ && self::kind($l->array->type) === 'c')) && \in_array($fk, ['i', 'f', 's', 'a'], true)) {
            // (a typed element of a cell base, `$refs[$i] ?? false` over a null-or-array local: the cell probe, then the class)
            return $this->coalesceViaCell($n, $fk);
        }
        if ($fk === 's' && !($l instanceof ArrayAccess_) && self::kind($l->type) === 's' && (self::kind($n->right->type) === 's' || self::isNull($n->right) || $n->right instanceof \Compile\Mir\Throw_)) {
            return $this->coalesceStrValue($n);
        }
        $str = $fk === 's' && self::kind($l->type) === 's' && $this->own->condOwnedTemp($n);
        if (!$str && $l instanceof ArrayAccess_ && $fk === 's' && self::kind($l->type) === 's' && self::kind($n->right->type) === 's') {
            return $this->coalesceStr($n, $l);
        }
        if (($fk === 'o' && self::kind($l->type) === 'o' && self::enumOf($l->type) === null || $fk === 'a' && self::kind($l->type) === 'a' && !self::isNull($n->right))
            && $l instanceof ArrayAccess_ && self::kind($l->array->type) === 'a' && !$this->freshArr($l->array)) {
            return $this->coalesceObj($n, $l);
        }
        if ($fk === 'o' && ($l instanceof \Compile\Mir\PropertyAccess_ || $l instanceof \Compile\Mir\LoadLocal || $l instanceof StoreLocal || $l instanceof \Compile\Mir\StaticProp_) && self::kind($l->type) === 'o'
            && self::enumOf($l->type) === null && self::enumOf($n->right->type) === null && !$this->own->condOwnedTemp($n)
            && (!$this->armIsFresh($n->right, 'obj') || $l instanceof LoadLocal) && ($l instanceof \Compile\Mir\StaticProp_ || $l instanceof \Compile\Mir\PropertyAccess_ || ($l instanceof LoadLocal && !$this->isRef($l->name)))) {
            // `self::$m ??= new C()` borrowed: the slot's object when set, else the default the store left in the slot
            $d = $this->f->newVreg();
            $hit = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            // (an uninitialized typed object slot holds its zero word: not set, no Error)
            $this->quietInit = true;
            $w = $this->expr($l);
            $this->quietInit = false;
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'ne', $hit->id, $no->id));
            $this->start($hit);
            $this->emit(new LirOp('mov', $d, [$w]));
            $this->br($join);
            $this->start($no);
            // (a fresh default of a borrowed `$param ?? ($this->p ?? $this)`: held by the site, as a borrowed ternary's arm)
            $this->ternArm($n->right, 'o', $this->armIsFresh($n->right, 'obj') ? 'obj' : '', $d, null, true);
            $this->start($join);
            return $d;
        }
        if ($fk === 'o' && ($l instanceof \Compile\Mir\PropertyAccess_ || $l instanceof \Compile\Mir\LoadLocal || $l instanceof StoreLocal || $l instanceof \Compile\Mir\StaticProp_) && self::kind($l->type) === 'o'
            && self::enumOf($l->type) === null && self::enumOf($n->right->type) === null && $this->own->condOwnedTemp($n)) {
            // `$this->p ?? new C()` over a nullable object (a temp the front end spilled, `$t = f() ?? g()`: the local's): the
            // (borrowed) object when set, else the default; owned either way
            $d = $this->f->newVreg();
            $hit = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            // (an uninitialized typed object slot holds its zero word: not set, no Error)
            $this->quietInit = true;
            $w = $this->expr($l);
            $this->quietInit = false;
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'ne', $hit->id, $no->id));
            $this->start($hit);
            $this->call(ObjectRuntime::RETAIN, [$w], '');
            $this->emit(new LirOp('mov', $d, [$w]));
            $this->br($join);
            $this->start($no);
            $this->ternArm($n->right, 'o', 'obj', $d);
            $this->start($join);
            return $d;
        }
        if (($fk === 'a' || $fk === 'o') && $l instanceof LoadLocal && self::kind($l->type) === $fk
            && (($this->isRef($l->name) && $this->nullStatic($l->name)) || ($fk === 'o' && !$this->isRef($l->name)))
            && self::enumOf($l->type) === null && self::enumOf($n->right->type) === null) {
            // an object local (`$r ??= f()` before its first store in a loop: its slot holds the zero word, null) or
            // `static $c = null; … $c ??= f()`: a static declared null holds the zero word until stored ({@see nullStatic}, isset's
            // rule): the static's value when set, else the default; owned on both arms when the front end says so
            $own = $this->own->condOwnedTemp($n);
            $fl = $own ? ($fk === 'o' ? 'obj' : $this->own->condFlavor($n->type)) : '';
            $d = $this->f->newVreg();
            $hit = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            // (an uninitialized typed object slot holds its zero word: not set, no Error)
            $this->quietInit = true;
            $w = $this->expr($l);
            $this->quietInit = false;
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'ne', $hit->id, $no->id));
            $this->start($hit);
            if ($own) {
                $this->call($fk === 'o' ? ObjectRuntime::RETAIN : ArrayRuntime::RETAIN, [$w], '');
            }
            $this->emit(new LirOp('mov', $d, [$w]));
            $this->br($join);
            $this->start($no);
            $this->ternArm($n->right, $fk, $fl, $d);
            $this->start($join);
            return $d;
        }
        if (!($l instanceof ArrayAccess_) || ($fk !== 'i' && $fk !== 'f' && !$str)) {
            $this->rejectNode($n);
        }
        $d = $fk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        // `self::MAP[$k] ?? d`: a fresh array temp is held through both arms, released at the join
        $fresh = $this->freshArr($l->array);
        $mark = \count($this->tmpV);
        if ($fresh) {
            $a = $this->expr($l->array);
            $this->pushTmp($a, 'a');
        } else {
            $a = $this->arrBase($l->array);
        }
        $kk = $this->keyKind($l->index);
        $key = $this->expr($l->index);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->freshKey($l->index, $kk, $key);
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($yes);
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$p], 0));
        $w = $this->typedElemWord($l, $a, $w, $no);
        if ($str) {
            // a string `??` hands out +1 from either arm (CondOwn): the element read is a borrow
            $this->call(Runtime::RETAIN, [$w], '');
            $this->emit(new LirOp('mov', $d, [$w]));
            $this->br($join);
            $this->start($no);
            $this->ternArm($n->right, 's', $this->own->condFlavor($n->type), $d);
            $this->start($join);
            if ($fresh) {
                $this->truncTmp($mark);
                $this->releaseKind('a', $a);
            }
            return $d;
        }
        $v = $this->fromWord($l->type, $w);
        $this->emit(new LirOp('mov', $d, [$fk === 'f' && self::kind($l->type) !== 'f' ? $this->toF($v) : $v]));
        $this->br($join);
        $this->start($no);
        $this->emit(new LirOp('mov', $d, [$fk === 'f' ? $this->asF($n->right) : $this->expr($n->right)]));
        $this->start($join);
        if ($fresh) {
            $this->truncTmp($mark);
            $this->releaseKind('a', $a);
        }
        return $d;
    }

    /**
     * `$a[$k] ?? $default` over an object / array element (a pointer word, null 0): one probe; a present non-null element, else the default. Owned on
     * both arms when the front end says so ({@see \Compile\Mir\Ownership::condOwnedTemp}: the element read retained),
     * else both borrow (the default must then be null).
     */
    private function coalesceObj(NullCoalesce_ $n, ArrayAccess_ $l, bool $asCell = false): int
    {
        $own = $this->own->condOwnedTemp($n);
        // a borrowed result: the default must hand out no count of its own (null, or a value a store left in its container)
        $borrowedR = !$own && $n->right->type->kind !== Type::KIND_NULL;
        if ($borrowedR && $asCell) {
            $this->rejectNode($n);
        }
        $d = $asCell ? $this->cellMark($this->f->newVreg()) : $this->f->newVreg();
        $yes = $this->f->newBlock();
        $hit = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        // (an uninitialized typed array property holds the empty buffer: `$this->r[$k] ??= v` reads it as not set, no Error)
        $this->quietInit = true;
        $a = $this->arrBase($l->array);
        $this->quietInit = false;
        $kk = $this->keyKind($l->index);
        $key = $this->expr($l->index);
        $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
        $this->freshKey($l->index, $kk, $key);
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($yes);
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$p], 0));
        $w = $this->typedElemWord($l, $a, $w, $no);
        $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'ne', $hit->id, $no->id));
        $this->start($hit);
        $arr = self::kind($n->type) === 'a';
        if ($own) {
            $this->call($arr ? ArrayRuntime::RETAIN : ObjectRuntime::RETAIN, [$w], '');
        }
        $this->emit(new LirOp('mov', $d, [$asCell ? $this->boxPayload($w, MemoryAbi::CELL_TAG_ARRAY) : $w]));
        $this->br($join);
        $this->start($no);
        if ($asCell) {
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        } elseif ($own && !($arr && self::isNull($n->right))) {
            $this->ternArm($n->right, $arr ? 'a' : 'o', $arr ? $this->own->condFlavor($n->type) : 'obj', $d);
        } elseif ($borrowedR) {
            $this->ternArm($n->right, $arr ? 'a' : 'o', '', $d, null, true);
        } else {
            $this->emit(new LirOp('mov', $d, [$this->kInt(0)]));
        }
        $this->start($join);
        return $d;
    }
    private function toF(int $v): int
    {
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('i2f', $d, [$v]));
        return $d;
    }

    // ── writes ────────────────────────────────────────────────────────

    /**
     * The buffer of `$base` made unique for a write and stored back: a local is COW'd in
     * place; a nested level is separated top-down (`emitSeparatedArray`) — an absent level
     * stays NULL, the store below mints it and {@see writeBack} links it in.
     */
    private function separated(Node $base): int
    {
        if ($base instanceof LoadLocal) {
            if ($this->isRef($base->name) && ($this->localKind[$base->name] ?? '') === 'c' && self::kind($base->type) === 'a' && self::typedElems($base->type)) {
                $this->refTypedArr($base->name, $base->type);
            }
            $l = $this->arrBase($base);
            $this->cowInline($l);
            if ($this->isRef($base->name)) {
                $this->refPutArr($base->name, $l);
            }
            return $l;
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_) {
            return $this->separatedProp($base);
        }
        if ($base instanceof \Compile\Mir\StaticProp_ && $this->staticKind($base->type, $base->global) === 'a') {
            // `C::$a[k] = v`: COW the slot's buffer when shared and store it back; NULL stays NULL
            $sa = $this->staticSlot($base->global, 'a');
            $cur = $this->ldw($sa, 0);
            $do = $this->f->newBlock();
            $end = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$cur], 0, true, '', 'eq', $end->id, $do->id));
            $this->start($do);
            $this->emit(new LirOp('call', $cur, [$cur], 0, false, ArrayRuntime::COW));
            $this->emit(new LirOp('st', -1, [$cur, $sa], 0));
            $this->start($end);
            return $cur;
        }
        if (!($base instanceof ArrayAccess_) || self::kind($base->type) !== 'a') {
            $this->rejectNode($base);
        }
        $this->pureKey($base->index);
        $pa = $this->separated($base->array);
        $kk = $this->keyKind($base->index);
        $cur = $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$pa, $this->expr($base->index)], 'i');
        if (self::elemKind($base->array->type) === 'c') {
            // an array the front end narrowed out of a cell element (`$n['x']` of `array<string, cell>`): the cell's
            // array (a REF element's, through its box), boxed again by writeBack
            $cur = $this->aluK('andi', $this->cellElemRead($cur), MemoryAbi::CELL_PAYLOAD_MASK);
        }
        $do = $this->f->newBlock();
        $end = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$cur], 0, true, '', 'eq', $end->id, $do->id));
        $this->start($do);
        $this->emit(new LirOp('call', $cur, [$cur], 0, false, ArrayRuntime::COW));
        $this->writeBack($base, $cur);
        $this->start($end);
        return $cur;
    }

    /**
     * Before a write through cell reference `$name` typed `$t`: a cell-element buffer in its box (the property was written as a
     * cell) gives way to its converted copy, the box's own. A read holds such a copy for the statement only.
     */
    private function refTypedArr(string $name, Type $t): void
    {
        $c = $this->refLoad($name);
        $arr = $this->f->newBlock();
        $some = $this->f->newBlock();
        $conv = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $arr->id, $done->id));
        $this->start($arr);
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $done->id, $some->id));
        $this->start($some);
        $h = $this->aluK('andi', $this->ldw($p, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $conv->id, $done->id));
        $this->start($conv);
        $this->raiseUsed['TypeError'] = true;
        $a = $this->typedConv($p, $t, $this->convPre($t), $this->lit(' given'));
        $this->checkExc($this->stmtLive);
        $this->refPutArr($name, $a);
        $this->arrRelease($p);
        $this->br($done);
        $this->start($done);
    }

    /** Put the (possibly moved) buffer `$a` back where `$base` names it — a raw slot set, no count moves. */
    private function writeBack(Node $base, int $a): void
    {
        if ($base instanceof LoadLocal && $this->isRef($base->name)) {
            $this->refPutArr($base->name, $a);
            return;
        }
        if ($base instanceof LoadLocal) {
            // a cell local the front end narrowed to an array at this write keeps its tag
            $this->emit(new LirOp('mov', $this->locals[$base->name], [($this->localKind[$base->name] ?? '') === 'c'
                ? $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY) : $a]));
            return;
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_) {
            $this->propWriteBack($base, $a);
            return;
        }
        if ($base instanceof \Compile\Mir\StaticProp_ && $this->staticKind($base->type, $base->global) === 'a') {
            $this->emit(new LirOp('st', -1, [$a, $this->staticSlot($base->global, 'a')], 0));
            return;
        }
        if ($base instanceof \Compile\Mir\StaticProp_ && $this->staticKind($base->type, $base->global) === 'c' && !isset($this->globalBinding[$base->global])) {
            // an untyped static's array (separated: `end(static::$stack)`) boxed back into its cell slot
            $av = $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY);
            $this->boxStore($this->staticSlot($base->global, 'c'), $av, 'c');
            return;
        }
        if (!($base instanceof ArrayAccess_)) {
            $this->rejectNode($base);
        }
        $parent = $this->arrBase($base->array);
        $kk = $this->keyKind($base->index);
        $cellParent = self::elemKind($base->array->type) === 'c';
        if ($cellParent) {
            // a `vec[cell]` the runtime filled with raw words (`preg_match_all`'s out array is ARR-hinted): its words
            // boxed in place before a boxed one joins them under the CELL hint (the parent is separated: ours)
            $this->call(StdRuntime::CELLIFY, [$parent], '');
        }
        if ($cellParent && Program::$refCells) {
            // a REF element keeps its slot: the array goes into its box (the parent buffer unchanged)
            $old = $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$parent, $this->expr($base->index)], 'i');
            $ref = $this->f->newBlock();
            $plain = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->refTest($old, $ref, $plain);
            $this->start($ref);
            $held = \count($this->tmpV);
            $this->pushTmp($a, 'a');
            $this->trefInit($this->refBoxOf($old));
            $this->truncTmp($held);
            $av = $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY);
            $this->boxStore($this->refBoxOf($old), $av, 'c');
            $this->br($join);
            $this->start($plain);
            $np = $this->call($this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C), [$parent, $this->expr($base->index),
                $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY)], 'i');
            $this->stamp($np, MemoryAbi::ARRAY_ELEM_HINT_CELL);
            $this->writeBack($base->array, $np);
            $this->br($join);
            $this->start($join);
            return;
        }
        $np = $this->call($this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C), [$parent, $this->expr($base->index),
            $cellParent ? $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY) : $a], 'i');
        $this->stamp($np, $cellParent ? MemoryAbi::ARRAY_ELEM_HINT_CELL : MemoryAbi::ARRAY_ELEM_HINT_ARR);
        $this->writeBack($base->array, $np);
    }

    /**
     * `$a[$k] = $v` / `$a[] = $v` (`emitStoreElementUnified`): separate, evaluate key and
     * value (the value co-owned), read the displaced element, set, drop the displaced one,
     * release a fresh key, stamp the hint, store the buffer back. Yields the value.
     */
    /** Some element store of this function into the local `$base` names stores a cell. */
    private function hasCellStore(Node $base): bool
    {
        if (!($base instanceof LoadLocal)) {
            return false;
        }
        /** @var Node[] $stack */
        $stack = [$this->fd->body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreElement && $x->array instanceof LoadLocal && $x->array->name === $base->name && self::kind($x->value->type) === 'c') {
                return true;
            }
            foreach ($x->children() as $c) {
                $stack[] = $c;
            }
        }
        return false;
    }

    /**
     * `$map[$k]` of a WeakMap / ArrayObject / ArrayIterator under a side-effect-free receiver and key (both are read
     * twice): php's handler hands the stored element out by reference, so a write reaches INTO it (EmitLlvm's
     * isIndirectModifiable).
     */
    private static function indirectModifiable(ArrayAccess_ $acc): bool
    {
        $t = $acc->array->type;
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        return ($c === 'WeakMap' || $c === 'ArrayObject' || $c === 'ArrayIterator') && self::indirectPure($acc->array) && self::indirectPure($acc->index);
    }

    private static function indirectPure(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\PropertyAccess_) {
            return self::indirectPure($n->object);
        }
        return $n instanceof LoadLocal || $n instanceof StringConst || $n instanceof IntConst || $n instanceof \Compile\Mir\StaticProp_;
    }

    /**
     * `$map[$k][$j] = v` ({@see indirectModifiable}): the element fetched for writing into a synthetic owned cell local
     * (ArrayObject / ArrayIterator `__mcGetW` creates a missing one without a warning, #718; WeakMap's offsetGet), the
     * write done on it, then stored back through offsetSet and the local dropped.
     */
    private function indirectStore(StoreElement $n, ArrayAccess_ $acc): int
    {
        $c = \ltrim($acc->array->type->class ?? '', '\\');
        $key = \Compile\Mir\IntConst::asWritten($acc->index);
        $get = new \Compile\Mir\MethodCall_($acc->array, $c === 'WeakMap' ? 'offsetGet' : '__mcGetW', [$key], Type::cell());
        $get->line = $n->line;
        $tmp = "\0nwm" . (string)$this->nCellRecv++;
        $g = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $g, [$this->expr($get)]));
        $this->locals[$tmp] = $g;
        $this->localKind[$tmp] = 'c';
        $this->ownLocals[$tmp] = true;
        $inner = new StoreElement(new LoadLocal($tmp, Type::cell()), $n->index, $n->value, $n->type);
        $inner->line = $n->line;
        $r = $this->storeElement($inner);
        $back = new StoreElement($acc->array, $key, new LoadLocal($tmp, Type::cell()), Type::cell());
        $back->line = $n->line;
        $this->storeElement($back);
        $this->cellDrop($this->locals[$tmp]);
        return $r;
    }

    private function storeElement(StoreElement $n): int
    {
        $base = $n->array;
        if (NativeLib::$building && ($d = $this->openChain($base, $n)) !== null) {
            return $d;
        }
        // a nested write's computed key (`$a[$p . 'x'][] = v`): the write-back reads each level's key again, so the
        // keys are evaluated once, outermost first as php does, into synthetic locals
        /** @var ArrayAccess_[] $chain */
        $chain = [];
        for ($b = $base; $b instanceof ArrayAccess_; $b = $b->array) {
            $chain[] = $b;
        }
        $impure = false;
        foreach ($chain as $lv) {
            $ix = $lv->index;
            if (!($ix instanceof LoadLocal || $ix instanceof IntConst || $ix instanceof StringConst || $ix->kind === Node::KIND_NULL_CONST
                || ($ix instanceof \Compile\Mir\Cast && $ix->target === 'int' && $ix->operand instanceof LoadLocal))) {
                $impure = true;
            }
        }
        if ($impure && \in_array(self::kind($base->type), ['a', 'c'], true)) {
            /** @var array<int, array{int, string}> $rel */
            $rel = [];
            $mark = \count($this->tmpV);
            $inner = $chain[\count($chain) - 1]->array;
            for ($i = \count($chain) - 1; $i >= 0; $i--) {
                $c = clone $chain[$i];
                $c->array = $inner;
                $ix = $c->index;
                if (!($ix instanceof LoadLocal || $ix instanceof IntConst || $ix instanceof StringConst || $ix->kind === Node::KIND_NULL_CONST)) {
                    $kk = self::kind($ix->type) === 'f' ? 'f' : $this->keyKind($ix);
                    $kv = $this->expr($ix);
                    if ($kk === 's' && $this->freshStr($ix)) {
                        $this->pushTmp($kv, 's');
                        $rel[] = [$kv, 's'];
                    }
                    $kn = "\0nkey" . (string)$this->nCellRecv++;
                    $this->locals[$kn] = $kv;
                    $this->localKind[$kn] = $kk;
                    $c->index = new LoadLocal($kn, $ix->type);
                }
                $inner = $c;
            }
            $sn = clone $n;
            $sn->array = $inner;
            $r = $this->storeElement($sn);
            $this->truncTmp($mark);
            foreach ($rel as [$v, $k]) {
                $this->releaseKind($k, $v);
            }
            return $r;
        }
        $dr = $base;
        while ($dr instanceof ArrayAccess_) {
            $dr = $dr->array;
        }
        if ($dr !== $base && $dr instanceof \Compile\Mir\PropertyAccess_ && self::kind($dr->object->type) === 'o' && $this->bagProp($dr->object->type, $dr->property)) {
            return $this->bagPropStoreChain($n, $dr);
        }
        if ($dr instanceof \Compile\Mir\DynProp_ && self::kind($dr->object->type) === 'o' && $this->ct->has($dc = \ltrim((string)$dr->object->type->class, '\\'))
            && $this->ct->classes[$dc]->hasBag && $this->magicFn($dr->object->type, '', '__get') === '' && $this->magicFn($dr->object->type, '', '__set') === '') {
            return $this->bagDynStoreElement($n, $dr);
        }
        if ($dr instanceof \Compile\Mir\DynProp_ && self::kind($dr->object->type) === 'o' && $this->ct->has($dc)
            && !$this->ct->classes[$dc]->hasBag && $this->magicFn($dr->object->type, '', '__get') === '' && $this->magicFn($dr->object->type, '', '__set') === '') {
            // `$this->{$name}[$k][] = v` past every declared name the front end expanded (AttributeAutoconfigurationPass):
            // a property the class does not declare, created by the write — php's deprecation, an Error here
            $nm = $this->strOperand($dr->name);
            $m1 = $this->call(Runtime::CONCAT, [$this->lit('Creation of dynamic property ' . \ltrim($this->ct->classes[$dc]->display(), '\\') . '::$'), $nm], 's');
            $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' is deprecated')], 's');
            $this->release($m1);
            $this->raise('Error', $m2, true);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if ($base instanceof ArrayAccess_ && self::indirectModifiable($base)) {
            return $this->indirectStore($n, $base);
        }
        if (self::kind($base->type) === 'o') {
            // `$o[$k] = v` through offsetSet, its value the assignment's: php evaluates the key, then the value (the
            // container fetch is delayed); each goes to offsetSet through a synthetic local
            $ix = $n->index;
            $relKey = -1;
            if ($ix->kind !== Node::KIND_NULL_CONST && !($ix instanceof LoadLocal || $ix instanceof IntConst || $ix instanceof StringConst)) {
                // (a float key reaches offsetSet as the float)
                $kk = self::kind($ix->type) === 'f' ? 'f' : $this->keyKind($ix);
                $kv = $this->expr($ix);
                if ($kk === 's' && $this->freshStr($ix)) {
                    $relKey = $kv;
                }
                $kn = "\0okey" . (string)$this->nCellRecv++;
                $this->locals[$kn] = $kv;
                $this->localKind[$kn] = $kk;
                $ix = new LoadLocal($kn, $ix->type);
            }
            $vk = self::kind(self::under($n->value)->type);
            $w = -1;
            if ($vk === 'i' || $vk === 'f') {
                $r = $this->expr($n->value);
                $vn = "\0oset" . (string)$this->nCellRecv++;
                $this->locals[$vn] = $r;
                $this->localKind[$vn] = $vk;
                $value = new LoadLocal($vn, $n->value->type);
            } else {
                $w = $this->cellElemWord($n->value);
                $value = new LoadLocal($this->bindCellRecv($w), Type::cell());
                $r = $this->assignResult($n->value, $w);
            }
            $this->offsetCall($base, 'offsetSet', $ix->kind === Node::KIND_NULL_CONST ? null : $ix, $value, Type::void());
            if ($w >= 0) {
                // the container holds its own count now (a destructor runs when php's would). ponytail: a fresh value
                // an offsetSet discards, used as the expression's value, is read after this drop
                $this->cellDrop($w);
            }
            if ($relKey >= 0) {
                $this->release($relKey);
            }
            return $r;
        }
        if ($base instanceof \Compile\Mir\StaticProp_ && self::kind($base->type) === 'c' && ($bt = $this->globalBinding[$base->global] ?? null) !== null
            && self::kind($bt) === 'a') {
            // `$GLOBALS['list'][] = v` over a module cell `global $list` binds as a typed array: the binding's
            // representation is the slot's, written as that typed static
            $sp = clone $base;
            $sp->type = $bt;
            $n = clone $n;
            $n->array = $sp;
            $base = $sp;
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->object->type) === 'o' && self::kind($base->type) !== 'c'
            && $this->ct->has($c = \ltrim($base->object->type->class ?? '', '\\')) && !$this->ct->isInterface($c)
            && $this->ct->classes[$c]->propertyOffset($base->property) >= 0) {
            $sk = self::kind($st = $this->plainType($c, $base->property));
            if (($sk === 'i' || $sk === 'f') && self::enumOf($st) === null && $st->class !== 'Ffi\\Ptr') {
                // an arm of `$this->$p[$k] = v` over an int / float property: php's Error, the value already evaluated
                $r = $this->expr($n->value);
                $this->raise('Error', $this->lit('Cannot use a scalar value as an array'), false);
                $this->start($this->f->newBlock());
                return $r;
            }
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && $this->ifaceRecv($base->object)) {
            // `$m->table[$k] = v` over an interface receiver (the property is its implementors'): the receiver as a cell, one arm per class
            return $this->cellRecvStoreElement($n);
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && ($this->reboundThis($base->object) || $this->closureThisLacks($base))) {
            // `$this->p[$k] = v` in a closure a bind hands another class's object (`Closure::bind(fn () => …, $options,
            // $options)`): the bound object's class at run time, through the cell receiver's switch
            $this->anyVis = true;
            $r = $this->cellRecvStoreElement($n);
            $this->anyVis = false;
            return $r;
        }
        if (($pa = $this->cellSlotView($base)) !== null) {
            $n = clone $n;
            $n->array = $pa;
            $base = $pa;
        }
        if ($base instanceof ArrayAccess_ && $base->type->kind === Type::KIND_UNKNOWN && self::kind($base->type) === '' && self::cellElems($base->array->type)) {
            // an element of an erased-element array the front end left untyped (`$maps[$k][$v] = $x` over `static $maps;`): a cell
            $bv = clone $base;
            $bv->type = Type::cell();
            $n = clone $n;
            $n->array = $bv;
            $base = $bv;
        }
        if (self::kind($base->type) === 'c') {
            return $this->anyClassIs('ArrayAccess') ? $this->cellOffsetSet($n) : $this->cellStoreElement($n);
        }
        if ($base instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->object->type) === 'o' && !$this->freshObj($base->object)
            && $this->polyProp($base->object->type, $base->property, '__get')) {
            // `$site->args[$i] = v` over a receiver whose concrete classes disagree on the slot: the cell receiver's switch
            return $this->cellRecvStoreElement($n);
        }
        if ($base instanceof ArrayAccess_) {
            $this->pureKey($base->index);
        }
        $append = $n->index->kind === Node::KIND_NULL_CONST;
        $kk = $append ? '' : $this->keyKind($n->index);
        $key = $append ? -1 : $this->expr($n->index);
        $slot = self::elemKind($base->type);
        if ($slot === '' && (self::kind($n->value->type) === 'c' || $n->value->type->kind === Type::KIND_NULL) && self::cellElems($base->type)) {
            // an element type the front end left unknown holds cells (a typed store into it boxes, below); null is a cell
            // (`$this->files[$f] = null` into a bare `array` property)
            $slot = 'c';
        }
        $w = $this->slotWord($n->value, $slot);
        $inner = $base->type->isArray() ? $base->type->element : null;
        if ($slot === 'a' && $inner !== null && $inner->isArray() && $inner->element !== null && self::kind($n->value->type) === 'a'
            && self::typedElems($inner) && self::cellsBelow($n->value->type, $inner)) {
            // a cell list into a slot whose arrays hold one class (`array<string, bool[]>`, `T[][]`): converted, as a
            // typed parameter converts it, so a later typed read of the element is not a cell word
            $t = $this->typedConv($w, $inner, $this->convPre($inner), $this->lit(' given'));
            $this->arrRelease($w);
            $w = $t;
        }
        // after the key and the value: code they run may replace or share the array
        $a = $this->separated($base);
        $w0 = $w;
        $hintV = -1;
        $end = null;
        $vk = self::kind($n->value->type);
        if ($slot === '' && $base->type->isArray() && $base->type->element !== null && $base->type->element->kind === Type::KIND_UNKNOWN
            && $vk !== 'c' && $vk !== '' && self::enumOf($n->value->type) === null) {
            // a typed store into a buffer of unknown element class: once the buffer holds cells (CELL hint) the word is
            // boxed too (array_count_values); a buffer holding another class (`$s['me'] = $s` into ints) becomes cells
            // first: one class per buffer
            $sh = $this->storeHint($base->type, $n->value->type);
            $hintV = $this->f->newVreg();
            $this->emit(new LirOp('const', $hintV, [], $sh));
            $w = $this->f->newVreg();
            $this->emit(new LirOp('mov', $w, [$w0]));
            $isCell = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $go->id, $chk->id));
            $this->start($chk);
            $h = $this->aluK('andi', $this->ldw($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
            $other = $this->f->newBlock();
            $conv = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $isCell->id, $other->id));
            $this->start($other);
            $same = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$h], $sh, true, '', 'eq', $go->id, $same->id));
            $this->start($same);
            $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $go->id, $conv->id));
            $this->start($conv);
            // (the separated buffer is ours: its words boxed in place)
            $this->call(StdRuntime::CELLIFY, [$a], '');
            $this->br($isCell);
            $this->start($isCell);
            $tk = $n->value->type->kind;
            $boxed = $tk === Type::KIND_INT ? $this->boxInt($w0) : ($tk === Type::KIND_BOOL ? $this->boxPayload($w0, MemoryAbi::CELL_TAG_BOOL)
                : ($vk === 'f' ? $w0 : $this->boxPayload($w0, $vk === 's' ? MemoryAbi::CELL_TAG_PTR : ($vk === 'a' ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ))));
            $this->emit(new LirOp('mov', $w, [$boxed]));
            $this->emit(new LirOp('const', $hintV, [], MemoryAbi::ARRAY_ELEM_HINT_CELL));
            if (Program::$refCells && !$append) {
                // a CELL buffer (it may hold REF cells): the cell store, storing through a REF slot
                $this->writeBack($base, $this->cellSlotSet($a, $kk, $key, $boxed));
                $this->freshKey($n->index, $kk, $key);
                $end = $this->f->newBlock();
                $this->br($end);
            }
            $this->start($go);
        }
        if ($slot === 'c') {
            // a cell store into a buffer that may still hold raw words (a typed array passed where the
            // front end erased): box them in place first, so the CELL hint the store stamps is true
            $this->call(StdRuntime::CELLIFY, [$a], '');
        }
        $dropF = $append ? '' : $this->slotDropFlavor($base->type);
        $drop = $dropF !== '';
        $old = -1;
        $hintF = $dropF === 'hint' ? $this->bufFlags($a) : -1;
        if (!$append && $slot === 'c' && ($dropF === 'cell' || $dropF === '' || $dropF === 'hint') && Program::$refCells) {
            // a REF slot stores through its box; `$a[k] = &$x` rebinds the slot
            $next = $this->cellSlotSet($a, $kk, $key, $w, $n->value instanceof \Compile\Mir\RefCell_);
            $drop = false;
        } elseif ($append) {
            $next = $this->appendInline($a, $w);
        } elseif ($kk === 'i') {
            $next = $this->f->newVreg();
            $old = $drop ? $this->f->newVreg() : -1;
            $slow = $this->f->newBlock();
            $join = $this->f->newBlock();
            $p = $this->packedSlot($a, $key, $slow);
            if ($drop) {
                $this->emit(new LirOp('ld', $old, [$p], MemoryAbi::ARRAY_HEADER_SIZE));
            }
            $this->emit(new LirOp('st', -1, [$w, $p], MemoryAbi::ARRAY_HEADER_SIZE));
            $this->emit(new LirOp('mov', $next, [$a]));
            $this->br($join);
            $this->start($slow);
            if ($drop) {
                $this->emit(new LirOp('call', $old, [$a, $key], 0, false, ArrayRuntime::GET));
            }
            $this->emit(new LirOp('call', $next, [$a, $key, $w], 0, false, ArrayRuntime::SET));
            $this->start($join);
        } else {
            if ($drop) {
                $old = $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$a, $key], 'i');
            }
            $next = $this->call($this->keyed($kk, ArrayRuntime::SET, ArrayRuntime::SET_S, ArrayRuntime::SET_C), [$a, $key, $w], 'i');
        }
        if ($drop) {
            $this->elemSlotDrop($dropF, $old, $n, $hintF);
        }
        if (!$append) {
            $this->freshKey($n->index, $kk, $key);
        }
        if ($hintV >= 0) {
            $fl = $this->ldw($next, MemoryAbi::ARRAY_FLAGS_OFFSET);
            $this->emit(new LirOp('st', -1, [$this->alu('orr', $this->aluK('andi', $fl, ~MemoryAbi::ARRAY_ELEM_HINT_MASK), $hintV), $next], MemoryAbi::ARRAY_FLAGS_OFFSET));
        } else {
            $this->stamp($next, $this->storeHint($base->type, $n->value->type));
        }
        $this->writeBack($base, $next);
        if ($end !== null) {
            $this->br($end);
            $this->start($end);
        }
        if ($slot === 'c') {
            // the assignment's value in its own class (the slot word is its box)
            return $this->assignResult($n->value, $w0);
        }
        return self::kind(self::under($n->value)->type) === 'f' || $slot === 'f' ? $this->fromWord(Type::float_(), $w0) : $w0;
    }

    /** `$a[] = w` with the room-left packed arm inline (`set_int` at len without a grow). */
    private function appendInline(int $a, int $w): int
    {
        $next = $this->f->newVreg();
        $slow = $this->f->newBlock();
        $join = $this->f->newBlock();
        $c1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $slow->id, $c1->id));
        $this->start($c1);
        $fl = $this->f->newVreg();
        $this->emit(new LirOp('ld', $fl, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $h = $this->f->newVreg();
        $this->emit(new LirOp('andi', $h, [$fl], MemoryAbi::ARRAY_FLAG_HASHED));
        $c2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'ne', $slow->id, $c2->id));
        $this->start($c2);
        $len = $this->f->newVreg();
        $this->emit(new LirOp('ld', $len, [$a], MemoryAbi::ARRAY_LENGTH_OFFSET));
        $cap = $this->f->newVreg();
        $this->emit(new LirOp('ld', $cap, [$a], MemoryAbi::ARRAY_CAPACITY_OFFSET));
        $c3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$len, $cap], 0, false, '', 'ge', $slow->id, $c3->id));
        $this->start($c3);
        $sh = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $sh, [$len], 3));
        $p = $this->f->newVreg();
        $this->emit(new LirOp('add', $p, [$a, $sh]));
        $this->emit(new LirOp('st', -1, [$w, $p], MemoryAbi::ARRAY_HEADER_SIZE));
        $nl = $this->f->newVreg();
        $this->emit(new LirOp('addi', $nl, [$len], 1, true));
        $this->emit(new LirOp('st', -1, [$nl, $a], MemoryAbi::ARRAY_LENGTH_OFFSET));
        $this->emit(new LirOp('st', -1, [$nl, $a], MemoryAbi::ARRAY_NEXT_INT_OFFSET));
        $this->emit(new LirOp('mov', $next, [$a]));
        $this->br($join);
        $this->start($slow);
        $this->emit(new LirOp('call', $next, [$a, $w], 0, false, ArrayRuntime::APPEND));
        $this->start($join);
        return $next;
    }

    /**
     * {@see Ownership::elemSlotDropFlavor}, and 'hint' for a buffer of unknown element class (`$this->list[$k] = v` over a
     * bare `array` property): natively its flags name what it holds, as its destructor reads them.
     */
    private function slotDropFlavor(Type $t): string
    {
        $f = $this->own->elemSlotDropFlavor($t);
        return $f === '' && $t->isArray() && ($t->element === null || $t->element->kind === Type::KIND_UNKNOWN) ? 'hint' : $f;
    }

    /** The flags word of buffer `$a`, 0 of the null one. */
    private function bufFlags(int $a): int
    {
        $fl = $this->f->newVreg();
        $has = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('const', $fl, [], 0));
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $go->id, $has->id));
        $this->start($has);
        $this->emit(new LirOp('ld', $fl, [$a], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $this->br($go);
        $this->start($go);
        return $fl;
    }

    /**
     * Release the word an overwrite or `unset` took off an element slot, at the
     * flavor {@see slotDropFlavor} decided ('hint': by the flags `$flags` the buffer had).
     */
    private function elemSlotDrop(string $flavor, int $old, Node $at, int $flags = -1): void
    {
        if ($flavor === 'hint') {
            $this->call(ArrayRuntime::ELEM_DROP, [$old, $flags], '');
        } elseif ($flavor === 'str') {
            $this->call(Runtime::RELEASE, [$old], '');
        } elseif (\str_starts_with($flavor, 'vec') || \str_starts_with($flavor, 'assoc')) {
            $this->call(ArrayRuntime::RELEASE, [$old], '');
        } elseif ($flavor === 'cell') {
            $this->cellDrop($old);
        } elseif ($flavor === 'obj' || $flavor === 'clogated') {
            // (a closure is a counted object natively: every buffer counts its closure words)
            $this->objRelease($old);
        } else {
            $this->rejectNode($at);
        }
    }

    /**
     * `unset($a[k1]…[kn])` where a container level is a typed scalar element of an array (`$a['x']['y']` over
     * `array<string, int>`): php's FETCH_DIM_UNSET walk — an absent key on the way is null (nothing happens), a present
     * scalar raises php's Error (a string: "Cannot unset string offsets", or by the next key {@see unsetStrFetch};
     * false: its deprecation; any other "Cannot unset offset in a non-array variable"). Nothing is written. False when
     * `$t` is not that shape.
     */
    private function unsetScalarLevel(ArrayAccess_ $t): bool
    {
        /** @var ArrayAccess_[] $levels */
        $levels = [];
        for ($x = $t; $x instanceof ArrayAccess_; $x = $x->array) {
            \array_unshift($levels, $x);
        }
        $at = -1;
        foreach ($levels as $i => $lv) {
            if ($lv === $t || self::kind($lv->array->type) !== 'a') {
                break;
            }
            if (\in_array(self::kind($lv->type), ['i', 'f', 's'], true) && self::enumOf($lv->type) === null) {
                $at = $i;
                break;
            }
        }
        if ($at < 0 || !($levels[0]->array instanceof LoadLocal || $levels[0]->array instanceof \Compile\Mir\PropertyAccess_)) {
            return false;
        }
        for ($i = 0; $i <= $at; $i++) {
            $this->pureKey($levels[$i]->index);
        }
        $done = $this->f->newBlock();
        $w = $this->arrBase($levels[0]->array);
        for ($i = 0; $i <= $at; $i++) {
            $lv = $levels[$i];
            $kk = $this->keyKind($lv->index);
            $ptr = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$w, $this->expr($lv->index)], 'i');
            $hit = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ptr], 0, true, '', 'eq', $done->id, $hit->id));
            $this->start($hit);
            $w = $this->ldw($ptr, 0);
        }
        $lv = $levels[$at];
        $this->raiseUsed['Error'] = true;
        if (self::kind($lv->type) === 's') {
            if ($levels[$at + 1] === $t) {
                $this->raise('Error', $this->lit('Cannot unset string offsets'), false);
            } else {
                $this->unsetStrFetch($levels[$at + 1]->index);
            }
        } else {
            if ($lv->type->kind === Type::KIND_BOOL) {
                $isFalse = $this->f->newBlock();
                $other = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $isFalse->id, $other->id));
                $this->start($isFalse);
                $this->raise('Error', $this->lit('Automatic conversion of false to array is deprecated'), false);
                $this->start($other);
            }
            $this->raise('Error', $this->lit('Cannot unset offset in a non-array variable'), false);
        }
        $this->start($done);
        return true;
    }

    /**
     * `$o->p` the front end typed by what the slot holds while the slot itself is a cell (a typed property a reference is
     * taken to, {@see Program::$tref}): the same access typed cell, so a write / unset through it takes the cell-slot
     * path; null for any other base. An element chain over such a slot (`$o->p[$k][$i]`): every level typed cell too.
     */
    private function cellSlotView(Node $base): ?Node
    {
        if ($base instanceof ArrayAccess_ && !($base->array instanceof \Compile\Mir\PropertyAccess_ && self::kind($base->array->type) === 'c')) {
            if (($in = $this->cellSlotView($base->array)) === null) {
                return null;
            }
            $lv = clone $base;
            $lv->array = $in;
            $lv->type = Type::cell();
            return $lv;
        }
        if (!($base instanceof \Compile\Mir\PropertyAccess_) || self::kind($base->type) === 'c' || self::kind($base->object->type) !== 'o') {
            return null;
        }
        $c = \ltrim($base->object->type->class ?? '', '\\');
        if (!$this->ct->has($c) || $this->ct->isInterface($c) || $this->ct->classes[$c]->propertyOffset($base->property) < 0
            || self::kind($this->plainType($c, $base->property)) !== 'c') {
            return null;
        }
        $pa = clone $base;
        $pa->type = Type::cell();
        return $pa;
    }

    private function unsetStmt(Unset_ $n): void
    {
        foreach ($n->targets as $t) {
            if ($t instanceof LoadLocal && $this->isRef($t->name)) {
                $this->refUnset($t->name);
                continue;
            }
            if ($t instanceof LoadLocal && isset($this->locals[$t->name])) {
                // the name reads as null again: CELL_NULL for a cell (a raw 0 is the float 0.0), the null string
                $k = $this->localKind[$t->name] ?? '';
                if ($k === 's') {
                    $this->emit(new LirOp('mov', $this->locals[$t->name], [$this->nullStr()]));
                } else {
                    $this->emit(new LirOp('const', $this->locals[$t->name], [], $k === 'c' ? MemoryAbi::CELL_NULL : 0));
                }
                continue;
            }
            if ($t instanceof LoadLocal && \str_starts_with($t->name, '__fb_')) {
                // a spilled temp whose only store sat in an arm the type guard removed: never assigned, nothing to clear
                continue;
            }
            if ($t instanceof \Compile\Mir\PropertyAccess_) {
                $this->propUnset($t);
                continue;
            }
            if ($t instanceof \Compile\Mir\DynProp_) {
                $h = self::$dynOut[\spl_object_id($n)] ?? '';
                if ($h !== '' && \count($n->targets) === 1 && !$this->anyVis && isset($this->callees[$h]) && !($t->object instanceof LoadLocal && $this->reboundThis($t->object))) {
                    // a statement the shared helper of its scope and shape lowers ({@see LowerBags::outlineDynStores})
                    $call = new \Compile\Mir\Call($h, [$t->object, $t->name], Type::void());
                    $call->line = $n->line;
                    $this->expr($call);
                    continue;
                }
                $this->dynPropUnset($t);
                continue;
            }
            if (NativeLib::$building && $t instanceof ArrayAccess_ && $this->openChain($t, null) !== null) {
                continue;
            }
            if ($t instanceof ArrayAccess_ && ($pa = $this->cellSlotView($t->array)) !== null) {
                $t = clone $t;
                $t->array = $pa;
            }
            if ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'o') {
                $this->offsetCall($t->array, 'offsetUnset', $t->index, null, Type::void());
                continue;
            }
            if ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'c' && !($t->array instanceof ArrayAccess_) && $this->anyClassIs('ArrayAccess')) {
                $this->cellOffsetUnset($t);
                continue;
            }
            if ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'c') {
                $this->cellUnsetElement($t);
                continue;
            }
            if (!($t instanceof ArrayAccess_)) {
                $this->rejectNode($t);
            }
            if ($this->unsetScalarLevel($t)) {
                continue;
            }
            if ($t->array instanceof ArrayAccess_) {
                $this->pureKey($t->array->index);
            }
            $kk = $this->keyKind($t->index);
            $key = $this->expr($t->index);
            // after the key: code it runs may replace or share the array
            $a = $this->separated($t->array);
            $dropF = $this->slotDropFlavor($t->array->type);
            $drop = $dropF !== '';
            $hintF = $dropF === 'hint' ? $this->bufFlags($a) : -1;
            $old = $drop ? $this->call($this->keyed($kk, ArrayRuntime::GET, ArrayRuntime::GET_S, ArrayRuntime::GET_C), [$a, $key], 'i') : -1;
            $next = $this->call($this->keyed($kk, ArrayRuntime::UNSET, ArrayRuntime::UNSET_S, ArrayRuntime::UNSET_C), [$a, $key], 'i');
            if ($drop) {
                $this->elemSlotDrop($dropF, $old, $t, $hintF);
            }
            $this->freshKey($t->index, $kk, $key);
            $this->writeBack($t->array, $next);
        }
    }

    /**
     * Array store into a local (`emitStoreLocal`): the element-read co-owner retain, then a
     * `VecCopyOnAssign` copy or the `arrayAliasCoOwns` retain, then the plan's ownOld / ownNew.
     */
    private function storeArray(StoreLocal $n): int
    {
        $v = $n->value;
        if ($v instanceof LoadLocal && $v->name === $n->name) {
            $en = self::enumElems($v->type) && self::cellElems($n->type) && $v->type->element !== null ? self::enumOf($v->type->element) : null;
            if ($en !== null) {
                // the local re-kinded from an enum array to cells (a bare `array` param a monomorphized clone typed
                // `vec[E]`, then a cell store): the ordinals become the case singletons, or the store reads them as ints
                if (!isset($this->ownLocals[$n->name])) {
                    $this->reject('enum array widened in the borrowed local $' . $n->name, $n->type->toString());
                }
                $this->usedEnums[$en->name] = true;
                $l = $this->local($n->name);
                $this->emit(new LirOp('mov', $l, [$this->call(ArrayRuntime::ENUM_CELLS, [$l, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a')]));
                return $l;
            }
            if (self::typedElems($v->type) && self::cellElems($n->type) && self::enumOf($v->type->element ?? Type::unknown()) === null) {
                // the local re-kinded from a typed-element array to cells (a by-value param an element of which goes to a
                // by-ref param of another class, `app($p[0])`): its words boxed, as LLVM's entry cellify
                if (!isset($this->ownLocals[$n->name])) {
                    $this->reject('typed array widened to cells in the borrowed local $' . $n->name, $n->type->toString());
                }
                $l = $this->local($n->name);
                $this->emit(new LirOp('mov', $l, [$this->call(ArrayRuntime::CELLIFY, [$l], 'a')]));
                return $l;
            }
            return $this->local($n->name);
        }
        if (self::kind($v->type) === 'c' && isset($this->ownLocals[$n->name]) && (self::cellElems($n->type) || self::typedElems($n->type))) {
            // a cell into an array local (`$args = null; … $args = $n->args; … if ($args !== null) { $argl = $args; }`): null is the
            // empty array, an array is converted to the local's element class (+1), anything else php's TypeError
            $c = $this->cellOf($v);
            $t = $this->f->newVreg();
            $isNull = $this->f->newBlock();
            $set = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $set->id));
            $this->start($isNull);
            $this->emit(new LirOp('mov', $t, [$this->kInt(0)]));
            $this->br($join);
            $this->start($set);
            $p = $this->unboxPtr(Type::vec(Type::cell()), $c, '$' . $n->name . ' must be of type array', ' given');
            if (self::typedElems($n->type)) {
                $this->emit(new LirOp('mov', $t, [$this->typedConv($p, $n->type, $this->convPre($n->type), $this->lit(' given'))]));
                $this->checkExc($this->stmtLive);
            } else {
                // a cell-element local: the buffer when it holds cells (or is empty), else a cell copy of it
                $this->call(ArrayRuntime::RETAIN, [$p], '');
                $this->emit(new LirOp('mov', $t, [$p]));
                $box = $this->f->newBlock();
                $nonEmpty = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $nonEmpty->id));
                $this->start($nonEmpty);
                $hint = $this->aluK('andi', $this->ldw($p, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
                $stamped = $this->f->newBlock();
                // (an unstamped buffer, hint 0, is taken as it is)
                $this->emit(new LirOp('cbr', -1, [$hint], 0, true, '', 'eq', $join->id, $stamped->id));
                $this->start($stamped);
                $this->emit(new LirOp('cbr', -1, [$hint], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $join->id, $box->id));
                $this->start($box);
                $this->emit(new LirOp('mov', $t, [$this->call(ArrayRuntime::CELLIFY, [$p], 'a')]));
            }
            $this->br($join);
            $this->start($join);
            if ($this->cellOwned($v)) {
                $this->cellDrop($c);
            }
            $this->ownOp($n->ownOld);
            $l = $this->local($n->name);
            $this->emit(new LirOp('mov', $l, [$t]));
            $this->ownOp($n->ownNew);
            return $l;
        }
        if (self::kind($v->type) !== 'a') {
            $this->rejectNode($n);
        }
        $r = $this->expr($v);
        if (self::typedElems($n->type) && self::cellsBelow($v->type, $n->type) && isset($this->ownLocals[$n->name]) && !($v instanceof ArrayLit && $v->elements === [])) {
            // a cell-element array into a typed-element local (`/** @var string[] $t */ $t = mixed_array()`): the
            // elements converted into a fresh buffer of the local's class (php's values are typeless; LLVM rebuilds too)
            $t = $this->typedConv($r, $n->type, $this->convPre($n->type), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            if ($this->freshArr($v)) {
                $this->arrRelease($r);
            }
            $this->ownOp($n->ownOld);
            $l = $this->local($n->name);
            $this->emit(new LirOp('mov', $l, [$t]));
            $this->ownOp($n->ownNew);
            return $l;
        }
        $en = self::enumElems($v->type) && self::cellElems($n->type) && $v->type->element !== null ? self::enumOf($v->type->element) : null;
        if ($en !== null) {
            // an enum array widened to a cell-element local (a bare `array` param a monomorphized clone typed `vec[E]`):
            // the ordinals become the case singletons, or a later cell store re-kinds them as plain ints
            if (!isset($this->ownLocals[$n->name])) {
                $this->reject('enum array widened into the borrowed cell local $' . $n->name, $n->type->toString());
            }
            $this->usedEnums[$en->name] = true;
            if (!$this->freshArr($v)) {
                $this->call(ArrayRuntime::RETAIN, [$r], '');
            }
            $t = $this->call(ArrayRuntime::ENUM_CELLS, [$r, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
            $this->ownOp($n->ownOld);
            $l = $this->local($n->name);
            $this->emit(new LirOp('mov', $l, [$t]));
            $this->ownOp($n->ownNew);
            return $l;
        }
        if (self::typedElems($n->type) && self::cellsBelow($v->type, $n->type) && !($v instanceof ArrayLit && $v->elements === [])) {
            $this->reject('store of' . $v->type->toString() . ' into the borrowed typed-element local $' . $n->name, $n->type->toString());
        }
        $this->elemReadCoOwn($v, $n->name, $r);
        if (VecCopyOnAssign::copies($v, $n->name, $this->mutatedArrays)) {
            $r = $this->call(ArrayRuntime::COPY, [$r], 'i');
        } elseif ($v instanceof LoadLocal && (InsertMemoryOps::arrayAliasCoOwns($v->type, $n->type, [], [])
            || isset(self::$closureAliasStores[\spl_object_id($n)]))) {
            $this->call(ArrayRuntime::RETAIN, [$r], '');
        } elseif (($v instanceof \Compile\Mir\PropertyAccess_ || $v instanceof \Compile\Mir\StaticProp_) && isset($this->ownLocals[$n->name])) {
            // the local co-owns the property's buffer, so a later write separates it (php's COW)
            $this->call(ArrayRuntime::RETAIN, [$r], '');
        }
        $this->ownOp($n->ownOld);
        $l = $this->local($n->name);
        $this->emit(new LirOp('mov', $l, [$r]));
        $this->ownOp($n->ownNew);
        return $l;
    }

    /** `$x = $a[$k]` co-owns a string / array element when the plan manages `$x` (`elemReadCoOwn`). */
    private function elemReadCoOwn(Node $v, string $dest, int $r): void
    {
        $v = \Compile\Mir\AliasOwn::peel($v);
        if (!($v instanceof ArrayAccess_) || !isset($this->ownLocals[$dest])
            || !InsertMemoryOps::elemReadCoOwns($v->type, $this->enums, $this->ct->classes)) {
            return;
        }
        $k = self::kind($v->type);
        if ($k === 's') {
            $this->call(Runtime::RETAIN, [$r], '');
        } elseif ($k === 'a') {
            $this->call(ArrayRuntime::RETAIN, [$r], '');
        } elseif ($k === 'o') {
            $this->call(ObjectRuntime::RETAIN, [$r], '');
        }
    }

    // ── foreach ───────────────────────────────────────────────────────

    /**
     * By-value foreach over a packed or hashed buffer (`emitForeach`, unified arm): the
     * bound comes from `live_len` (tombstones compacted first), a body that writes the
     * subject walks a snapshot copy, the value var co-owns its element when the plan says
     * so (retain first, then drop what the slot held), a string-keyed array hands out cell keys.
     */
    private function foreachArray(Foreach_ $fe): void
    {
        $byRef = isset($this->rp->scoped[\spl_object_id($fe)]);
        // a scoped by-ref walk over a cell local (`mixed $v`): its array, separated and cellified in place
        $cellSub = $byRef && $fe->iterClass === '' && self::kind($fe->array->type) === 'c';
        if (($fe->byRef && !$byRef) || $fe->iterClass !== '' || (self::kind($fe->array->type) !== 'a' && !$cellSub)) {
            $this->reject('foreach', $fe->array->type->toString());
        }
        $vk = $cellSub ? 'c' : self::elemKind($fe->array->type);
        $lk = $this->localKind[$fe->valueVar] ?? '';
        if ($vk === '' || ($lk !== $vk && !($lk === 'c' && \in_array($vk, ['i', 'f', 's', 'o', 'a'], true)))) {
            $this->reject('foreach value $' . $fe->valueVar, $fe->array->type->toString());
        }
        $cellCopy = false;
        $arr = $cellSub ? $this->cellScopedSubject($fe, $cellCopy) : ($byRef ? $this->scopedSubject($fe) : $this->expr($fe->array));
        $owned = $this->freshArr($fe->array) || $cellCopy;
        if (!$byRef && !$owned && ($fe->array instanceof \Compile\Mir\PropertyAccess_ || $fe->array instanceof \Compile\Mir\StaticProp_)) {
            // php iterates its own copy: the body may overwrite the property and free the buffer under the loop
            $this->call(ArrayRuntime::RETAIN, [$arr], '');
            $owned = true;
        }
        if (!$byRef && !$owned && $this->bodyMutates($fe)) {
            $arr = $this->call(ArrayRuntime::COPY, [$arr], 'i');
            $owned = true;
        }
        if (!$byRef && self::typedElems($fe->array->type) && self::kind($fe->array->type->element) !== 'a') {
            // a typed claim is not a typed buffer (`array<string, int>` built from cell stores comes CELL-hinted): the
            // loop walks the buffer converted to its class — the same one, retained, when its hint already is
            $this->raiseUsed['TypeError'] = true;
            $tv = $this->typedConv($arr, $fe->array->type, $this->convPre($fe->array->type), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            if ($owned) {
                $this->arrRelease($arr);
            }
            $arr = $tv;
            $owned = true;
        }
        if ($owned) {
            $this->iterOwned[] = $arr;
        }
        if ($cellSub) {
            // a null cell walks nothing (no buffer to measure)
            $len = $this->f->newVreg();
            $this->emit(new LirOp('const', $len, [], 0));
            $has = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$arr], 0, true, '', 'eq', $go->id, $has->id));
            $this->start($has);
            $this->emit(new LirOp('mov', $len, [$this->call(ArrayRuntime::LIVE_LEN, [$arr], 'i')]));
            $this->start($go);
        } else {
            $len = $this->call(ArrayRuntime::LIVE_LEN, [$arr], 'i');
        }
        $i = $this->f->newVreg();
        $this->emit(new LirOp('const', $i, [], 0));
        $base = $this->f->newVreg();
        $stride = $this->f->newVreg();
        $hs = $this->f->newVreg();
        $bodyB = $this->f->newBlock();
        $stepB = $this->f->newBlock();
        $testB = $this->f->newBlock();
        $exit = $this->f->newBlock();
        $setup = $this->f->newBlock();
        // the arena mark is taken before the empty-loop branch: the exit restores it on every path
        $arena = new ArenaContext();
        $reset = $arena->canResetForeach($fe, $this->fd->body, $this->fd->isGenerator, $this->paramNames);
        if (!$reset && $arena->holdsArena(null, $fe->body, null)) {
            $this->reject('arena allocation in a foreach without a reset', '');
        }
        $cur = -1;
        $used = -1;
        if ($reset) {
            $cur = $this->call(Runtime::ARENA_CUR, [], 'i');
            $used = $this->call(Runtime::ARENA_USED, [], 'i');
        }
        $this->emit(new LirOp('cbr', -1, [$len], 0, true, '', 'eq', $exit->id, $setup->id));
        $this->start($setup);
        $fl = $this->f->newVreg();
        $this->emit(new LirOp('ld', $fl, [$arr], MemoryAbi::ARRAY_FLAGS_OFFSET));
        $this->emit(new LirOp('andi', $hs, [$fl], MemoryAbi::ARRAY_FLAG_HASHED));
        // stride = 8 + 16·hashed; first value word at +56 (packed) / +72 (hashed)
        $sh = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $sh, [$hs], 4));
        $this->emit(new LirOp('addi', $stride, [$sh], 8, true));
        $this->emit(new LirOp('add', $base, [$arr, $sh]));
        $this->emit(new LirOp('addi', $base, [$base], MemoryAbi::ARRAY_HEADER_SIZE, true));
        $this->br($bodyB);
        $this->start($bodyB);
        $e = $this->f->newVreg();
        $this->emit(new LirOp('mul', $e, [$i, $stride]));
        $this->emit(new LirOp('add', $e, [$e, $base]));
        if (Program::$check) {
            // NBE_CHECK: the cached bound must still hold against the live length
            $sym = 'nrt_chk_oob';
            $this->data[$sym] = "foreach element index past the array's live length\0";
            $liveLen = $this->call(ArrayRuntime::LIVE_LEN, [$arr], 'i');
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$i, $liveLen], 0, false, '', 'hs', $bad->id, $ok->id));
            $this->start($bad);
            $m = $this->f->newVreg();
            $this->emit(new LirOp('adr', $m, [], 0, false, $sym));
            $this->emit(new LirOp('call', -1, [$m], 0, false, Runtime::CHECK_FAIL));
            $this->emit(new LirOp('trap'));
            $this->start($ok);
        }
        if ($byRef) {
            $this->emit(new LirOp('mov', $this->refAddr[$fe->valueVar], [$e]));
            if (isset($this->scopedBox[$fe->valueVar])) {
                $this->emit(new LirOp('const', $this->scopedBox[$fe->valueVar], [], 0));
            }
            if ($vk === 'c' && Program::$refCells) {
                // an element that is a REF cell: `$v` addresses its box's value word
                $w = $this->ldw($e, 0);
                $ref = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->refTest($w, $ref, $go);
                $this->start($ref);
                $b = $this->refBoxOf($w);
                $this->emit(new LirOp('mov', $this->refAddr[$fe->valueVar], [$this->boxValueAt($b, 'c')]));
                if (isset($this->scopedBox[$fe->valueVar])) {
                    $this->emit(new LirOp('mov', $this->scopedBox[$fe->valueVar], [$b]));
                }
                $this->start($go);
            }
        } else {
            $this->foreachValue($fe, $e, $vk);
        }
        if ($fe->keyVar !== null) {
            $this->foreachKey($fe, $arr, $e, $hs, $i);
        }
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $stepB->id;
        $this->pushLoop($cur, $used, $owned ? $arr : -1);
        $this->loopBody($fe->body);
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($stepB);
        $this->emit(new LirOp('addi', $i, [$i], 1, true));
        $this->start($testB);
        if ($reset) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        $this->emit(new LirOp('cbr', -1, [$i, $len], 0, false, '', 'lt', $bodyB->id, $exit->id));
        $this->start($exit);
        if ($reset) {
            $this->call(Runtime::ARENA_RESTORE, [$cur, $used], '');
        }
        if ($owned) {
            \array_pop($this->iterOwned);
            $this->arrRelease($arr);
        }
    }

    /** The value var of a by-value loop: the element word, co-owned when the plan says so. */
    private function foreachValue(Foreach_ $fe, int $e, string $vk): void
    {
        $w = $this->f->newVreg();
        $this->emit(new LirOp('ld', $w, [$e], 0));
        $et = $fe->array->type->element ?? Type::int_();
        $val = $this->fromWord($et, $w);
        if ($vk !== 'c' && ($this->localKind[$fe->valueVar] ?? '') === 'c') {
            // a cell local the other loops bind ({@see Lower::bindKind}): the typed element is boxed into it
            $en = self::enumOf($et);
            $val = $en !== null ? $this->boxPayload($this->enumCase($en, $val), MemoryAbi::CELL_TAG_OBJ) : ($this->boxTyped($val, $et) ?? [-1])[0];
            if ($val < 0) {
                $this->reject('foreach value $' . $fe->valueVar, $fe->array->type->toString());
            }
            $vk = 'c';
        }
        if ($this->isRef($fe->valueVar)) {
            $this->refAssign($fe->valueVar, $val);
            return;
        }
        if ($fe->ownCoOwn && isset($this->ownLocals[$fe->valueVar])) {
            if ($vk === 's') {
                $this->call(Runtime::RETAIN, [$val], '');
            } elseif ($vk === 'a') {
                $this->call(ArrayRuntime::RETAIN, [$val], '');
            } elseif ($vk === 'c') {
                $this->cellRetain($val);
            } elseif ($vk === 'o') {
                $this->call(ObjectRuntime::RETAIN, [$val], '');
            }
        }
        $this->ownOp($fe->ownDropValue);
        $this->assign($this->local($fe->valueVar), $val);
    }

    /**
     * The subject of a scoped by-ref foreach (references.md §3.5), separated once and stored back:
     * `$v` addresses its elements in place, and nothing in the body can grow, compact or share it.
     * The local must own its buffer (a borrowed parameter's would be written under its owner).
     */
    private function scopedSubject(Foreach_ $fe): int
    {
        $s = $fe->array;
        if (!($s instanceof LoadLocal) || $this->isRef($s->name) || !isset($this->locals[$s->name])) {
            $this->reject('by-ref foreach subject', $s->type->toString());
        }
        $name = $s->name;
        if (!$this->ownsBuffer($name, false)) {
            $this->reject('by-ref foreach over borrowed $' . $name, $s->type->toString());
        }
        $l = $this->locals[$name];
        if (($this->localKind[$name] ?? '') === 'c') {
            // the name is later stored another type (`$r = implode(..., $r)`), so it lives as a cell: walk the boxed
            // buffer, its elements as typed as the loop sees them, and put the separated one back
            $arr = $this->f->newVreg();
            $this->emit(new LirOp('mov', $arr, [$this->foreachRefCellArray($l)]));
            $this->cowInline($arr);
            $this->emit(new LirOp('mov', $l, [$this->boxPayload($arr, MemoryAbi::CELL_TAG_ARRAY)]));
            return $arr;
        }
        $this->cowInline($l);
        return $l;
    }

    /**
     * {@see scopedSubject} over a cell local: an array is separated, its elements boxed to cells
     * ({@see StdRuntime::CELLIFY}) and stored back into the cell; anything else raises ({@see foreachRefCellArray}).
     */
    private function cellScopedSubject(Foreach_ $fe, bool &$copy): int
    {
        $s = $fe->array;
        if (!($s instanceof LoadLocal) || $this->isRef($s->name) || !isset($this->locals[$s->name])) {
            $this->reject('by-ref foreach over cell subject', $s->type->toString());
        }
        // a cell the frame does not own (a `mixed` param) is walked as a copy the loop owns, when nothing else names it
        // (the writes are then unobservable); an owned one is separated in place and stored back
        $copy = !isset($this->ownLocals[$s->name]);
        if ($copy && self::namedCount($this->fd->body, $s->name, $s) !== 0) {
            $this->reject('by-ref foreach over borrowed cell $' . $s->name, $s->type->toString());
        }
        $l = $this->locals[$s->name];
        $arr = $this->f->newVreg();
        $this->emit(new LirOp('mov', $arr, [$this->foreachRefCellArray($l)]));
        if ($copy) {
            $this->emit(new LirOp('mov', $arr, [$this->call(ArrayRuntime::COPY, [$arr], 'i')]));
            $this->call(StdRuntime::CELLIFY, [$arr], '');
        } else {
            $this->cowInline($arr);
            $this->call(StdRuntime::CELLIFY, [$arr], '');
            $this->emit(new LirOp('mov', $l, [$this->boxPayload($arr, MemoryAbi::CELL_TAG_ARRAY)]));
        }
        return $arr;
    }

    /**
     * The array of a by-ref foreach's non-null cell subject `$c`; an object raises an Error (php walks its properties by
     * reference; LLVM crashes there), anything else php's warning text as the TypeError (warnings-are-exceptions).
     * ponytail: object subjects raise; walk the property table by reference if a case needs it.
     */
    private function foreachRefCellArray(int $c): int
    {
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $obj = $this->f->newBlock();
        $notObj = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $obj->id, $notObj->id));
        $saved = $this->enterCold($obj);
        $this->raise('Error', $this->lit('foreach by reference over the properties of an object held in a mixed value is not supported'), false);
        $this->cur = $saved;
        $this->start($notObj);
        return $this->cellArrayOr($c, 'foreach() argument must be of type array|object');
    }

    /** How many times `$n` loads or stores local `$name`, node `$skip` aside (a node reached twice counts twice). */
    private static function namedCount(Node $n, string $name, Node $skip): int
    {
        $c = 0;
        /** @var Node[] $stack */
        $stack = [$n];
        while (\count($stack) > 0) {
            $x = \array_pop($stack);
            if ($x === $skip || $x instanceof \Compile\Mir\MemoryOp_) {
                // (an ownership op names the local without using it)
                continue;
            }
            if ($x instanceof LoadLocal && $x->name === $name) {
                $c = $c + 1;
            } elseif ($x instanceof \Compile\Mir\StoreLocal && $x->name === $name) {
                $c = $c + 1;
            }
            foreach ($x->children() as $ch) {
                $stack[] = $ch;
            }
        }
        return $c;
    }

    private function paramOf(string $name): \Compile\Mir\Param
    {
        foreach ($this->fd->params as $p) {
            if ($p->name === $name) {
                return $p;
            }
        }
        $this->reject('param $' . $name, '');
    }

    /** The key var: an int index / int key, or a cell over a string-keyed array (`key_cell_at`). */
    private function foreachKey(Foreach_ $fe, int $arr, int $e, int $hs, int $i): void
    {
        $name = (string)$fe->keyVar;
        $t = $fe->array->type;
        $cell = $t->isAssoc() || ($t->key !== null && $t->key->kind === Type::KIND_CELL) || $t->kind === Type::KIND_CELL;
        $want = $cell ? 'c' : 'i';
        $lk = $this->localKind[$name] ?? '';
        if ($lk !== $want && $lk !== 'c') {
            $this->reject('foreach key $' . $name, $t->toString());
        }
        if ($this->isRef($name) && $lk === 'c') {
            $this->foreachKeyRef($name, $arr, $i);
            return;
        }
        $this->ownOp($fe->ownDropKey);
        $l = $this->local($name);
        if ($cell) {
            $this->assign($l, $this->call(ArrayRuntime::KEY_CELL_AT, [$arr, $i], 'c'));
            return;
        }
        if ($lk === 'c') {
            // an int key into a cell local (a vec's index; the local also holds string keys elsewhere)
            $this->assign($l, $this->call(ArrayRuntime::KEY_CELL_AT, [$arr, $i], 'c'));
            return;
        }
        $this->emit(new LirOp('mov', $l, [$i]));
        $hk = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$hs], 0, true, '', 'ne', $hk->id, $done->id));
        $this->start($hk);
        $this->emit(new LirOp('ld', $l, [$e], MemoryAbi::ARRAY_ENTRY_KEY_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $this->start($done);
    }

    /**
     * A foreach key variable a callee may take by reference (a dynamic call, `bindParam(1, $id)`) lives in a box, which
     * owns what it holds: the key replaces that with a +1 of its own. `KEY_CELL_AT` answers a string key borrowed from the
     * array, a wide int in a fresh counted box.
     */
    private function foreachKeyRef(string $name, int $arr, int $i): void
    {
        $v = $this->call(ArrayRuntime::KEY_CELL_AT, [$arr, $i], 'c');
        $str = $this->f->newBlock();
        $own = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $v, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $str->id, $own->id));
        $this->start($str);
        $this->cellRetain($v);
        $this->br($own);
        $this->start($own);
        $old = $this->cellMark($this->boxLoad($this->boxAt($name), 'c'));
        $this->refPut($name, $v);
        $this->cellDrop($old);
    }

    /** `foreachBodyMutatesBase`: a by-value loop over a local whose body writes that local's elements. */
    private function bodyMutates(Foreach_ $fe): bool
    {
        return $fe->array instanceof LoadLocal && self::mutatesLocal($fe->body, $fe->array->name);
    }

    private static function mutatesLocal(Node $n, string $name): bool
    {
        if ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof ArrayAccess_ && self::rootIs($t, $name)) {
                    return true;
                }
            }
        }
        if ($n instanceof StoreElement && self::rootIs($n->array, $name)) {
            return true;
        }
        if ($n instanceof Call && \count($n->args) > 0 && VecCopyOnAssign::mutatesArg0($n->function) && self::rootIs($n->args[0], $name)) {
            return true;
        }
        foreach ($n->children() as $c) {
            if (self::mutatesLocal($c, $name)) {
                return true;
            }
        }
        return false;
    }

    private static function rootIs(Node $n, string $name): bool
    {
        while ($n instanceof ArrayAccess_) {
            $n = $n->array;
        }
        return $n instanceof LoadLocal && $n->name === $name;
    }

    /**
     * Release what the enclosing loops own, on a `return` out of them. An iterator's destructor may throw here: its pad
     * must not release again what is already given back.
     */
    private function releaseIterOwned(): void
    {
        $tv = $this->tmpV;
        $tk = $this->tmpK;
        foreach ($this->iterOwned as $a) {
            $this->unholdTmp($a);
            $this->arrRelease($a);
        }
        for ($i = \count($this->iterObjOwned) - 1; $i >= 0; $i--) {
            $this->unholdTmp($this->iterObjOwned[$i]);
            $this->objRelease($this->iterObjOwned[$i]);
        }
        $this->releaseMagic();
        // the code after the `return` still holds them
        $this->tmpV = $tv;
        $this->tmpK = $tk;
    }

    // ── builtins ──────────────────────────────────────────────────────

    public const IN_ARRAY_FN = '__nat_in_array';

    /** count / in_array / array_key_exists / implode / array_sum; -1 when `$n` is none of them. */
    private function arrayBuiltin(Call $n): int
    {
        $name = $n->function;
        $a = $n->args;
        $argc = \count($a);
        if (($name === 'count' || $name === 'sizeof') && $argc === 1) {
            $arr = $this->arrBase($a[0]);
            return $this->doneWith($a[0], $arr, $this->call(ArrayRuntime::COUNT, [$arr], 'i'));
        }
        if ($name === 'array_key_exists' && $argc === 2 && self::kind($a[1]->type) === 'a') {
            $kk = $this->keyKind($a[0]);
            $key = $this->expr($a[0]);
            $arr = $this->arrBase($a[1]);
            $r = $this->call($this->keyed($kk, ArrayRuntime::HAS, ArrayRuntime::HAS_S, ArrayRuntime::HAS_C), [$arr, $key], 'i');
            $this->freshKey($a[0], $kk, $key);
            return $this->doneWith($a[1], $arr, $r);
        }
        if ($name === 'in_array' && ($argc === 2 || $argc === 3) && self::kind($a[1]->type) === 'a') {
            $el = $a[1]->type->element;
            $ek = $el === null ? '' : self::kind($el);
            $nk = $a[0]->type->kind;
            $strict = $argc === 3 && $a[2] instanceof \Compile\Mir\BoolConst && $a[2]->value;
            $intLike = $ek === 'i' && $el !== null && $el->kind === $nk;
            if ($intLike || ($ek === 's' && $nk === Type::KIND_STRING && $strict)) {
                $v = $this->expr($a[0]);
                $arr = $this->arrBase($a[1]);
                $r = $this->call($intLike ? ArrayRuntime::IN_ARRAY : ArrayRuntime::IN_ARRAY_S, [$v, $arr], 'i');
                if (!$intLike && $this->freshStr($a[0])) {
                    $this->release($v);
                }
                return $this->doneWith($a[1], $arr, $r);
            }
            // any other haystack / needle: php's compare loop in PHP (prelude/native/arrays.php)
            if (!isset($this->callees[self::IN_ARRAY_FN])) {
                $this->reject('in_array (' . self::IN_ARRAY_FN . ' not loaded)', $a[1]->type->toString());
            }
            return $this->userCall($this->synth(self::IN_ARRAY_FN, $a, Type::bool_(), $n));
        }
        if ($name === 'implode' && $argc === 2 && self::kind($a[0]->type) === 's'
            && (self::elemKind($a[1]->type) === 's' || self::emptyLit($a[1]))) {
            $sep = $this->expr($a[0]);
            $arr = $this->arrBase($a[1]);
            $r = $this->call(ArrayRuntime::IMPLODE, [$sep, $arr], 's');
            if ($this->freshStr($a[0])) {
                $this->release($sep);
            }
            return $this->doneWith($a[1], $arr, $r);
        }
        if ($name === 'implode' && $argc === 2 && self::kind($a[0]->type) === 's' && self::numElems($a[1]->type)) {
            $sep = $this->expr($a[0]);
            $arr = $this->arrBase($a[1]);
            $r = $this->call(ArrayRuntime::IMPLODE_N, [$sep, $arr], 's');
            if ($this->freshStr($a[0])) {
                $this->release($sep);
            }
            return $this->doneWith($a[1], $arr, $r);
        }
        if ($name === 'array_sum' && $argc === 1) {
            $el = $a[0]->type->element;
            $ek = $el === null ? '' : $el->kind;
            $rk = $n->type->kind;
            if ($ek === Type::KIND_FLOAT && $rk === Type::KIND_FLOAT) {
                $arr = $this->arrBase($a[0]);
                return $this->doneWith($a[0], $arr, $this->call(ArrayRuntime::SUM_F, [$arr], 'f'));
            }
            $rkk = self::kind($n->type);
            if (!isset($this->callees['__nat_array_sum']) || !\in_array($rkk, ['i', 'f', 'c'], true) || !\in_array(self::kind($a[0]->type), ['a', 'c'], true)) {
                $this->reject('array_sum', $a[0]->type->toString());
            }
            // any other element class: php's `+` loop in PHP (prelude/native/arrays.php), its sum a cell
            $c = $this->userCall($this->synth('__nat_array_sum', $a, Type::cell(), $n));
            return $rkk === 'c' ? $c : $this->typedResult($n->type, $this->cellMark($c));
        }
        return -1;
    }

    /** `[]`, possibly spilled into a `__fb` local by SpillFreshBases. */
    private static function emptyLit(Node $n): bool
    {
        if ($n instanceof StoreLocal) {
            $n = $n->value;
        }
        return $n instanceof ArrayLit && $n->elements === [];
    }

    /** Release array operand `$n` (held in `$arr`) when it was a fresh temp; yields `$r`. */
    private function doneWith(Node $n, int $arr, int $r): int
    {
        if ($this->freshArr($n)) {
            $this->arrRelease($arr);
        }
        return $r;
    }
}
