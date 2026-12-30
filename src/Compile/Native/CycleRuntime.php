<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The cycle collector (docs/design/native/cycles.md), generated as LIR on demand: synchronous trial deletion
 * (Bacon–Rajan) over objects and shared arrays; an array or a REF box whose only holder is the slot the walk came
 * from is a transparent edge. State lives in the {@see MemoryAbi} object rc word (colour, buffered bit, root slot).
 * A class's edges are the rows its descriptor's word at {@see ClassTable::ccAt} points at: `[n, has_dtor,
 * (offset, code)…]` with the codes below — exactly the slots its drop releases.
 */
final class CycleRuntime
{
    /** `cc_root(p)`: a BLACK object's count dropped and stayed > 0: buffer it (PURPLE), or GREEN when its class is acyclic. */
    public const ROOT = '__nrt_cc_root';
    /** `cc_root_o(p)` / `cc_root_c(cell)`: a possible root reached through a box whose count dropped (null, scalars, non-BLACK skip). */
    public const ROOT_OBJ = '__nrt_cc_root_o';
    public const ROOT_CELL = '__nrt_cc_root_c';
    /** `cc_dying(p) → owned`: `p` reached 0 coloured or buffered: 1 when the collector frees it (DEAD), else unbuffered. */
    public const DYING = '__nrt_cc_dying';
    /** `cc_collect() → freed`: one full collection (0 while one runs); destructor exceptions are kept for {@see RAISE}. */
    public const COLLECT = '__nrt_cc_collect';
    /** `cc_auto()`: the automatic run once the root buffer reached the threshold (allocation slow paths). */
    public const AUTO = '__nrt_cc_auto';
    /** `cc_raise()`: put back an exception a destructor threw during a collection. */
    public const RAISE = '__nrt_cc_raise';
    /** `cc_roots() → n`: the live root buffer's length (`gc_status()['roots']`). */
    public const NROOTS = '__nrt_cc_roots';
    /** `cc_state(i) → word`, `cc_set(i, v)`: the {@see ST} words (gc_enable / gc_disable / gc_enabled / gc_status). */
    public const STATE = '__nrt_cc_state';
    public const SET = '__nrt_cc_set';
    private const KIDS = '__nrt_cc_kids';
    private const OBJ = '__nrt_cc_obj';
    private const CELL = '__nrt_cc_cell';
    private const ARR = '__nrt_cc_arr';
    private const ELEMS = '__nrt_cc_elems';
    private const BOX = '__nrt_cc_box';
    private const PUSH = '__nrt_cc_push';
    private const DRAIN = '__nrt_cc_drain';
    private const SCAN = '__nrt_cc_scan';
    private const PASS = '__nrt_cc_pass';
    private const DROP = '__nrt_cc_dropg';

    /** Edge row codes. */
    /** no edge while unbound ({@see BOUND_FLAG}) */
    public const E_NONE = 0;
    public const E_OBJ = 1;
    public const E_CELL = 2;
    public const E_ARR = 3;
    public const E_BOX_O = 4;
    public const E_BOX_C = 5;
    public const E_BOX_A = 6;
    /** an {@see NbufRuntime} block the object owns: each element of a CELL buffer is a cell edge */
    public const E_NBUF = 7;
    /** an {@see HmapRuntime} table the object owns: each live entry's key and value cell is an edge */
    public const E_HMAP = 8;
    /**
     * On the row of a bindable slot, with `at << 16`: `at` is the object's bit (8 × byte offset of the bound word + bit in it);
     * set, the slot holds a cell.
     */
    public const BOUND_FLAG = 256;

    /** Lists: `[buf, n, cap]` records. */
    private const ROOTS = 'nrt_cc_roots';
    private const WORK = 'nrt_cc_work';
    private const S1 = 'nrt_cc_s1';
    private const S2 = 'nrt_cc_s2';
    private const GARB = 'nrt_cc_g';
    /** the shared arrays a pass coloured: their colours are cleared before it returns */
    private const SHARED = 'nrt_cc_sh';
    /** State words: 0 active, 1 due, 2 disabled, 3 threshold above the default, 4 pending exception, 5 runs, 6 collected. */
    private const ST = 'nrt_cc_st';
    public const ST_OFF = 2;
    public const ST_RUNS = 5;
    public const ST_COLLECTED = 6;
    public const ST_THR = 3;
    /** php's GC_THRESHOLD_DEFAULT + 1: the root count that triggers an automatic run. */
    public const THRESHOLD = 10001;

