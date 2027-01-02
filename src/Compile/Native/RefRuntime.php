<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Type;

/**
 * Reference helpers for {@see Runtime}, generated as LIR on demand (docs/design/native/references.md §3.2).
 * A box is the {@see MemoryAbi} reference box exactly: `[magic @-8, value @0, rc @8]`, the pointer every
 * holder keeps is `data` (so a box pointer is also a value-slot address). A module cell is a static box in
 * `__DATA,__data` with rc {@see MemoryAbi::REF_RC_STATIC}: retain / release skip it.
 */
final class RefRuntime
{
    /** `ref_new{,_<kind>}(word) → box` (rc 1) of a value of kind `<kind>` ({@see KINDS}; no suffix: a cell). */
    public const NEW = '__nrt_ref_new';
    /** `chk_<k>(addr)` ({@see Program::$check}): {@see kindCheck} of an access of class `<k>` at value-word address `addr`. */
    public const CHK = '__nrt_ref_chk_';
    public const RETAIN = '__nrt_ref_retain';
    /** Release by the box value's kind: '' scalar, s string, o object, a array, ab array of scalars (buffer only), c cell. */
    public const REL = '__nrt_ref_rel';
    /** The release slow path of {@see REL} (count reached 0): the value by kind, then the box. */
    public const FREE = '__nrt_ref_free';
    public const SLOT = '__nrt_a_ref_slot';
    /** {@see SLOT} with bit 0 of the answer set when it is a box's value word (a REF element). */
    public const SLOT_REF = '__nrt_a_ref_slot_r';
    /** `a_ref_box{,_s,_c}(slot, key) → box`: the element promoted in place to a REF cell (references.md §3.4); borrowed. */
    public const BOX = '__nrt_a_ref_box';
    /** `ref_slot_box(p) → box`: the cell slot at `p` (a cell property) promoted in place to `cell(REF, box)`; borrowed. */
    public const SLOT_BOX = '__nrt_ref_slot_box';
    /**
     * Typed references (references-m6-plan §10): in a program with typed-property references ({@see Program::$tref})
     * a box is 32 bytes, word 16 the type-source list `[n, rec…]` (malloc'd) while the magic word says
     * {@see TYPED_MAGIC}; a record is a typed slot's static `[code, nullable, class, "C::$p", type]`.
     * `ref_t_add(box, rec)` / `ref_t_del(box, rec)` add / remove one source (a static box too: its
     * source word is the fourth word of the module cell); `ref_t_slot(p, rec)` promotes typed slot `p` as
     * {@see SLOT_BOX} and adds the slot's source to a new box; `ref_t_drop(w, rec)` / `ref_t_clone(w, rec)` are an
     * object drop / clone of such a slot word (source off / on, the cell's count by the caller for a clone).
     */
    public const TYPED_MAGIC = 0x7E66000000000009;
    public const T_ADD = '__nrt_ref_t_add';
    public const T_DEL = '__nrt_ref_t_del';
    public const T_SLOT = '__nrt_ref_t_slot';
    public const T_DROP = '__nrt_ref_t_drop';
    public const T_CLONE = '__nrt_ref_t_clone';
    public const T_SRC_OFFSET = 16;

    /** The box kind a header names, in bits 4-6 of the magic word ({@see header}); `b` is machine class `i` of a bool type. */
    private const KINDS = ['c' => 0, 'i' => 1, 'f' => 2, 'b' => 3, 's' => 4, 'a' => 5, 'o' => 6];
    /** The header bits that identify a box and say whether it is typed: the magic without the kind and the reserved bits 8-31. */
    public const HDR_MASK = -0xFFFFFFF1;

    /** The header word of a box whose value is of kind `$kind`; kind `c` is the plain {@see MemoryAbi::REF_TAG_MAGIC}. */
    public static function header(string $kind): int
    {
        return MemoryAbi::REF_TAG_MAGIC | (self::KINDS[$kind] << 4);
    }

    /** The kind of a box holding a value of class `$k`, type `$t`. */
    public static function boxKind(string $k, ?Type $t): string
    {
        return $k === 'i' && $t !== null && $t->kind === Type::KIND_BOOL ? 'b' : $k;
    }

