<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Object helpers for {@see Runtime}, generated as LIR on demand. Layout and refcount
 * word are the {@see MemoryAbi} object exactly (tag word `RC_TAG_MAGIC` at -8, descriptor
 * at `OBJECT_DESCRIPTOR_OFFSET`, packed rc word at `OBJECT_RC_WORD_OFFSET`, handle word 0),
 * so prelude PHP reading an object by those offsets sees the LLVM path's shape.
 * The collector bits of the rc word are never set and never cleared (no cycle collector).
 */
final class ObjectRuntime
{
    public const NEW = '__nrt_obj_new';
    public const RETAIN = '__nrt_obj_retain';
    public const RELEASE = '__nrt_obj_release';
    /** The release slow path (count reached 0): destructor, members, free. The fast path above is small enough to inline. */
    public const RELEASE_SLOW = '__nrt_obj_release_slow';
    public const CID_IN = '__nrt_cid_in';
    public const FIND = '__nrt_find';
    public const DTOR_REG = '__nrt_dtor_reg';
    public const DTOR_UNREG = '__nrt_dtor_unreg';
    public const DTOR_SWEEP = '__nrt_dtor_sweep';
    /** `exc_merge(new, old) → new`: `old` (or 0) becomes `new`'s deepest `previous`; the caller's +1 on `old` is consumed. */
    public const MERGE = '__nrt_exc_merge';
    /** Placeholder target list of a drop-fn `calli`, replaced by {@see Runtime::setDropTargets} once the classes are known. */
    public const DROPS = '@drops';
    /** Trace shadow stack ({@see LowerExceptions::useTrace}): {name, line} entries, the next callee's index. */
    public const BT = 'nrt_bt';
    public const BT_DEPTH = 'nrt_bt_depth';
    public const BT_CAP = 4096;
    /** `bt_capture(obj, depth, off names, off lines)`: the frames above the caller into a Throwable's trace vecs. */
    public const BT_CAPTURE = '__nrt_bt_capture';
    /** Live destructible objects in creation order (freed ones zeroed), count, capacity, sweep flag. */
    public const DTORS = 'nrt_dtors';
    public const DTOR_N = 'nrt_dtor_n';
    public const DTOR_CAP = 'nrt_dtor_cap';
    public const DTOR_ONLY = 'nrt_dtor_only';
    /** Object handles (`spl_object_id`, var_dump's `#N`): [0] last handle minted, [8] free-handle stack, [16] its depth, [24] its capacity. */
    public const HANDLES = 'nrt_oh';

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return $name === self::NEW || $name === self::RETAIN || $name === self::RELEASE || $name === self::RELEASE_SLOW
            || $name === self::CID_IN || $name === self::FIND
            || $name === self::DTOR_REG || $name === self::DTOR_UNREG || $name === self::DTOR_SWEEP || $name === self::MERGE || $name === self::BT_CAPTURE;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::NEW) {
            $this->alloc($b);
        } elseif ($name === self::RETAIN) {
            $p = $b->param();
            $this->nullRet($b, $p);
            $b->st($b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), 1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
            $b->ret();
        } elseif ($name === self::RELEASE) {
            $this->release($b);
        } elseif ($name === self::RELEASE_SLOW) {
            $this->releaseSlow($b);
        } elseif ($name === self::DTOR_REG) {
            $this->dtorReg($b);
        } elseif ($name === self::DTOR_UNREG) {
            $this->dtorUnreg($b);
        } elseif ($name === self::DTOR_SWEEP) {
            $this->dtorSweep($b);
        } elseif ($name === self::MERGE) {
            $this->merge($b);
        } elseif ($name === self::BT_CAPTURE) {
            $this->btCapture($b);
        } else {
            $this->search($b, $name === self::FIND);
        }
    }

    private function nullRet(LirBuilder $b, int $p): void
    {
        $z = $b->block();
        $go = $b->block();
        $b->cbr('eq', $p, 0, true, $z, $go);
        $b->at($z);
        $b->ret();
        $b->at($go);
    }

    /** `obj_new(size, desc)`: zeroed block + tag word; desc, rc 1, and php's handle: the most recently freed one, else the next. */
    private function alloc(LirBuilder $b): void
    {
        $size = $b->param();
        $desc = $b->param();
        $base = $b->call('calloc', [$b->k(1), $b->addi($size, 8)]);
        $b->st($b->k(MemoryAbi::RC_TAG_MAGIC), $base, 0);
        $p = $b->addi($base, -MemoryAbi::RC_TAG_OFFSET);
        $b->st($desc, $p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $b->st($b->k(1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $this->rt->bss[self::HANDLES] = 32;
        $hs = $b->adr(self::HANDLES);
        $n = $b->ld($hs, 16);
        $h = $b->f->newVreg();
        $reuse = $b->block();
        $mint = $b->block();
        $done = $b->block();
        $b->cbr('gt', $n, 0, true, $reuse, $mint);
        $b->at($reuse);
        $n1 = $b->addi($n, -1);
        $b->st($n1, $hs, 16);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$n1], 3));
        $b->mov($h, $b->ld($b->op('add', $b->ld($hs, 8), $off), 0));
        $b->br($done);
        $b->at($mint);
        $b->mov($h, $b->addi($b->ld($hs, 0), 1));
        $b->st($h, $hs, 0);
        $b->at($done);
        $b->st($h, $p, MemoryAbi::OBJECT_HANDLE_OFFSET);
        $b->ret($p);
    }

    /** The low field of an rc word, sign-extended (`RC_SIGN_SHIFT`). */
    private function rcOf(LirBuilder $b, int $w): int
    {
        $s = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $s, [$w], MemoryAbi::RC_SIGN_SHIFT));
        $r = $b->f->newVreg();
        $b->emit(new LirOp('asri', $r, [$s], MemoryAbi::RC_SIGN_SHIFT));
        return $r;
    }

    /**
     * `__mir_rc_release` minus the collector: rc − 1; at ≤ 0 the descriptor's drop fn runs
     * (destructor, then the members), and the block is freed unless the drop resurrected it.
     */
    private function release(LirBuilder $b): void
    {
        $p = $b->param();
        $this->nullRet($b, $p);
        $w = $b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), -1);
        $b->st($w, $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $dead = $b->block();
        $live = $b->block();
        $b->cbr('gt', $this->rcOf($b, $w), 0, true, $live, $dead);
        $b->at($live);
        $b->ret();
        $b->at($dead);
        $b->call(self::RELEASE_SLOW, [$p], false);
        $b->ret();
    }

    /** The count reached 0: the descriptor's drop fn, then free unless it resurrected the object. */
    private function releaseSlow(LirBuilder $b): void
    {
        $p = $b->param();
        $fn = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET);
        $drop = $b->block();
        $free = $b->block();
        $b->cbr('eq', $fn, 0, true, $free, $drop);
        $b->at($drop);
        if ($this->rt->dtorsThrow) {
            // The drop (a destructor) runs with x28 clear; what was pending before is put back, or becomes
            // the deepest `previous` of what the destructor threw (php's zend_objects_destroy_object).
            $save = $b->takeexc();
            $b->emit(new LirOp('calli', -1, [$fn, $p], 0, false, $this->rt->dropTargets !== '' ? $this->rt->dropTargets : self::DROPS));
            $threw = $b->block();
            $ok = $b->block();
            $join = $b->block();
            $b->chkexc($threw, $ok);
            $b->at($threw);
            $b->setexc($b->call(self::MERGE, [$b->takeexc(), $save]));
            $b->br($join);
            $b->at($ok);
            $b->emit(new LirOp('setexc', -1, [$save], 0, false, '', 'r'));
            $b->at($join);
        } else {
            $b->emit(new LirOp('calli', -1, [$fn, $p]));
        }
        $back = $b->block();
        $b->cbr('gt', $this->rcOf($b, $b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET)), 0, true, $back, $free);
        $b->at($back);
        $b->ret();
        $b->at($free);
        $this->freeHandle($b, $b->ld($p, MemoryAbi::OBJECT_HANDLE_OFFSET));
        $b->call('free', [$b->addi($p, MemoryAbi::RC_TAG_OFFSET)], false);
        $b->ret();
    }

    /** Push handle `$h` on the free-handle stack (doubling it through realloc). */
    private function freeHandle(LirBuilder $b, int $h): void
    {
        $this->rt->bss[self::HANDLES] = 32;
        $hs = $b->adr(self::HANDLES);
        $n = $b->ld($hs, 16);
        $cap = $b->ld($hs, 24);
        $grow = $b->block();
        $push = $b->block();
        $b->cbr('ge', $n, $cap, false, $grow, $push);
        $b->at($grow);
        $nc = $b->addi($b->op('add', $cap, $cap), 16);
        $b->st($nc, $hs, 24);
        $sz = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $sz, [$nc], 3));
        $b->st($b->call('realloc', [$b->ld($hs, 8), $sz]), $hs, 8);
        $b->at($push);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$n], 3));
        $b->st($h, $b->op('add', $b->ld($hs, 8), $off), 0);
        $b->st($b->addi($n, 1), $hs, 16);
    }

    private function registry(): void
    {
        $this->rt->bss[self::DTORS] = 8;
        $this->rt->bss[self::DTOR_N] = 8;
        $this->rt->bss[self::DTOR_CAP] = 8;
        $this->rt->bss[self::DTOR_ONLY] = 8;
    }

    /**
     * Append a new destructible object (`__mir_dtor_reg`). A full array is first compacted
     * (the zeroed slots of destroyed objects squeezed out, order kept); it doubles through
     * realloc only when that frees less than half.
     */
    private function dtorReg(LirBuilder $b): void
    {
        $this->registry();
        $p = $b->param();
        $na = $b->adr(self::DTOR_N);
        $ca = $b->adr(self::DTOR_CAP);
        $ta = $b->adr(self::DTORS);
        $n = $b->f->newVreg();
        $b->mov($n, $b->ld($na, 0));
        $cap = $b->ld($ca, 0);
        $full = $b->block();
        $grow = $b->block();
        $put = $b->block();
        $b->cbr('lt', $n, $cap, false, $put, $full);
        $b->at($full);
        $t = $b->ld($ta, 0);
        $i = $b->k(0);
        $j = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $keep = $b->block();
        $step = $b->block();
        $after = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $n, false, $body, $after);
        $b->at($body);
        $io = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $io, [$i], 3));
        $v = $b->ld($b->op('add', $t, $io), 0);
        $b->cbr('eq', $v, 0, true, $step, $keep);
        $b->at($keep);
        $jo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $jo, [$j], 3));
        $b->st($v, $b->op('add', $t, $jo), 0);
        $b->addi($j, 1, $j);
        $b->at($step);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($after);
        $b->mov($n, $j);
        $b->st($j, $na, 0);
        $b->cbr('lt', $b->op('add', $j, $j), $cap, false, $put, $grow);
        $b->at($grow);
        $nc = $b->op('add', $b->op('add', $cap, $cap), $b->k(16));
        $bytes = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $bytes, [$nc], 3));
        $b->st($b->call('realloc', [$b->ld($ta, 0), $bytes]), $ta, 0);
        $b->st($nc, $ca, 0);
        $b->at($put);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$n], 3));
        $b->st($p, $b->op('add', $b->ld($ta, 0), $off), 0);
        $b->st($b->addi($n, 1), $na, 0);
        $b->ret();
    }

    /**
     * Forget a destroyed object: its slot, scanned from the newest, is zeroed, and trailing
     * zeros are popped. ponytail: linear scan; the handle word becomes the index when a
     * handle allocator exists.
     */
    private function dtorUnreg(LirBuilder $b): void
    {
        $this->registry();
        $p = $b->param();
        $na = $b->adr(self::DTOR_N);
        $t = $b->ld($b->adr(self::DTORS), 0);
        $n = $b->ld($na, 0);
        $i = $b->f->newVreg();
        $b->mov($i, $n);
        $test = $b->block();
        $body = $b->block();
        $hit = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('gt', $i, 0, true, $body, $done);
        $b->at($body);
        $b->addi($i, -1, $i);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$i], 3));
        $at = $b->op('add', $t, $off);
        $b->cbr('eq', $b->ld($at, 0), $p, false, $hit, $test);
        $b->at($hit);
        $b->st($b->k(0), $at, 0);
        $pop = $b->block();
        $popTest = $b->block();
        $b->at($popTest);
        $m = $b->ld($na, 0);
        $chk = $b->block();
        $b->cbr('gt', $m, 0, true, $chk, $done);
        $b->at($chk);
        $lo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $lo, [$m], 3));
        $b->cbr('eq', $b->ld($b->op('add', $t, $lo), -8), 0, true, $pop, $done);
        $b->at($pop);
        $b->st($b->addi($m, -1), $na, 0);
        $b->br($popTest);
        $b->at($done);
        $b->ret();
    }

    /**
     * php's shutdown pass over objects still alive (`zend_call_destructors`, here in creation
     * order): each one's drop fn runs in destructor-only mode — the destructor once, no member
     * release, no free.
     */
    private function dtorSweep(LirBuilder $b): void
    {
        $this->registry();
        $b->st($b->k(1), $b->adr(self::DTOR_ONLY), 0);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $call = $b->block();
        $next = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $b->ld($b->adr(self::DTOR_N), 0), false, $body, $done);
        $b->at($body);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$i], 3));
        $p = $b->ld($b->op('add', $b->ld($b->adr(self::DTORS), 0), $off), 0);
        $b->cbr('eq', $p, 0, true, $next, $call);
        $b->at($call);
        $fn = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET);
        if ($this->rt->dtorsThrow) {
            // A destructor that throws at shutdown ends the sweep (php bails out: the rest never run).
            $b->emit(new LirOp('calli', -1, [$fn, $p], 0, false, $this->rt->dropTargets !== '' ? $this->rt->dropTargets : self::DROPS));
            $stop = $b->block();
            $b->chkexc($stop, $next);
            $b->at($stop);
            $b->ret();
        } else {
            $b->emit(new LirOp('calli', -1, [$fn, $p]));
        }
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $b->ret();
    }

    /**
     * {@see BT_CAPTURE}: entries depth-1 … 0 (innermost first, at most BT_CAP) become a vec of frame names
     * (immortal literals) and a vec of call lines, replacing the object's `traceNames` / `traceLines`.
     */
    private function btCapture(LirBuilder $b): void
    {
        $o = $b->param();
        $d = $b->param();
        $offN = $b->param();
        $offL = $b->param();
        $n = $b->f->newVreg();
        $b->mov($n, $d);
        $cap = $b->block();
        $go = $b->block();
        $b->cbr('gt', $n, $b->k(self::BT_CAP), false, $cap, $go);
        $b->at($cap);
        $b->mov($n, $b->k(self::BT_CAP));
        $b->at($go);
        $names = $b->call(ArrayRuntime::ALLOC, [$n, $b->k(0)]);
        $lines = $b->call(ArrayRuntime::ALLOC, [$n, $b->k(0)]);
        $base = $b->adr(self::BT);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('lt', $i, $n, false, $body, $done);
        $b->at($body);
        $j = $b->f->newVreg();
        $b->emit(new LirOp('andi', $j, [$b->addi($b->op('sub', $d, $i), -1)], self::BT_CAP - 1));
        $jo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $jo, [$j], 4));
        $ent = $b->op('add', $base, $jo);
        $io = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $io, [$i], 3));
        $b->st($b->ld($ent, 0), $b->op('add', $names, $io), MemoryAbi::ARRAY_HEADER_SIZE);
        $b->st($b->ld($ent, 8), $b->op('add', $lines, $io), MemoryAbi::ARRAY_HEADER_SIZE);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        foreach ([[$names, $offN, MemoryAbi::ARRAY_ELEM_HINT_STR], [$lines, $offL, MemoryAbi::ARRAY_ELEM_HINT_INT]] as [$a, $off, $hint]) {
            $b->st($n, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
            $b->st($n, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
            $fl = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(~MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $b->st($b->op('orr', $fl, $b->k($hint)), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
            $at = $b->op('add', $o, $off);
            $b->call(ArrayRuntime::RELEASE, [$b->ld($at, 0)], false);
            $b->st($a, $at, 0);
        }
        $b->ret();
    }

    /** {@see MERGE}: the prelude `__mc_finally_chain` links `old` under `new` (it keeps its own count). */
    private function merge(LirBuilder $b): void
    {
        $new = $b->param();
        $old = $b->param();
        $none = $b->block();
        $chain = $b->block();
        $b->cbr('eq', $old, 0, true, $none, $chain);
        $b->at($none);
        $b->ret($new);
        $b->at($chain);
        $b->call(Lower::symbol('__mc_finally_chain'), [$new, $old], false);
        $b->call(self::RELEASE, [$old], false);
        $b->ret($new);
    }

    /**
     * Binary search of a sorted table: `cid_in(cid, tab, n)` over `n` i64 class ids → 1 / 0;
     * `find(tab, n, cid)` over `n` rows `{i64 cid, ptr fn}` → fn / 0.
     */
    private function search(LirBuilder $b, bool $rows): void
    {
        if ($rows) {
            $tab = $b->param();
            $n = $b->param();
            $cid = $b->param();
        } else {
            $cid = $b->param();
            $tab = $b->param();
            $n = $b->param();
        }
        $lo = $b->k(0);
        $hi = $b->f->newVreg();
        $b->mov($hi, $n);
        $test = $b->block();
        $body = $b->block();
        $hit = $b->block();
        $ne = $b->block();
        $less = $b->block();
        $more = $b->block();
        $miss = $b->block();
        $b->at($test);
        $b->cbr('lt', $lo, $hi, false, $body, $miss);
        $b->at($body);
        $mid = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $mid, [$b->op('add', $lo, $hi)], 1));
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$mid], $rows ? 4 : 3));
        $at = $b->op('add', $tab, $off);
        $v = $b->ld($at, 0);
        $b->cbr('eq', $v, $cid, false, $hit, $ne);
        $b->at($hit);
        $b->ret($rows ? $b->ld($at, 8) : $b->k(1));
        $b->at($ne);
        $b->cbr('lt', $v, $cid, false, $less, $more);
        $b->at($less);
        $b->addi($mid, 1, $lo);
        $b->br($test);
        $b->at($more);
        $b->mov($hi, $mid);
        $b->br($test);
        $b->at($miss);
        $b->ret($b->k(0));
    }
}