    private const RCW = MemoryAbi::OBJECT_RC_WORD_OFFSET;
    private const WHITE = MemoryAbi::COLOR_WHITE;
    private const GRAY = MemoryAbi::COLOR_GRAY;
    private const BLACK = MemoryAbi::COLOR_BLACK;
    private const PURPLE = MemoryAbi::COLOR_PURPLE;
    private const DEAD = MemoryAbi::COLOR_DEAD;
    private const GREEN = MemoryAbi::COLOR_GREEN;
    /** A shared array's black (0 is an array no pass reached). */
    private const ARR_BLACK = MemoryAbi::COLOR_PURPLE;

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_cc_');
    }

    /** Helpers that absorb every exception they see (a destructor's goes to the pending word): never leave one set. */
    public static function nothrow(string $name): bool
    {
        return self::owns($name) && $name !== self::RAISE;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        foreach ([self::ROOTS, self::WORK, self::S1, self::S2, self::GARB, self::SHARED] as $l) {
            $this->rt->bss[$l] = 24;
        }
        $this->rt->bss[self::ST] = 64;
        $this->rt->bss[ObjectRuntime::DTOR_ONLY] = 8;
        match ($name) {
            self::ROOT => $this->root($b),
            self::ROOT_OBJ => $this->rootObj($b),
            self::ROOT_CELL => $this->rootCell($b),
            self::DYING => $this->dying($b),
            self::COLLECT => $this->collect($b),
            self::AUTO => $this->auto($b),
            self::RAISE => $this->raise($b),
            self::NROOTS => $b->ret($b->ld($b->adr(self::ROOTS), 8)),
            self::STATE => $this->state($b),
            self::SET => $this->set($b),
            self::KIDS => $this->kids($b),
            self::OBJ => $this->obj($b),
            self::CELL => $this->cell($b),
            self::ARR => $this->arr($b),
            self::ELEMS => $this->elems($b),
            self::BOX => $this->box($b),
            self::PUSH => $this->push($b),
            self::DRAIN => $this->drain($b),
            self::SCAN => $this->scan($b),
            self::PASS => $this->pass($b),
            self::DROP => $this->dropGarbage($b),
        };
    }

    /** At an allocation slow path: the automatic collection when a root push found the threshold reached. */
    public static function autoCheck(LirBuilder $b, Runtime $rt): void
    {
        $rt->bss[self::ST] = 64;
        $run = $b->block();
        $go = $b->block();
        $b->cbr('ne', $b->ld($b->adr(self::ST), 8), 0, true, $run, $go);
        $b->at($run);
        $b->call(self::AUTO, [], false);
        $b->at($go);
    }

    // ── word helpers ──────────────────────────────────────────────────

    private static function shr(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $d, [$v], $k));
        return $d;
    }

    private static function shl(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$v], $k));
        return $d;
    }

    /** Colour field of rc word `$w`. */
    private static function col(LirBuilder $b, int $w): int
    {
        return $b->op('and', self::shr($b, $w, MemoryAbi::COLOR_SHIFT), $b->k(MemoryAbi::COLOR_MASK >> MemoryAbi::COLOR_SHIFT));
    }

    private static function setCol(LirBuilder $b, int $w, int $c): int
    {
        return $b->op('orr', $b->op('and', $w, $b->k(MemoryAbi::COLOR_CLEAR_MASK)), $b->k($c << MemoryAbi::COLOR_SHIFT));
    }

    /** `$w` with its rc field moved by `$d`, every other bit kept (the field may go below 0 in a broken walk only). */
    private static function rcAdd(LirBuilder $b, int $w, int $d): int
    {
        return $b->op('orr', $b->op('and', $w, $b->k(~MemoryAbi::RC_MASK)), $b->op('and', $b->addi($w, $d), $b->k(MemoryAbi::RC_MASK)));
    }

    /** Signed rc field of `$w`. */
    private static function rcOf(LirBuilder $b, int $w): int
    {
        $s = self::shl($b, $w, MemoryAbi::RC_SIGN_SHIFT);
        $r = $b->f->newVreg();
        $b->emit(new LirOp('asri', $r, [$s], MemoryAbi::RC_SIGN_SHIFT));
        return $r;
    }

    private function st(LirBuilder $b, int $i): int
    {
        return $b->ld($b->adr(self::ST), 8 * $i);
    }

    private function stSet(LirBuilder $b, int $i, int $v): void
    {
        $b->st($v, $b->adr(self::ST), 8 * $i);
    }

    /** `ret` when `$a cond $k` (`$k` an immediate unless `!$imm`). */
    private static function retIf(LirBuilder $b, string $cond, int $a, int $k, bool $imm = true): void
    {
        $out = $b->block();
        $go = $b->block();
        $b->cbr($cond, $a, $k, $imm, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
    }

    /** Element `$i` of list record `$rec`. */
    private static function elem(LirBuilder $b, int $rec, int $i): int
    {
        return $b->ld($b->op('add', $b->ld($rec, 0), self::shl($b, $i, 3)), 0);
    }

    // ── roots ─────────────────────────────────────────────────────────

    private function root(LirBuilder $b): void
    {
        $p = $b->param();
        $w = $b->ld($p, self::RCW);
        $green = $b->block();
        $chk = $b->block();
        $b->cbr('ne', $b->ld($p, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::RC_TAG_MAGIC), false, $green, $chk);
        $b->at($chk);
        $tab = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), ClassTable::ccAt());
        $chk2 = $b->block();
        $b->cbr('eq', $tab, 0, true, $green, $chk2);
        $b->at($chk2);
        $buf = $b->block();
        $b->cbr('eq', $b->ld($tab, 0), 0, true, $green, $buf);
        $b->at($green);
        $b->st(self::setCol($b, $w, self::GREEN), $p, self::RCW);
        $b->ret();
        $b->at($buf);
        $rec = $b->adr(self::ROOTS);
        // ponytail: past the slot field's range an object stays unbuffered (a leak, never a stale slot)
        self::retIf($b, 'ge', $b->ld($rec, 8), $b->k(MemoryAbi::CC_SLOT_NONE), false);
        // the push inline while the buffer has room
        $i = $b->f->newVreg();
        $b->mov($i, $b->ld($rec, 8));
        $room = $b->block();
        $full = $b->block();
        $pushed = $b->block();
        $b->cbr('lt', $i, $b->ld($rec, 16), false, $room, $full);
        $b->at($room);
        $b->st($p, $b->op('add', $b->ld($rec, 0), self::shl($b, $i, 3)), 0);
        $b->st($b->addi($i, 1), $rec, 8);
        $b->br($pushed);
        $b->at($full);
        $b->emit(new LirOp('call', $i, [$rec, $p], 0, false, self::PUSH));
        $b->at($pushed);
        $w1 = $b->op('and', self::setCol($b, $w, self::PURPLE), $b->k(~MemoryAbi::CC_SLOT_MASK));
        $b->st($b->op('orr', $b->op('orr', $w1, self::shl($b, $i, MemoryAbi::CC_SLOT_SHIFT)), $b->k(MemoryAbi::BUFFERED_MASK)), $p, self::RCW);
        $due = $b->block();
        $done = $b->block();
        $b->cbr('ge', $b->addi($i, 1), $b->addi($this->st($b, self::ST_THR), self::THRESHOLD), false, $due, $done);
        $b->at($due);
        $this->stSet($b, 1, $b->k(1));
        $b->at($done);
        $b->ret();
    }

    private function rootObj(LirBuilder $b): void
    {
        $p = $b->param();
        self::retIf($b, 'eq', $p, 0);
        self::retIf($b, 'ne', $b->op('and', $b->ld($p, self::RCW), $b->k(MemoryAbi::COLOR_MASK)), 0);
        $b->call(self::ROOT, [$p], false);
        $b->ret();
    }

    private function rootCell(LirBuilder $b): void
    {
        $w = $b->param();
        self::retIf($b, 'ls', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false);
        self::retIf($b, 'ne', $b->op('and', self::shr($b, $w, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::CELL_TAG_MASK)), MemoryAbi::CELL_TAG_OBJ);
        $p = $b->op('and', $w, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
        self::retIf($b, 'ls', $p, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false);
        $b->call(self::ROOT_OBJ, [$p], false);
        $b->ret();
    }

    private function dying(LirBuilder $b): void
    {
        $p = $b->param();
        $w = $b->ld($p, self::RCW);
        $dead = $b->block();
        $chk = $b->block();
        $b->cbr('eq', self::col($b, $w), self::DEAD, true, $dead, $chk);
        $b->at($dead);
        $b->ret($b->k(1));
        $b->at($chk);
        $det = $b->block();
        $no = $b->block();
        $b->cbr('lt', $w, 0, true, $det, $no);
        $b->at($det);
        // swap-remove: the last root takes this one's slot
        $rec = $b->adr(self::ROOTS);
        $idx = $b->op('and', self::shr($b, $w, MemoryAbi::CC_SLOT_SHIFT), $b->k(MemoryAbi::CC_SLOT_NONE));
        $last = $b->addi($b->ld($rec, 8), -1);
        $base = $b->ld($rec, 0);
        $sp = $b->op('add', $base, self::shl($b, $idx, 3));
        if (Program::$check) {
            $this->rt->checkIf($b, 'ne', $b->ld($sp, 0), $p, 'cycle collector: a buffered object is not in its root slot');
        }
        $lv = $b->ld($b->op('add', $base, self::shl($b, $last, 3)), 0);
        $b->st($lv, $sp, 0);
        $lw = $b->ld($lv, self::RCW);
        $b->st($b->op('orr', $b->op('and', $lw, $b->k(~MemoryAbi::CC_SLOT_MASK)), self::shl($b, $idx, MemoryAbi::CC_SLOT_SHIFT)), $lv, self::RCW);
        $b->st($last, $rec, 8);
        $b->st(self::setCol($b, $b->op('and', $w, $b->k(MemoryAbi::BUFFERED_CLEAR_MASK & ~MemoryAbi::CC_SLOT_MASK)), self::BLACK), $p, self::RCW);
        $b->at($no);
        $b->ret($b->k(0));
    }

    /** `push(rec, v) → index`: append, doubling the buffer (64 entries first). */
    private function push(LirBuilder $b): void
    {
        $rec = $b->param();
        $v = $b->param();
        $n = $b->ld($rec, 8);
        $cap = $b->ld($rec, 16);
        $grow = $b->block();
        $put = $b->block();
        $b->cbr('lt', $n, $cap, false, $put, $grow);
        $b->at($grow);
        $nc = $b->f->newVreg();
        $b->mov($nc, $b->op('add', $cap, $cap));
        $small = $b->block();
        $go = $b->block();
        $b->cbr('lt', $nc, 64, true, $small, $go);
        $b->at($small);
        $b->mov($nc, $b->k(64));
        $b->at($go);
        $b->st($b->call('realloc', [$b->ld($rec, 0), self::shl($b, $nc, 3)]), $rec, 0);
        $b->st($nc, $rec, 16);
        $b->at($put);
        $b->st($v, $b->op('add', $b->ld($rec, 0), self::shl($b, $n, 3)), 0);
        $b->st($b->addi($n, 1), $rec, 8);
        $b->ret($n);
    }

    // ── the walk ──────────────────────────────────────────────────────

    /** `kids(p, act)`: apply `act` to every edge of object `p` its descriptor's row table names (of a shared array: its elements). */
    private function kids(LirBuilder $b): void
    {
        $p = $b->param();
        $act = $b->param();
        $arr = $b->block();
        $obj = $b->block();
        $b->cbr('eq', $b->ld($p, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false, $arr, $obj);
        $b->at($arr);
        $b->call(self::ELEMS, [$p, $act], false);
        $b->ret();
        $b->at($obj);
        $tab = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), ClassTable::ccAt());
        self::retIf($b, 'eq', $tab, 0);
        $n = $b->ld($tab, 0);
        $row = $b->f->newVreg();
        $b->mov($row, $b->addi($tab, 16));
        $end = $b->op('add', $row, self::shl($b, $n, 4));
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lo', $row, $end, false, $body, $done);
        $b->at($body);
        $v = $b->ld($b->op('add', $p, $b->ld($row, 0)), 0);
        $code = $b->f->newVreg();
        $b->mov($code, $b->ld($row, 8));
        $o = $b->block();
        $c = $b->block();
        $a = $b->block();
        $x = $b->block();
        // only a library's slots are bindable, and the program linking it holds the one walker
        if (NativeLib::general()) {
            $flagged = $b->block();
            $unbound = $b->block();
            $plain = $b->block();
            $b->cbr('ne', $b->op('and', $code, $b->k(self::BOUND_FLAG)), 0, true, $flagged, $plain);
            $b->at($flagged);
            $at = self::shr($b, $code, 16);
            $word = $b->ld($b->op('add', $p, self::shl($b, self::shr($b, $at, 6), 3)), 0);
            $b->cbr('ne', $b->op('and', $b->op('shr', $word, $at), $b->k(1)), 0, true, $c, $unbound);
            $b->at($unbound);
            $b->op('and', $code, $b->k(self::BOUND_FLAG - 1), $code);
            $b->cbr('eq', $code, self::E_NONE, true, $next, $plain);
            $b->at($plain);
        }
        $n1 = $b->block();
        $b->cbr('eq', $code, self::E_OBJ, true, $o, $n1);
        $b->at($n1);
        $n2 = $b->block();
        $b->cbr('eq', $code, self::E_CELL, true, $c, $n2);
        $b->at($n2);
        $n3 = $b->block();
        $nb = $b->block();
        $b->cbr('eq', $code, self::E_ARR, true, $a, $n3);
        $b->at($n3);
        $n4 = $b->block();
        $hm = $b->block();
        $b->cbr('eq', $code, self::E_NBUF, true, $nb, $n4);
        $b->at($n4);
        $b->cbr('eq', $code, self::E_HMAP, true, $hm, $x);
        $b->at($nb);
        $this->nbufKids($b, $v, $act);
        $b->br($next);
        $b->at($hm);
        HmapRuntime::kids($b, $v, $act, self::CELL);
        $b->br($next);
        $b->at($o);
        $b->call(self::OBJ, [$v, $act], false);
        $b->br($next);
        $b->at($c);
        $b->call(self::CELL, [$v, $act], false);
        $b->br($next);
        $b->at($a);
        $b->call(self::ARR, [$v, $act], false);
        $b->br($next);
        $b->at($x);
        $b->call(self::BOX, [$v, $act, $code], false);
        $b->at($next);
        $b->addi($row, 16, $row);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /** The cells of native buffer `$h` (0: none) when its kind is CELL, each through {@see CELL}. */
    private function nbufKids(LirBuilder $b, int $h, int $act): void
    {
        $go = $b->block();
        $cell = $b->block();
        $done = $b->block();
        $b->cbr('eq', $h, 0, true, $done, $go);
        $b->at($go);
        $k = $b->op('and', $b->ld($h, MemoryAbi::BUF_KIND_OFFSET), $b->k(0xFFFFFFFF));
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_CELL, true, $cell, $done);
        $b->at($cell);
        $len = $b->ld($h, MemoryAbi::BUF_LEN_OFFSET);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('lt', $i, $len, false, $body, $done);
        $b->at($body);
        $b->call(self::CELL, [$b->ld($b->op('add', $h, self::shl($b, $i, 3)), MemoryAbi::BUF_DATA_OFFSET), $act], false);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
    }
    /**
     * `obj(c, act)`, one counted edge to object `c`: 0 MarkGray (−1, grey → walk), 1 Scan (grey → walk), 2 ScanBlack
     * (+1, not black → black, walk), 3 CollectWhite (+1, white → DEAD, garbage, walk). Walks go through the stacks.
     */
    private function obj(LirBuilder $b): void
    {
        $c = $b->param();
        $act = $b->param();
        self::retIf($b, 'eq', $c, 0);
        self::retIf($b, 'ne', $b->ld($c, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::RC_TAG_MAGIC), false);
        $w = $b->ld($c, self::RCW);
        $col = self::col($b, $w);
        $a0 = $b->block();
        $a1 = $b->block();
        $a2 = $b->block();
        $a3 = $b->block();
        $t1 = $b->block();
        $t2 = $b->block();
        $b->cbr('eq', $act, 0, true, $a0, $t1);
        $b->at($t1);
        $b->cbr('eq', $act, 1, true, $a1, $t2);
        $b->at($t2);
        $b->cbr('eq', $act, 2, true, $a2, $a3);
        // MarkGray
        $b->at($a0);
        $w0 = self::rcAdd($b, $w, -1);
        $g0 = $b->block();
        $s0 = $b->block();
        $b->cbr('eq', $col, self::GRAY, true, $s0, $g0);
        $b->at($s0);
        $b->st($w0, $c, self::RCW);
        $b->ret();
        $b->at($g0);
        $b->st(self::setCol($b, $w0, self::GRAY), $c, self::RCW);
        $b->call(self::PUSH, [$b->adr(self::S1), $c], false);
        $b->ret();
        // Scan
        $b->at($a1);
        self::retIf($b, 'ne', $col, self::GRAY);
        $b->call(self::PUSH, [$b->adr(self::S1), $c], false);
        $b->ret();
        // ScanBlack
        $b->at($a2);
        $w2 = self::rcAdd($b, $w, 1);
        $g2 = $b->block();
        $s2 = $b->block();
        $b->cbr('eq', $col, self::BLACK, true, $s2, $g2);
        $b->at($s2);
        $b->st($w2, $c, self::RCW);
        $b->ret();
        $b->at($g2);
        $b->st(self::setCol($b, $w2, self::BLACK), $c, self::RCW);
        $b->call(self::PUSH, [$b->adr(self::S2), $c], false);
        $b->ret();
        // CollectWhite: the count comes back; a white child joins the garbage
        $b->at($a3);
        $w3 = self::rcAdd($b, $w, 1);
        $g3 = $b->block();
        $s3 = $b->block();
        $b->cbr('eq', $col, self::WHITE, true, $g3, $s3);
        $b->at($s3);
        $b->st($w3, $c, self::RCW);
        $b->ret();
        $b->at($g3);
        $b->st(self::setCol($b, $w3, self::DEAD), $c, self::RCW);
        $b->call(self::PUSH, [$b->adr(self::GARB), $c], false);
        $b->call(self::PUSH, [$b->adr(self::S1), $c], false);
        $b->ret();
    }

    /** `cell(w, act)`: an object cell is an edge; an array cell and a REF cell (box value: a cell) are entered. */
    private function cell(LirBuilder $b): void
    {
        $w = $b->param();
        $act = $b->param();
        self::retIf($b, 'ls', $w, $b->k(MemoryAbi::CELL_TAGGED_MIN), false);
        $t = $b->op('and', self::shr($b, $w, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::CELL_TAG_MASK));
        $p = $b->op('and', $w, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
        $o = $b->block();
        $a = $b->block();
        $r = $b->block();
        $n1 = $b->block();
        $n2 = $b->block();
        $out = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_OBJ, true, $o, $n1);
        $b->at($n1);
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_ARRAY, true, $a, $n2);
        $b->at($n2);
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_REF, true, $r, $out);
        $b->at($o);
        self::retIf($b, 'ls', $p, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false);
        $b->call(self::OBJ, [$p, $act], false);
        $b->ret();
        $b->at($a);
        $b->call(self::ARR, [$p, $act], false);
        $b->ret();
        $b->at($r);
        $b->call(self::BOX, [$p, $act, $b->k(self::E_BOX_C)], false);
        $b->ret();
        $b->at($out);
        $b->ret();
    }

    /** `box(d, act, code)`: a REF box whose only holder is the slot walked: its value by the code's kind. */
    private function box(LirBuilder $b): void
    {
        $d = $b->param();
        $act = $b->param();
        $code = $b->param();
        self::retIf($b, 'eq', $d, 0);
        self::retIf($b, 'ne', $b->ld($d, MemoryAbi::REF_RC_OFFSET), 1);
        $v = $b->ld($d, MemoryAbi::REF_VALUE_OFFSET);
        $o = $b->block();
        $n1 = $b->block();
        $c = $b->block();
        $n2 = $b->block();
        $a = $b->block();
        $out = $b->block();
        $b->cbr('eq', $code, self::E_BOX_O, true, $o, $n1);
        $b->at($n1);
        $b->cbr('eq', $code, self::E_BOX_C, true, $c, $n2);
        $b->at($n2);
        $b->cbr('eq', $code, self::E_BOX_A, true, $a, $out);
        $b->at($o);
        $b->call(self::OBJ, [$v, $act], false);
        $b->ret();
        $b->at($c);
        $b->call(self::CELL, [$v, $act], false);
        $b->ret();
        $b->at($a);
        $b->call(self::ARR, [$v, $act], false);
        $b->ret();
        $b->at($out);
        $b->ret();
    }

    /**
     * `arr(a, act)`, one counted edge to a heap buffer of counted elements. Held once, its elements are the holder's
     * own edges. Shared (COW), it is a node like an object ({@see obj}): the rc word above the count carries its
     * colour for the length of a pass ({@see SHARED}), and its elements are walked once.
     */
    private function arr(LirBuilder $b): void
    {
        $a = $b->param();
        $act = $b->param();
        self::retIf($b, 'eq', $a, 0);
        self::retIf($b, 'ne', $b->ld($a, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false);
        $hint = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        self::retIf($b, 'lt', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ);
        self::retIf($b, 'gt', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $w = $b->ld($a, MemoryAbi::ARRAY_RC_OFFSET);
        $once = $b->block();
        $many = $b->block();
        $b->cbr('eq', $w, 1, true, $once, $many);
        $b->at($once);
        $b->call(self::ELEMS, [$a, $act], false);
        $b->ret();
        $b->at($many);
        self::retIf($b, 'le', $w, 0);
        self::retIf($b, 'ge', $w, $b->k(MemoryAbi::IMMORTAL_ARRAY_RC >> 1), false);
        $col = self::col($b, $w);
        $mark = $b->block();
        $rest = $b->block();
        $b->cbr('eq', $act, 0, true, $mark, $rest);
        // MarkGray
        $b->at($mark);
        $w0 = self::rcAdd($b, $w, -1);
        $new = $b->block();
        $seen = $b->block();
        $b->cbr('eq', $col, 0, true, $new, $seen);
        $b->at($seen);
        $b->st($w0, $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->ret();
        $b->at($new);
        $b->st(self::setCol($b, $w0, self::GRAY), $a, MemoryAbi::ARRAY_RC_OFFSET);
        $b->call(self::PUSH, [$b->adr(self::SHARED), $a], false);
        $b->call(self::PUSH, [$b->adr(self::S1), $a], false);
        $b->ret();
        $b->at($rest);
        self::retIf($b, 'eq', $col, 0);
        $scan = $b->block();
        $back = $b->block();
        $b->cbr('eq', $act, 1, true, $scan, $back);
        // Scan
        $b->at($scan);
        self::retIf($b, 'ne', $col, self::GRAY);
        $b->call(self::PUSH, [$b->adr(self::S1), $a], false);
        $b->ret();
        // ScanBlack and CollectWhite: the count comes back
        $b->at($back);
        $w1 = self::rcAdd($b, $w, 1);
        $blk = $b->block();
        $wht = $b->block();
        $b->cbr('eq', $act, 2, true, $blk, $wht);
        foreach ([[$blk, 'ne', self::ARR_BLACK, self::ARR_BLACK, self::S2], [$wht, 'eq', self::WHITE, self::DEAD, self::S1]] as [$at, $cond, $c, $to, $stack]) {
            $b->at($at);
            $walk = $b->block();
            $keep = $b->block();
            $b->cbr($cond, $col, $c, true, $walk, $keep);
            $b->at($keep);
            $b->st($w1, $a, MemoryAbi::ARRAY_RC_OFFSET);
            $b->ret();
            $b->at($walk);
            $b->st(self::setCol($b, $w1, $to), $a, MemoryAbi::ARRAY_RC_OFFSET);
            $b->call(self::PUSH, [$b->adr($stack), $a], false);
            $b->ret();
        }
    }

    /** `elems(a, act)`: an edge per element of buffer `a` its hint makes counted (as `__nrt_a_dtor` walks it). */
    private function elems(LirBuilder $b): void
    {
        $a = $b->param();
        $act = $b->param();
        $flags = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $hint = $b->op('and', $flags, $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $fn = $b->f->newVreg();
        $isO = $b->block();
        $n1 = $b->block();
        $isC = $b->block();
        $n2 = $b->block();
        $isA = $b->block();
        $out = $b->block();
        $go = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_OBJ, true, $isO, $n1);
        $b->at($n1);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $isC, $n2);
        $b->at($n2);
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_ARR, true, $isA, $out);
        $b->at($out);
        $b->ret();
        $b->at($isO);
        $b->mov($fn, $b->k(self::E_OBJ));
        $b->br($go);
        $b->at($isC);
        $b->mov($fn, $b->k(self::E_CELL));
        $b->br($go);
        $b->at($isA);
        $b->mov($fn, $b->k(self::E_ARR));
        $b->at($go);
        $len = $b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $hashed = $b->op('and', $flags, $b->k(MemoryAbi::ARRAY_FLAG_HASHED));
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('ge', $i, $len, false, $done, $body);
        $b->at($body);
        $v = $b->f->newVreg();
        $pk = $b->block();
        $hs = $b->block();
        $have = $b->block();
        $b->cbr('ne', $hashed, 0, true, $hs, $pk);
        $b->at($pk);
        $b->mov($v, $b->ld($b->op('add', $a, self::shl($b, $i, 3)), MemoryAbi::ARRAY_HEADER_SIZE));
        $b->br($have);
        $b->at($hs);
        $e = $b->op('add', $a, $b->op('mul', $i, $b->k(MemoryAbi::ARRAY_ENTRY_SIZE)));
        $live = $b->block();
        $b->cbr('lt', $b->ld($e, MemoryAbi::ARRAY_HEADER_SIZE), 0, true, $next, $live);
        $b->at($live);
        $b->mov($v, $b->ld($e, MemoryAbi::ARRAY_HEADER_SIZE + MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $b->at($have);
        $eo = $b->block();
        $en = $b->block();
        $ec = $b->block();
        $ea = $b->block();
        $b->cbr('eq', $fn, self::E_OBJ, true, $eo, $en);
        $b->at($en);
        $b->cbr('eq', $fn, self::E_CELL, true, $ec, $ea);
        $b->at($eo);
        $b->call(self::OBJ, [$v, $act], false);
        $b->br($next);
        $b->at($ec);
        $b->call(self::CELL, [$v, $act], false);
        $b->br($next);
        $b->at($ea);
        $b->call(self::ARR, [$v, $act], false);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /** `drain(rec, act)`: pop until empty, walking each popped object's edges with `act`. */
    private function drain(LirBuilder $b): void
    {
        $rec = $b->param();
        $act = $b->param();
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $n = $b->ld($rec, 8);
        $b->cbr('gt', $n, 0, true, $body, $done);
        $b->at($body);
        $n1 = $b->addi($n, -1);
        $b->st($n1, $rec, 8);
        $b->call(self::KIDS, [self::elem($b, $rec, $n1), $act], false);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /** `scan(r)`: Scan from root `r` through stack S1; a grey node an external count holds turns black (S2). */
    private function scan(LirBuilder $b): void
    {
        $r = $b->param();
        $s1 = $b->adr(self::S1);
        $s2 = $b->adr(self::S2);
        $b->call(self::PUSH, [$s1, $r], false);
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $n = $b->ld($s1, 8);
        $b->cbr('gt', $n, 0, true, $body, $done);
        $b->at($body);
        $n1 = $b->addi($n, -1);
        $b->st($n1, $s1, 8);
        $x = self::elem($b, $s1, $n1);
        // where the node's word is and its black: an object's, a shared array's
        $at = $b->f->newVreg();
        $bk = $b->f->newVreg();
        $isA = $b->block();
        $isO = $b->block();
        $have = $b->block();
        $b->cbr('eq', $b->ld($x, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_MAGIC), false, $isA, $isO);
        $b->at($isA);
        $b->mov($at, $b->addi($x, MemoryAbi::ARRAY_RC_OFFSET));
        $b->mov($bk, $b->k(self::ARR_BLACK << MemoryAbi::COLOR_SHIFT));
        $b->br($have);
        $b->at($isO);
        $b->mov($at, $b->addi($x, self::RCW));
        $b->mov($bk, $b->k(self::BLACK << MemoryAbi::COLOR_SHIFT));
        $b->at($have);
        $w = $b->ld($at, 0);
        $gray = $b->block();
        $b->cbr('eq', self::col($b, $w), self::GRAY, true, $gray, $test);
        $b->at($gray);
        $blk = $b->block();
        $wht = $b->block();
        $b->cbr('gt', self::rcOf($b, $w), 0, true, $blk, $wht);
        $b->at($blk);
        $b->st($b->op('orr', $b->op('and', $w, $b->k(MemoryAbi::COLOR_CLEAR_MASK)), $bk), $at, 0);
        $b->call(self::PUSH, [$s2, $x], false);
        $b->call(self::DRAIN, [$s2, $b->k(2)], false);
        $b->br($test);
        $b->at($wht);
        if (Program::$check) {
            $this->rt->checkIf($b, 'lt', self::rcOf($b, $w), $b->k(0), 'cycle collector: a count went below 0 (walk and drop disagree)');
        }
        $b->st(self::setCol($b, $w, self::WHITE), $at, 0);
        $b->call(self::KIDS, [$x, $b->k(1)], false);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /**
     * `pass()`: trial deletion over the work list (roots, purple): MarkGray, Scan, CollectWhite into the garbage
     * list (counts restored, nodes DEAD). The work list is emptied; its roots are unbuffered.
     */
    private function pass(LirBuilder $b): void
    {
        $work = $b->adr(self::WORK);
        $s1 = $b->adr(self::S1);
        $n = $b->ld($work, 8);
        foreach ([-1, 0, 1, 2] as $phase) {
            $i = $b->k(0);
            $test = $b->block();
            $body = $b->block();
            $next = $b->block();
            $done = $b->block();
            $b->at($test);
            $b->cbr('lt', $i, $n, false, $body, $done);
            $b->at($body);
            $r = self::elem($b, $work, $i);
            $w = $b->ld($r, self::RCW);
            $col = self::col($b, $w);
            if ($phase === -1) {
                // every root leaves the buffer first (a later root may be greyed through an earlier one's walk)
                $b->st($b->op('and', $w, $b->k(MemoryAbi::BUFFERED_CLEAR_MASK & ~MemoryAbi::CC_SLOT_MASK)), $r, self::RCW);
            } elseif ($phase === 0) {
                // MarkRoots: a purple root turns grey and is walked
                $mk = $b->block();
                $b->cbr('eq', $col, self::PURPLE, true, $mk, $next);
                $b->at($mk);
                $b->st(self::setCol($b, $w, self::GRAY), $r, self::RCW);
                $b->call(self::PUSH, [$s1, $r], false);
                $b->call(self::DRAIN, [$s1, $b->k(0)], false);
            } elseif ($phase === 1) {
                $b->call(self::SCAN, [$r], false);
            } else {
                $wh = $b->block();
                $b->cbr('eq', $col, self::WHITE, true, $wh, $next);
                $b->at($wh);
                $b->st(self::setCol($b, $w, self::DEAD), $r, self::RCW);
                $b->call(self::PUSH, [$b->adr(self::GARB), $r], false);
                $b->call(self::PUSH, [$s1, $r], false);
                $b->call(self::DRAIN, [$s1, $b->k(3)], false);
            }
            $b->at($next);
            $b->addi($i, 1, $i);
            $b->br($test);
            $b->at($done);
        }
        $b->st($b->k(0), $work, 8);
        // the shared arrays' counts are whole again: their colours go before anything else reads the word
        $sh = $b->adr(self::SHARED);
        $sn = $b->ld($sh, 8);
        $j = $b->k(0);
        $st = $b->block();
        $sb = $b->block();
        $sd = $b->block();
        $b->at($st);
        $b->cbr('lt', $j, $sn, false, $sb, $sd);
        $b->at($sb);
        $sa = self::elem($b, $sh, $j);
        $b->st($b->op('and', $b->ld($sa, MemoryAbi::ARRAY_RC_OFFSET), $b->k(MemoryAbi::RC_MASK)), $sa, MemoryAbi::ARRAY_RC_OFFSET);
        $b->addi($j, 1, $j);
        $b->br($st);
        $b->at($sd);
        $b->st($b->k(0), $sh, 8);
        $b->ret();
    }

    /** A drop-fn call (`$of`: another callee's) on `$p` whose destructor exception (if any) is merged into the pending word. */
    private function callDrop(LirBuilder $b, int $fn, int $p, string $of = ''): void
    {
        if ($this->rt->dtorsThrow) {
            $b->emit(new LirOp('calli', -1, [$fn, $p], 0, false, $of !== '' ? $of : ($this->rt->dropTargets !== '' ? $this->rt->dropTargets : ObjectRuntime::DROPS)));
            $threw = $b->block();
            $ok = $b->block();
            $b->chkexc($threw, $ok);
            $b->at($threw);
            // the first one is kept; a later one chains it as its previous (what the chaining itself throws is dropped)
            $e = $b->takeexc();
            $old = $this->st($b, 4);
            $first = $b->block();
            $chain = $b->block();
            $b->cbr('eq', $old, 0, true, $first, $chain);
            $b->at($first);
            $this->stSet($b, 4, $e);
            $b->br($ok);
            $b->at($chain);
            $m = $b->call(ObjectRuntime::MERGE, [$e, $old]);
            $bad = $b->block();
            $good = $b->block();
            $b->chkexc($bad, $good);
            $b->at($bad);
            $b->takeexc();
            $this->stSet($b, 4, $e);
            $b->br($ok);
            $b->at($good);
            $this->stSet($b, 4, $m);
            $b->at($ok);
        } else {
            $b->emit(new LirOp('calli', -1, [$fn, $p]));
        }
    }

    /**
     * Before the garbage is dropped (mode 1): WeakMap / WeakReference forget each object, as {@see ObjectRuntime::releaseSlow}
     * has them do for one that dies by its count.
     */
    private function forget(LirBuilder $b, int $mode, int $g): void
    {
        $this->rt->bss[ObjectRuntime::WEAK_HOOK] = 8;
        $armed = $b->block();
        $past = $b->block();
        $go = $b->block();
        $b->cbr('eq', $mode, 0, true, $past, $armed);
        $b->at($armed);
        $wh = $b->ld($b->adr(ObjectRuntime::WEAK_HOOK), 0);
        $b->cbr('eq', $wh, 0, true, $past, $go);
        $b->at($go);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $b->ld($g, 8), false, $body, $past);
        $b->at($body);
        $this->callDrop($b, $wh, self::elem($b, $g, $i), $this->rt->weakHook);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($past);
    }

    /**
     * `dropg(mode) → n`: over the garbage list — mode 0: the destructors (DTOR_ONLY, each once; 1 when any ran);
     * mode 1: every drop fn (members released; a DEAD count reaching 0 stays the collector's), then every block freed.
     */
    private function dropGarbage(LirBuilder $b): void
    {
        $mode = $b->param();
        $g = $b->adr(self::GARB);
        if ($this->rt->weakHook !== '' && NativeLib::general()) {
            $this->forget($b, $mode, $g);
        }
        $ran = $b->k(0);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $b->ld($g, 8), false, $body, $done);
        $b->at($body);
        $p = self::elem($b, $g, $i);
        $desc = $b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $fn = $b->ld($desc, MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET);
        $call = $b->block();
        $b->cbr('eq', $fn, 0, true, $next, $call);
        $b->at($call);
        $only = $b->adr(ObjectRuntime::DTOR_ONLY);
        $dt = $b->block();
        $md = $b->block();
        $b->cbr('eq', $mode, 0, true, $dt, $md);
        $b->at($dt);
        // a class with a destructor (row table word 1), not yet run
        $tab = $b->ld($desc, ClassTable::ccAt());
        $t1 = $b->block();
        $t2 = $b->block();
        $run = $b->block();
        $b->cbr('eq', $tab, 0, true, $next, $t1);
        $b->at($t1);
        $b->cbr('eq', $b->ld($tab, 8), 0, true, $next, $t2);
        $b->at($t2);
        $b->cbr('ne', $b->op('and', $b->ld($p, self::RCW), $b->k(MemoryAbi::DTOR_CALLED_MASK)), 0, true, $next, $run);
        $b->at($run);
        $b->st($b->k(1), $only, 0);
        $this->callDrop($b, $fn, $p);
        $b->st($b->k(0), $only, 0);
        $b->mov($ran, $b->k(1));
        $b->br($next);
        $b->at($md);
        $this->callDrop($b, $fn, $p);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $fin = $b->block();
        $free = $b->block();
        $b->cbr('eq', $mode, 0, true, $fin, $free);
        $b->at($free);
        $j = $b->k(0);
        $ft = $b->block();
        $fb = $b->block();
        $fn2 = $b->block();
        $fd = $b->block();
        $b->at($ft);
        $b->cbr('lt', $j, $b->ld($g, 8), false, $fb, $fd);
        $b->at($fb);
        $q = self::elem($b, $g, $j);
        $rc = self::rcOf($b, $b->ld($q, self::RCW));
        $ok = $b->block();
        $bad = $b->block();
        $b->cbr('eq', $rc, 0, true, $ok, $bad);
        $b->at($bad);
        // something still holds it: keep the shell (a leak), never a freed block a holder reads
        if (Program::$check) {
            $this->rt->checkIf($b, 'ne', $rc, $b->k(0), 'cycle collector: a garbage object is still referenced after its drop');
        }
        $b->br($fn2);
        $b->at($ok);
        $b->call(ObjectRuntime::FREE, [$q], false);
        $b->at($fn2);
        $b->addi($j, 1, $j);
        $b->br($ft);
        $b->at($fd);
        $b->ret($b->ld($g, 8));
        $b->at($fin);
        $b->ret($ran);
    }

    private function collect(LirBuilder $b): void
    {
        $go = $b->block();
        $busy = $b->block();
        $b->cbr('ne', $this->st($b, 0), 0, true, $busy, $go);
        $b->at($busy);
        $b->ret($b->k(0));
        $b->at($go);
        $this->stSet($b, 0, $b->k(1));
        $this->stSet($b, 1, $b->k(0));
        // the roots become the work list; roots added while this runs go to the next collection
        $roots = $b->adr(self::ROOTS);
        $work = $b->adr(self::WORK);
        foreach ([0, 8, 16] as $off) {
            $t = $b->ld($roots, $off);
            $b->st($b->ld($work, $off), $roots, $off);
            $b->st($t, $work, $off);
        }
        $b->st($b->k(0), $roots, 8);
        $b->call(self::PASS, [], false);
        $g = $b->adr(self::GARB);
        $ran = $b->call(self::DROP, [$b->k(0)]);
        $again = $b->block();
        $drop = $b->block();
        $b->cbr('ne', $ran, 0, true, $again, $drop);
        $b->at($again);
        // destructors ran: what they made reachable again leaves the garbage (a second trial deletion rooted at it)
        $n = $b->ld($g, 8);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $n, false, $body, $done);
        $b->at($body);
        $p = self::elem($b, $g, $i);
        $b->st(self::setCol($b, $b->ld($p, self::RCW), self::PURPLE), $p, self::RCW);
        $b->call(self::PUSH, [$work, $p], false);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $b->st($b->k(0), $g, 8);
        $b->call(self::PASS, [], false);
        $b->at($drop);
        $freed = $b->call(self::DROP, [$b->k(1)]);
        $b->st($b->k(0), $g, 8);
        $this->stSet($b, 0, $b->k(0));
        $this->stSet($b, self::ST_RUNS, $b->addi($this->st($b, self::ST_RUNS), 1));
        $this->stSet($b, self::ST_COLLECTED, $b->op('add', $this->st($b, self::ST_COLLECTED), $freed));
        $b->ret($freed);
    }

    /** php's gc_adjust_threshold after an automatic run: < 100 freed raises it by 10 000 (to 1e9), else back toward the default. */
    private function auto(LirBuilder $b): void
    {
        self::retIf($b, 'ne', $this->st($b, 0), 0);
        $go = $b->block();
        $skip = $b->block();
        $b->cbr('ne', $this->st($b, self::ST_OFF), 0, true, $skip, $go);
        $b->at($skip);
        $this->stSet($b, 1, $b->k(0));
        $b->ret();
        $b->at($go);
        $freed = $b->call(self::COLLECT, []);
        $thr = $this->st($b, self::ST_THR);
        $few = $b->block();
        $many = $b->block();
        $done = $b->block();
        $b->cbr('lt', $freed, 100, true, $few, $many);
        $b->at($few);
        $up = $b->block();
        $b->cbr('lt', $thr, 1000000000 - self::THRESHOLD, true, $up, $done);
        $b->at($up);
        $this->stSet($b, self::ST_THR, $b->addi($thr, 10000));
        $b->br($done);
        $b->at($many);
        $dn = $b->block();
        $b->cbr('ge', $thr, 10000, true, $dn, $done);
        $b->at($dn);
        $this->stSet($b, self::ST_THR, $b->addi($thr, -10000));
        $b->at($done);
        $b->ret();
    }

    private function raise(LirBuilder $b): void
    {
        $e = $this->st($b, 4);
        self::retIf($b, 'eq', $e, 0);
        $this->stSet($b, 4, $b->k(0));
        $cur = $b->takeexc();
        $alone = $b->block();
        $chain = $b->block();
        $b->cbr('eq', $cur, 0, true, $alone, $chain);
        $b->at($alone);
        $b->setexc($e);
        $b->ret();
        $b->at($chain);
        $m = $b->call(ObjectRuntime::MERGE, [$e, $cur]);
        $bad = $b->block();
        $good = $b->block();
        $b->chkexc($bad, $good);
        $b->at($bad);
        $b->ret();
        $b->at($good);
        $b->setexc($m);
        $b->ret();
    }

    private function state(LirBuilder $b): void
    {
        $i = $b->param();
        $b->ret($b->ld($b->op('add', $b->adr(self::ST), self::shl($b, $i, 3)), 0));
    }

    private function set(LirBuilder $b): void
    {
        $i = $b->param();
        $v = $b->param();
        $b->st($v, $b->op('add', $b->adr(self::ST), self::shl($b, $i, 3)), 0);
        $b->ret();
    }
}