    /** The creator of a box holding a value of class `$k`, type `$t`. */
    public static function creator(string $k, ?Type $t): string
    {
        $kind = self::boxKind($k, $t);
        return $kind === 'c' ? self::NEW : self::NEW . '_' . $kind;
    }

    public function __construct(private Runtime $rt)
    {
    }

    /** Branch on "the box of header word `$hdr` carries type sources". */
    public static function typedTest(LirBuilder $b, int $hdr, LirBlock $yes, LirBlock $no): void
    {
        $b->cbr('eq', self::immOp($b, 'andi', $hdr, self::HDR_MASK), $b->k(self::TYPED_MAGIC), false, $yes, $no);
    }

    /**
     * {@see Program::$check}: trap unless the box at `$d` is of a kind an access of class `$k` may read (class `i`, and ''
     * a release of any scalar, take several). `$d` is a box, 0 (a plain address: {@see LowerRefs::boxCheck}), or a cell
     * address a caller handed over, whose guard word passes.
     */
    private function kindCheck(LirBuilder $b, int $d, string $k, string $msg): void
    {
        $ok = $b->block();
        $some = $b->block();
        $box = $b->block();
        $b->cbr('eq', $d, 0, true, $ok, $some);
        $b->at($some);
        $hdr = $b->ld($d, MemoryAbi::REF_MAGIC_OFFSET);
        $b->cbr('eq', self::immOp($b, 'andi', $hdr, self::HDR_MASK & ~1), $b->k(MemoryAbi::REF_TAG_MAGIC), false, $box, $ok);
        $b->at($box);
        $n = self::immOp($b, 'andi', $hdr, 0x70);
        foreach (['i' => ['i', 'b'], '' => ['i', 'f', 'b']][$k] ?? [$k] as $kind) {
            $next = $b->block();
            $b->cbr('eq', $n, self::KINDS[$kind] << 4, true, $ok, $next);
            $b->at($next);
        }
        $this->rt->checkFail($b, 'reference box of another kind (' . $msg . ')');
        $b->at($ok);
    }

    private static function immOp(LirBuilder $b, string $op, int $v, int $imm): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$v], $imm, true));
        return $d;
    }

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_ref_') || \str_starts_with($name, self::SLOT) || \str_starts_with($name, self::BOX);
    }

    /** The release helper for a box value of rc flavor `$fl` ({@see \Compile\Mir\Ownership::boxValueFlavor}); null = no native helper. */
    public static function relFor(string $fl): ?string
    {
        if ($fl === '') {
            return self::REL;
        }
        if ($fl === 'str') {
            return self::REL . '_s';
        }
        if ($fl === 'obj') {
            return self::REL . '_o';
        }
        if ($fl === 'cell') {
            return self::REL . '_c';
        }
        if (\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) {
            return self::REL . (\str_contains($fl, 'buf') ? '_ab' : '_a');
        }
        return null;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::T_ADD) {
            $this->typedAdd($b);
        } elseif ($name === self::T_DEL) {
            $this->typedDel($b);
        } elseif ($name === self::T_SLOT) {
            $p = $b->param();
            $rec = $b->param();
            $w = $b->ld($p, 0);
            $ref = $b->block();
            $mk = $b->block();
            self::isRef($b, $w, $ref, $mk);
            $b->at($ref);
            $b->ret(self::boxOf($b, $w));
            $b->at($mk);
            $bx = $b->call(self::NEW, [$w]);
            $b->st($b->op('orr', $bx, $b->k(MemoryAbi::CELL_REF_TAG_BITS)), $p, 0);
            $b->call(self::T_ADD, [$bx, $rec], false);
            $b->ret($bx);
        } elseif ($name === self::T_DROP || $name === self::T_CLONE) {
            $w = $b->param();
            $rec = $b->param();
            $ref = $b->block();
            $done = $b->block();
            self::isRef($b, $w, $ref, $done);
            $b->at($ref);
            $b->call($name === self::T_DROP ? self::T_DEL : self::T_ADD, [self::boxOf($b, $w), $rec], false);
            $b->br($done);
            $b->at($done);
            if ($name === self::T_DROP) {
                $b->call(CellRuntime::DROP, [$w], false);
            }
            $b->ret();
        } elseif (\str_starts_with($name, self::NEW)) {
            $kind = $name === self::NEW ? 'c' : \substr($name, \strlen(self::NEW) + 1);
            $v = $b->param();
            $base = $b->call('malloc', [$b->k(Program::typedBoxes() ? MemoryAbi::REF_BOX_BYTES + 8 : MemoryAbi::REF_BOX_BYTES)]);
            $b->st($b->k(self::header($kind)), $base, 0);
            $d = $b->addi($base, -MemoryAbi::REF_MAGIC_OFFSET);
            self::store($b, $v, $d);
            $b->st($b->k(1), $d, MemoryAbi::REF_RC_OFFSET);
            $b->ret($d);
        } elseif ($name === self::RETAIN) {
            $d = $b->param();
            $rc = $this->counted($b, $d);
            $b->st($b->addi($rc, 1), $d, MemoryAbi::REF_RC_OFFSET);
            $b->ret();
        } elseif (\str_starts_with($name, self::CHK)) {
            $k = \substr($name, \strlen(self::CHK));
            $this->kindCheck($b, $b->param(), $k, 'read as ' . $k);
            $b->ret();
        } elseif ($name === self::SLOT_BOX) {
            $this->promote($b, $b->param());
        } elseif (\str_starts_with($name, self::FREE)) {
            $this->free($b, \substr($name, \strlen(self::FREE)));
        } elseif (\str_starts_with($name, self::REL)) {
            $this->release($b, \substr($name, \strlen(self::REL)));
        } elseif (\str_starts_with($name, self::BOX)) {
            $this->refBox($b, \substr($name, \strlen(self::BOX)));
        } elseif (\str_starts_with($name, self::SLOT_REF)) {
            $this->refSlot($b, \substr($name, \strlen(self::SLOT_REF)), 1);
        } else {
            $this->refSlot($b, \substr($name, \strlen(self::SLOT)), 0);
        }
    }

    /** null or static box → return; else the rc word. */
    private function counted(LirBuilder $b, int $d): int
    {
        $out = $b->block();
        $go = $b->block();
        $live = $b->block();
        $b->cbr('eq', $d, 0, true, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $rc = $b->ld($d, MemoryAbi::REF_RC_OFFSET);
        $b->cbr('lt', $rc, 0, true, $out, $live);
        $b->at($live);
        return $rc;
    }

    private function release(LirBuilder $b, string $k): void
    {
        $d = $b->param();
        $rc = $this->counted($b, $d);
        $n = $b->addi($rc, -1);
        $keep = $b->block();
        $free = $b->block();
        $b->cbr('ne', $n, 0, true, $keep, $free);
        $b->at($keep);
        $b->st($n, $d, MemoryAbi::REF_RC_OFFSET);
        if ($k === '_o' || $k === '_c') {
            // a box left alive may sit on a cycle (a closure capturing itself by reference): its object is a possible root
            $b->call($k === '_o' ? CycleRuntime::ROOT_OBJ : CycleRuntime::ROOT_CELL, [self::load($b, $d)], false);
        }
        $b->ret();
        $b->at($free);
        $b->call(self::FREE . $k, [$d], false);
        $b->ret();
    }

    private function free(LirBuilder $b, string $k): void
    {
        $d = $b->param();
        if (Program::$check) {
            $c = $k === '' ? '' : $k[1];
            $this->kindCheck($b, $d, $c, 'freed as ' . ($c === '' ? 'a scalar' : $c));
        }
        $sym = ['' => '', '_s' => Runtime::RELEASE, '_o' => ObjectRuntime::RELEASE, '_a' => ArrayRuntime::RELEASE, '_ab' => ArrayRuntime::RELEASE_BUF, '_c' => CellRuntime::DROP][$k];
        if ($sym !== '') {
            $b->call($sym, [self::load($b, $d)], false);
        }
        if (Program::typedBoxes()) {
            $typed = $b->block();
            $go = $b->block();
            self::typedTest($b, $b->ld($d, MemoryAbi::REF_MAGIC_OFFSET), $typed, $go);
            $b->at($typed);
            $b->call('free', [$b->ld($d, self::T_SRC_OFFSET)], false);
            $b->br($go);
            $b->at($go);
        }
        $b->call('free', [$b->addi($d, MemoryAbi::REF_MAGIC_OFFSET)], false);
        $b->ret();
    }

    /** {@see T_ADD}: append `rec` to the box's source list (grown by realloc), the header says typed. */
    private function typedAdd(LirBuilder $b): void
    {
        $d = $b->param();
        $rec = $b->param();
        // a static box (a global / static bound to a typed property) has the source word too (LowerRefs::cellSym)
        $l = $b->f->newVreg();
        $n = $b->f->newVreg();
        $b->emit(new LirOp('const', $l, [], 0));
        $b->emit(new LirOp('const', $n, [], 0));
        $has = $b->block();
        $grow = $b->block();
        $hdr = $b->ld($d, MemoryAbi::REF_MAGIC_OFFSET);
        self::typedTest($b, $hdr, $has, $grow);
        $b->at($has);
        $b->mov($l, $b->ld($d, self::T_SRC_OFFSET));
        $b->mov($n, $b->ld($l, 0));
        $b->br($grow);
        $b->at($grow);
        $sz = self::shl3($b, $n);
        $l2 = $b->call('realloc', [$l, $b->addi($sz, 16)]);
        $b->st($rec, $b->op('add', $l2, $sz), 8);
        $b->st($b->addi($n, 1), $l2, 0);
        $b->st($l2, $d, self::T_SRC_OFFSET);
        $b->st(self::immOp($b, 'orri', $hdr, 1), $d, MemoryAbi::REF_MAGIC_OFFSET);
        $b->ret();
    }

    private static function shl3(LirBuilder $b, int $v): int
    {
        return self::immOp($b, 'lsli', $v, 3);
    }

    /** {@see T_DEL}: remove one `rec` from the box's source list (the last one moves into its place); none left: untyped. */
    private function typedDel(LirBuilder $b): void
    {
        $d = $b->param();
        $rec = $b->param();
        $out = $b->block();
        $go = $b->block();
        $hdr = $b->ld($d, MemoryAbi::REF_MAGIC_OFFSET);
        self::typedTest($b, $hdr, $go, $out);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $l = $b->ld($d, self::T_SRC_OFFSET);
        $n = $b->ld($l, 0);
        $i = $b->f->newVreg();
        $b->emit(new LirOp('const', $i, [], 0));
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $found = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('ge', $i, $n, false, $out, $body);
        $b->at($body);
        $p = $b->op('add', $l, self::shl3($b, $i));
        $b->cbr('eq', $b->ld($p, 8), $rec, false, $found, $next);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($found);
        $n1 = $b->addi($n, -1);
        $b->st($b->ld($b->op('add', $l, self::shl3($b, $n1)), 8), $p, 8);
        $b->st($n1, $l, 0);
        $empty = $b->block();
        $b->cbr('ne', $n1, 0, true, $out, $empty);
        $b->at($empty);
        $b->call('free', [$l], false);
        $b->st(self::immOp($b, 'andi', $hdr, ~1), $d, MemoryAbi::REF_MAGIC_OFFSET);
        $b->ret();
    }

    /**
     * `a_ref_slot{,_s,_c}(slot, key, null) → element address`: separate the array at `*slot` in place (a
     * shared buffer is copied; the slot owns its count), vivify a missing key with the channel's `null`
     * word, write the possibly new header back to `*slot`, answer the element word's address. Chainable:
     * the answer is the slot of the next level. `$mark`: added to the address of a REF cell's value word ({@see SLOT_REF}).
     */
    private function refSlot(LirBuilder $b, string $k, int $mark): void
    {
        $slot = $b->param();
        $key = $b->param();
        $null = $b->param();
        $p = $this->elemSlot($b, $k, $slot, $key, $null);
        if (Program::$refCells) {
            // an element of a cell buffer that is a REF cell: the address of its box's value word
            $cell = $b->block();
            $ref = $b->block();
            $done = $b->block();
            $hint = $b->op('and', $b->ld($b->ld($slot, 0), MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cell, $done);
            $b->at($cell);
            $w = $b->ld($p, 0);
            self::isRef($b, $w, $ref, $done);
            $b->at($ref);
            $b->ret($mark === 0 ? self::boxOf($b, $w) : $b->addi(self::boxOf($b, $w), $mark));
            $b->at($done);
        }
        $b->ret($p);
    }

    /**
     * {@see BOX}: the element's slot as {@see refSlot} finds it (separated, vivified with `CELL_NULL`); a REF cell
     * answers its box (the buffer cellified first), any other word moves into a fresh box (rc 1, the slot's count) and the slot becomes `cell(REF, box)`.
     */
    private function refBox(LirBuilder $b, string $k): void
    {
        $slot = $b->param();
        $key = $b->param();
        // a typed buffer the front end retyped to cell elements (`$a = $a : vec[cell]` of an `int[]` param) gets its
        // words boxed first: the element moving into the box must be a truthful cell
        $a = $b->call(ArrayRuntime::COW, [$b->ld($slot, 0)]);
        $b->st($a, $slot, 0);
        $b->call(StdRuntime::CELLIFY, [$a], false);
        $this->promote($b, $this->elemSlot($b, $k, $slot, $key, $b->k(MemoryAbi::CELL_NULL)));
    }

    /** The cell slot at `$p`: a REF cell answers its box; any other word moves into a fresh box (rc 1, the slot's) and the slot becomes `cell(REF, box)`. */
    private function promote(LirBuilder $b, int $p): void
    {
        $w = $b->ld($p, 0);
        $ref = $b->block();
        $mk = $b->block();
        self::isRef($b, $w, $ref, $mk);
        $b->at($ref);
        $b->ret(self::boxOf($b, $w));
        $b->at($mk);
        $bx = $b->call(self::NEW, [$w]);
        $b->st($b->op('orr', $bx, $b->k(MemoryAbi::CELL_REF_TAG_BITS)), $p, 0);
        $b->ret($bx);
    }

    /** The value word of box `$box`: the one read in runtime helpers (cell class; {@see LowerRefs} owns it in lowered code). */
    public static function load(LirBuilder $b, int $box): int
    {
        return $b->ld($box, MemoryAbi::REF_VALUE_OFFSET);
    }

    public static function store(LirBuilder $b, int $v, int $box): void
    {
        $b->st($v, $box, MemoryAbi::REF_VALUE_OFFSET);
    }

    /** Branch on "`$w` is a REF cell" (top 16 bits). */
    public static function isRef(LirBuilder $b, int $w, LirBlock $yes, LirBlock $no): void
    {
        $t = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $t, [$w], 48));
        $b->cbr('eq', $t, $b->k((MemoryAbi::CELL_REF_TAG_BITS >> 48) & 0xFFFF), false, $yes, $no);
    }

    /** The box `data` of REF cell `$w`. */
    public static function boxOf(LirBuilder $b, int $w): int
    {
        return $b->op('and', $w, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
    }

    /** Separate the array at `*slot` in place, vivify a missing `key` with `$null`, write the header back: the element's address. */
    private function elemSlot(LirBuilder $b, string $k, int $slot, int $key, int $null): int
    {
        $a = $b->call(ArrayRuntime::COW, [$b->ld($slot, 0)]);
        $lookup = ['' => ArrayRuntime::LOOKUP, '_s' => ArrayRuntime::LOOKUP_S, '_c' => ArrayRuntime::LOOKUP_C][$k];
        $set = ['' => ArrayRuntime::SET, '_s' => ArrayRuntime::SET_S, '_c' => ArrayRuntime::SET_C][$k];
        $p = $b->call($lookup, [$a, $key]);
        $miss = $b->block();
        $done = $b->block();
        $b->cbr('eq', $p, 0, true, $miss, $done);
        $b->at($miss);
        $b->emit(new LirOp('call', $a, [$a, $key, $null], 0, false, $set));
        $b->emit(new LirOp('call', $p, [$a, $key], 0, false, $lookup));
        $b->at($done);
        $b->st($a, $slot, 0);
        return $p;
    }
}
