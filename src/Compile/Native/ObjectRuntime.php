<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Object helpers for {@see Runtime}, generated as LIR on demand. Layout and refcount
 * word are the {@see MemoryAbi} object exactly (tag word `RC_TAG_MAGIC` at -8, descriptor
 * at `OBJECT_DESCRIPTOR_OFFSET`, packed rc word at `OBJECT_RC_WORD_OFFSET`, handle word 0),
 * so prelude PHP reading an object by those offsets sees the LLVM path's shape.
 * The collector bits of the rc word belong to {@see CycleRuntime}.
 */
final class ObjectRuntime
{
    public const NEW = '__nrt_obj_new';
    public const RETAIN = '__nrt_obj_retain';
    /** `obj_handle(p)`: give `p` php's next object handle (an enum case singleton on first evaluation). */
    public const HANDLE = '__nrt_obj_handle';
    public const RELEASE = '__nrt_obj_release';
    /** The release slow path (count reached 0): destructor, members, free. The fast path above is small enough to inline. */
    public const RELEASE_SLOW = '__nrt_obj_release_slow';
    /** The weak-reference death hook word (bss): 0 until `__mc_weak_arm()` stores `__mc_weak_forget`'s address */
    public const WEAK_HOOK = 'nrt_weak_hook';
    /** `obj_free(p)`: give back `p`'s handle and block (no drop): the cycle collector's free. */
    public const FREE = '__nrt_obj_free';
    public const CID_IN = '__nrt_cid_in';
    public const FIND = '__nrt_find';
    /** `hfind(tab, mask, cid)`: the pointer beside `cid` in an open-addressed `{i64 cid, ptr}` table of mask+1 slots, 0 if absent. */
    public const HFIND = '__nrt_hfind';
    private const HMASK = 0x3FFFFFFF;
    private const HMUL = 2654435761;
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
    /** log2 of an entry's bytes: {name, line, file}, plus {object, its method's name} when the program calls `debug_backtrace` ({@see LowerExceptions::useTrace}) */
    public static int $btShift = 4;
    /** {@see EXC_SITE}'s program facts (LowerExceptions::useExceptions): the first class id past every class (the exit /
     *  destroy markers' ids are past it) and the `file` / `line` slots Exception and Error share */
    public static int $closureId = 1;
    public static int $excFileOff = -1;
    public static int $excLineOff = -1;
    /** The running context's state area (FiberRuntime), 0 = main never switched: a trace walks it, then its resumers'. */
    public const BT_CTX = 'nrt_bt_ctx';
    /** `bt_capture(obj, depth, off names, off lines, off files)`: the frames above the caller into a Throwable's trace vecs. */
    public const BT_CAPTURE = '__nrt_bt_capture';
    /** `bt_objs(obj, depth, off names, off lines)`: as {@see BT_CAPTURE}, the lines vec holding each method frame's `$this` word (0: none, or an entry its method did not write) */
    public const BT_OBJS = '__nrt_bt_objs';
    /** `exc_site(e, line, file, off file, off line)`: a Throwable an internal body built (line 0) takes the user call site's file / line. */
    public const EXC_SITE = '__nrt_exc_site';
    /** `hold_<k>(e, v)`: a frame's by-value argument `v` (k: `c` cell, `o` object, `a` array) retained into Throwable `e`'s `traceArgs` ({@see LowerExceptions::holdFrameArgs}). */
    public const HOLD = '__nrt_hold_';
    /** `px_<helper>(v, x)`: in a pad holding Throwable `x`, `<helper>(v)` (a release that may run a throwing destructor); a new exception takes `x` under it ({@see MERGE}). Answers the pad's exception. */
    public const PX = '__nrt_px';
    /** {@see HOLD}'s slot: the `traceArgs` offset Exception and Error share */
    public static int $excArgsOff = -1;
    /** Live destructible objects in creation order (freed ones zeroed), count, capacity, sweep flag. */
    public const DTORS = 'nrt_dtors';
    public const DTOR_N = 'nrt_dtor_n';
    public const DTOR_CAP = 'nrt_dtor_cap';
    public const DTOR_ONLY = 'nrt_dtor_only';
    /** Object handles (`spl_object_id`, var_dump's `#N`): [0] last handle minted, [8] free-handle stack, [16] its depth, [24] its capacity. */
    public const HANDLES = 'nrt_oh';
    /**
     * Size-class pool: `__nrt_onew<w>(desc)` allocates an object of `w` words from free list
     * `(8w + 8 + 15) / 16` of {@see POOL} (one head per {@see MemoryAbi::POOL_GRAIN} class up to
     * {@see MemoryAbi::POOL_MAX_SMALL} bytes with the tag word). A free block is linked through its descriptor
     * word; its tag word keeps `RC_TAG_MAGIC`. Free reads the class from the descriptor ({@see poolClassAt}).
     */
    public const NEW_POOLED = '__nrt_onew';
    public const POOL = 'nrt_opool';
    /** `pool_refill(idx) → p`: a fresh chunk of class `idx`, its first block returned, the rest pushed. */
    public const REFILL = '__nrt_pool_refill';
    /** `pool_quar(p, idx)` (NBE_POOL_POISON=1): fill with 0xDE, quarantine; the block evicted is checked and freed. */
    public const QUAR = '__nrt_pool_quar';
    private const QRING = 'nrt_pq';
    private const QI = 'nrt_pq_i';
    private const QN = 1024;
    private const POISON = -2387225703656530210; // 0xDEDEDEDEDEDEDEDE
    /** NBE_CHECK: the tag word of a freed object (a live one holds MemoryAbi::RC_TAG_MAGIC) */
    private const FREED = 0x7E66F4EE00000000;
    private const CHUNK = 16384;
    /**
     * The rc word of an enum case singleton (`nrt_enum_<id>`, tag word {@see MemoryAbi::ENUM_TAG_MAGIC}): immortal. A cell
     * boxing a case takes no count but dropping it releases one, so {@see releaseSlow} puts this back at 0.
     */
    public const ENUM_RC = 1 << 30;
    /** NBE_POOL_POISON=1: freed objects are poisoned and quarantined instead of reused at once (use-after-free). */
    public static bool $poison = false;
    /** NBE_OBJ_POOL=0: every object its own libc block (macOS `leaks` cannot see into a pool chunk). */
    public static bool $pool = true;

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return $name === self::NEW || $name === self::RETAIN || $name === self::HANDLE || $name === self::RELEASE || $name === self::RELEASE_SLOW || $name === self::FREE
            || $name === self::CID_IN || $name === self::FIND || $name === self::HFIND
            || $name === self::DTOR_REG || $name === self::DTOR_UNREG || $name === self::DTOR_SWEEP || $name === self::MERGE || $name === self::BT_CAPTURE || $name === self::EXC_SITE || \str_starts_with($name, self::HOLD) || \str_starts_with($name, self::PX) || $name === self::BT_OBJS
            || $name === self::REFILL || $name === self::QUAR || \str_starts_with($name, self::NEW_POOLED);
    }

    /** Pool class of an instance of `$size` bytes (plus its tag word); 0 = too big: calloc / free. */
    public static function poolClass(int $size): int
    {
        $n = $size + 8;
        return self::$pool && $n <= MemoryAbi::POOL_MAX_SMALL ? \intdiv($n + MemoryAbi::POOL_GRAIN - 1, MemoryAbi::POOL_GRAIN) : 0;
    }

    /** The allocator a `new` of an instance of `$size` bytes calls: `(desc)` for a pooled one, `(size, desc)` for {@see NEW}. */
    public static function newSym(int $size): string
    {
        return self::poolClass($size) > 0 ? self::NEW_POOLED . (string)\intdiv($size + 7, 8) : self::NEW;
    }

    /** Byte offset of the pool class in a native descriptor: one word appended after the {@see MemoryAbi} record. */
    public static function poolClassAt(): int
    {
        return ClassTable::descriptorSize();
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::NEW) {
            $this->alloc($b);
        } elseif ($name === self::HANDLE) {
            $p = $b->param();
            $this->takeHandle($b, $p);
            $b->ret();
        } elseif ($name === self::RETAIN) {
            $p = $b->param();
            $this->nullRet($b, $p);
            $this->live($b, $p, 'use of a freed object (retain)');
            $b->st($b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), 1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
            $b->ret();
        } elseif ($name === self::RELEASE) {
            $this->release($b);
        } elseif ($name === self::RELEASE_SLOW) {
            $this->releaseSlow($b);
        } elseif ($name === self::FREE) {
            $p = $b->param();
            $this->freeHandle($b, $b->ld($p, MemoryAbi::OBJECT_HANDLE_OFFSET));
            $this->freeBlock($b, $p, $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), self::poolClassAt()));
            $b->ret();
        } elseif ($name === self::DTOR_REG) {
            $this->dtorReg($b);
        } elseif ($name === self::DTOR_UNREG) {
            $this->dtorUnreg($b);
        } elseif ($name === self::DTOR_SWEEP) {
            $this->dtorSweep($b);
        } elseif ($name === self::MERGE) {
            $this->merge($b);
        } elseif ($name === self::BT_CAPTURE || $name === self::BT_OBJS) {
            $this->btCapture($b, $name === self::BT_OBJS);
        } elseif ($name === self::EXC_SITE) {
            $this->excSite($b);
        } elseif (\str_starts_with($name, self::PX)) {
            $this->px($b, \substr($name, \strlen(self::PX)));
        } elseif (\str_starts_with($name, self::HOLD)) {
            $this->hold($b, \substr($name, \strlen(self::HOLD)));
        } elseif ($name === self::REFILL) {
            $this->refill($b);
        } elseif ($name === self::QUAR) {
            $this->quarantine($b);
        } elseif (\str_starts_with($name, self::NEW_POOLED)) {
            $this->allocPooled($b, (int)\substr($name, \strlen(self::NEW_POOLED)));
        } elseif ($name === self::HFIND) {
            $this->hfind($b);
        } else {
            $this->search($b, $name === self::FIND);
        }
    }

    /** NBE_CHECK: `$p`'s tag word must be the live magic or an enum singleton's (a freed object's is FREED, or poison). */
    private function live(LirBuilder $b, int $p, string $msg): void
    {
        if (Program::$check) {
            $tag = $b->ld($p, MemoryAbi::RC_TAG_OFFSET);
            $chk = $b->block();
            $ok = $b->block();
            $b->cbr('eq', $tag, $b->k(MemoryAbi::ENUM_TAG_MAGIC), false, $ok, $chk);
            $b->at($chk);
            $this->rt->checkIf($b, 'ne', $tag, $b->k(MemoryAbi::RC_TAG_MAGIC), $msg);
            $b->br($ok);
            $b->at($ok);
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
        CycleRuntime::autoCheck($b, $this->rt);
        $base = $b->call('calloc', [$b->k(1), $b->addi($size, 8)]);
        $b->st($b->k(MemoryAbi::RC_TAG_MAGIC), $base, 0);
        $p = $b->addi($base, -MemoryAbi::RC_TAG_OFFSET);
        $b->st($desc, $p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $b->st($b->k(1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $this->takeHandle($b, $p);
        $b->ret($p);
    }

    /** php's handle into `$p`: the most recently freed one (LIFO), else the next never used. */
    private function takeHandle(LirBuilder $b, int $p): void
    {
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
        if (Program::$check) {
            $this->live($b, $p, 'use of a freed object (release)');
            $this->rt->checkIf($b, 'le', $this->rcOf($b, $b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET)), $b->k(0), 'rc underflow (object)');
        }
        $w = $b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), -1);
        $b->st($w, $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $dead = $b->block();
        $live = $b->block();
        $b->cbr('gt', $this->rcOf($b, $w), 0, true, $live, $dead);
        $b->at($live);
        // left alive and BLACK: a possible cycle root (PURPLE buffered, GREEN acyclic and DEAD skip on the colour test)
        $root = $b->block();
        $out = $b->block();
        $b->cbr('eq', $b->op('and', $w, $b->k(MemoryAbi::COLOR_MASK)), 0, true, $root, $out);
        $b->at($root);
        $b->call(CycleRuntime::ROOT, [$p], false);
        $b->at($out);
        $b->ret();
        $b->at($dead);
        $b->call(self::RELEASE_SLOW, [$p], false);
        $b->ret();
    }

    /** The count reached 0: the descriptor's drop fn, then free unless it resurrected the object. */
    private function releaseSlow(LirBuilder $b): void
    {
        $p = $b->param();
        $obj = $b->block();
        $enum = $b->block();
        $b->cbr('eq', $b->ld($p, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ENUM_TAG_MAGIC), false, $enum, $obj);
        $b->at($enum);
        $b->st($b->k(self::ENUM_RC), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $b->ret();
        $b->at($obj);
        $cw = $b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $cc = $b->block();
        $plain = $b->block();
        $b->cbr('ne', $b->op('and', $cw, $b->k(MemoryAbi::BUFFERED_MASK | MemoryAbi::COLOR_MASK)), 0, true, $cc, $plain);
        $b->at($cc);
        $owned = $b->block();
        $chkb = $b->block();
        $det = $b->block();
        $col = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $col, [$cw], MemoryAbi::COLOR_SHIFT));
        $b->cbr('eq', $b->op('and', $col, $b->k(MemoryAbi::COLOR_MASK >> MemoryAbi::COLOR_SHIFT)), MemoryAbi::COLOR_DEAD, true, $owned, $chkb);
        $b->at($owned);
        $b->ret();
        $b->at($chkb);
        $b->cbr('lt', $cw, 0, true, $det, $plain);
        $b->at($det);
        $b->call(CycleRuntime::DYING, [$p], false);
        $b->at($plain);
        if ($this->rt->weakHook !== '') {
            // a WeakMap / WeakReference forgets the object first (prelude/weak.php; the LLVM path's __mir_drop_dispatch)
            $this->rt->bss[self::WEAK_HOOK] = 8;
            $wh = $b->ld($b->adr(self::WEAK_HOOK), 0);
            $weak = $b->block();
            $past = $b->block();
            $b->cbr('eq', $wh, 0, true, $past, $weak);
            $b->at($weak);
            $b->emit(new LirOp('calli', $b->f->newVreg(), [$wh, $p], 0, false, $this->rt->weakHook));
            $b->br($past);
            $b->at($past);
        }
        $desc = $b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $fn = $b->ld($desc, MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET);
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
        $this->freeBlock($b, $p, $b->ld($desc, self::poolClassAt()));
        $b->ret();
    }

    /**
     * `onew<w>(desc)`: pop the class's free list (empty → {@see REFILL}), then the header (desc, rc 1), zeroed
     * properties and php's handle ({@see takeHandle}). A fast path by construction: {@see Inline::fastPath} inlines it
     * at every hot `new` whatever its size.
     */
    private function allocPooled(LirBuilder $b, int $words): void
    {
        $this->rt->bss[self::POOL] = 8 * MemoryAbi::POOL_CLASSES;
        $desc = $b->param();
        $idx = self::poolClass(8 * $words);
        $pool = $b->adr(self::POOL);
        $p = $b->f->newVreg();
        $b->mov($p, $b->ld($pool, 8 * $idx));
        $empty = $b->block();
        $pop = $b->block();
        $init = $b->block();
        $b->cbr('eq', $p, 0, true, $empty, $pop);
        $b->at($pop);
        $b->st($b->ld($p, 0), $pool, 8 * $idx);
        $b->br($init);
        $b->at($empty);
        $b->mov($p, $b->call(self::REFILL, [$b->k($idx)]));
        $b->at($init);
        if (Program::$check) {
            $b->st($b->k(MemoryAbi::RC_TAG_MAGIC), $p, MemoryAbi::RC_TAG_OFFSET);
        }
        $b->st($desc, $p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET);
        $b->st($b->k(1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $zero = $b->k(0);
        for ($off = MemoryAbi::OBJECT_HEADER_SIZE; $off < 8 * $words; $off += 8) {
            $b->st($zero, $p, $off);
        }
        $this->takeHandle($b, $p);
        $b->ret($p);
    }

    /**
     * {@see REFILL}: one malloc'd chunk of `CHUNK` bytes carved into blocks of `16·idx` bytes, each tagged
     * `RC_TAG_MAGIC`; the first is returned, the others pushed on the free list.
     * ponytail: chunks are never returned to libc; peak RSS is the peak of live objects per class.
     */
    private function refill(LirBuilder $b): void
    {
        $this->rt->bss[self::POOL] = 8 * MemoryAbi::POOL_CLASSES;
        $idx = $b->param();
        CycleRuntime::autoCheck($b, $this->rt);
        $bs = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $bs, [$idx], 4));
        $base = $b->call('malloc', [$b->k(self::CHUNK)]);
        $last = $b->op('sub', $b->op('add', $base, $b->k(self::CHUNK)), $bs);
        $magic = $b->k(MemoryAbi::RC_TAG_MAGIC);
        $io = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $io, [$idx], 3));
        $head = $b->op('add', $b->adr(self::POOL), $io);
        // blocks 1 … n-1 pushed in address order (a block of 512 bytes fits 32 times)
        $blk = $b->f->newVreg();
        $b->mov($blk, $b->op('add', $base, $bs));
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($test);
        $b->cbr('ls', $blk, $last, false, $body, $done);
        $b->at($body);
        $b->st($magic, $blk, 0);
        $b->st($b->ld($head, 0), $blk, 8);
        $b->st($b->addi($blk, 8), $head, 0);
        $b->op('add', $blk, $bs, $blk);
        $b->br($test);
        $b->at($done);
        $b->st($magic, $base, 0);
        $b->ret($b->addi($base, 8));
    }

    /** Give back object `p` of pool class `idx` (0 = libc): push it on its free list, or quarantine it (poison). */
    private function freeBlock(LirBuilder $b, int $p, int $idx): void
    {
        if (Program::$check) {
            $this->rt->checkIf($b, 'eq', $b->ld($p, MemoryAbi::RC_TAG_OFFSET), $b->k(self::FREED), 'double free of an object');
            $b->st($b->k(self::FREED), $p, MemoryAbi::RC_TAG_OFFSET);
        }
        $lib = $b->block();
        $pool = $b->block();
        $done = $b->block();
        $b->cbr('eq', $idx, 0, true, $lib, $pool);
        $b->at($lib);
        if (self::$poison) {
            $b->call('memset', [$p, $b->k(0xDE), $b->k(MemoryAbi::OBJECT_HEADER_SIZE)], false);
        }
        $b->call('free', [$b->addi($p, MemoryAbi::RC_TAG_OFFSET)], false);
        $b->br($done);
        $b->at($pool);
        if (self::$poison) {
            $b->call(self::QUAR, [$p, $idx], false);
        } else {
            $this->rt->bss[self::POOL] = 8 * MemoryAbi::POOL_CLASSES;
            $io = $b->f->newVreg();
            $b->emit(new LirOp('lsli', $io, [$idx], 3));
            $head = $b->op('add', $b->adr(self::POOL), $io);
            $b->st($b->ld($head, 0), $p, 0);
            $b->st($p, $head, 0);
        }
        $b->at($done);
    }

    /**
     * {@see QUAR}: `p`'s words become 0xDE…, and it takes the next slot of a {@see QN}-entry ring. The block it
     * evicts must still be all 0xDE (else something wrote through a dangling pointer: message, trap); it goes back
     * on its free list. A read through a dangling pointer meets a 0xDE… descriptor or count and faults.
     */
    private function quarantine(LirBuilder $b): void
    {
        $this->rt->bss[self::POOL] = 8 * MemoryAbi::POOL_CLASSES;
        $this->rt->bss[self::QRING] = 16 * self::QN;
        $this->rt->bss[self::QI] = 8;
        $msg = "NBE POOL POISON: write to a freed object\n";
        $this->rt->data['nrt_pq_msg'] = $msg;
        $p = $b->param();
        $idx = $b->param();
        $bytes = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $bytes, [$idx], 4));
        $b->call('memset', [$p, $b->k(0xDE), $b->addi($bytes, -8)], false);
        $ia = $b->adr(self::QI);
        $i = $b->ld($ia, 0);
        $eo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $eo, [$i], 4));
        $ent = $b->op('add', $b->adr(self::QRING), $eo);
        $old = $b->ld($ent, 0);
        $oidx = $b->ld($ent, 8);
        $b->st($p, $ent, 0);
        $b->st($idx, $ent, 8);
        $ni = $b->f->newVreg();
        $b->emit(new LirOp('andi', $ni, [$b->addi($i, 1)], self::QN - 1));
        $b->st($ni, $ia, 0);
        $chk = $b->block();
        $done = $b->block();
        $b->cbr('eq', $old, 0, true, $done, $chk);
        $b->at($chk);
        $ob = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $ob, [$oidx], 4));
        $end = $b->op('add', $old, $b->addi($ob, -8));
        $w = $b->f->newVreg();
        $b->mov($w, $old);
        $poison = $b->k(self::POISON);
        $test = $b->block();
        $body = $b->block();
        $next = $b->block();
        $bad = $b->block();
        $push = $b->block();
        $b->at($test);
        $b->cbr('lo', $w, $end, false, $body, $push);
        $b->at($body);
        $b->cbr('eq', $b->ld($w, 0), $poison, false, $next, $bad);
        $b->at($next);
        $b->addi($w, 8, $w);
        $b->br($test);
        $b->at($bad);
        $b->call('write', [$b->k(2), $b->adr('nrt_pq_msg'), $b->k(\strlen($msg))], false);
        $b->trap();
        $b->at($push);
        $po = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $po, [$oidx], 3));
        $head = $b->op('add', $b->adr(self::POOL), $po);
        $b->st($b->ld($head, 0), $old, 0);
        $b->st($old, $head, 0);
        $b->at($done);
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
     * {@see BT_CAPTURE}: entries depth-1 … the running context's lowest, then each resumer's below the call that switched
     * (innermost first, at most BT_CAP) become a vec of frame names (immortal literals) and a vec of call lines, replacing
     * the object's `traceNames` / `traceLines`. php shows a fiber's frames on top of its current resumer's.
     */
    private function btCapture(LirBuilder $b, bool $objs): void
    {
        $o = $b->param();
        $d = $b->param();
        $offN = $b->param();
        $offL = $b->param();
        $offF = $objs ? -1 : $b->param();
        $this->rt->bss[self::BT_CTX] = 8;
        $cur = $b->ld($b->adr(self::BT_CTX), 0);
        // pass 1: the frame count over the segments (the running context's, then each resumer's)
        $n = $b->f->newVreg();
        $b->mov($n, $b->k(0));
        $c = $b->f->newVreg();
        $b->mov($c, $cur);
        $top = $b->f->newVreg();
        $b->mov($top, $d);
        $l1 = $b->block();
        $counted = $b->block();
        $b->br($l1);
        $b->at($l1);
        $seg = $b->op('sub', $top, $this->segLo($b, $c));
        $pos = $b->block();
        $after = $b->block();
        $b->cbr('gt', $seg, 0, true, $pos, $after);
        $b->at($pos);
        $b->op('add', $n, $seg, $n);
        $b->br($after);
        $b->at($after);
        $this->nextSeg($b, $c, $top, $l1, $counted);
        $b->at($counted);
        $cap = $b->block();
        $go = $b->block();
        $b->cbr('gt', $n, $b->k(self::BT_CAP), false, $cap, $go);
        $b->at($cap);
        $b->mov($n, $b->k(self::BT_CAP));
        $b->br($go);
        $b->at($go);
        $names = $b->call(ArrayRuntime::ALLOC, [$n, $b->k(0)]);
        $lines = $b->call(ArrayRuntime::ALLOC, [$n, $b->k(0)]);
        $files = $objs ? -1 : $b->call(ArrayRuntime::ALLOC, [$n, $b->k(0)]);
        // pass 2: the entries, innermost first; the running context's from the ring, a resumer's from its park buffer
        // (its entry below the base from its state area)
        $ring = $b->adr(self::BT);
        $i = $b->f->newVreg();
        $b->mov($i, $b->k(0));
        $b->mov($c, $cur);
        $b->mov($top, $d);
        $first = $b->f->newVreg();
        $b->mov($first, $b->k(1));
        $l2 = $b->block();
        $done = $b->block();
        $b->br($l2);
        $b->at($l2);
        $lo = $this->segLo($b, $c);
        $j = $b->f->newVreg();
        $b->mov($j, $b->addi($top, -1));
        $l3 = $b->block();
        $room = $b->block();
        $pick = $b->block();
        $fromRing = $b->block();
        $parked = $b->block();
        $below = $b->block();
        $inBuf = $b->block();
        $store = $b->block();
        $segEnd = $b->block();
        $b->br($l3);
        $b->at($l3);
        $b->cbr('lt', $j, $lo, false, $segEnd, $room);
        $b->at($room);
        $b->cbr('ge', $i, $n, false, $done, $pick);
        $b->at($pick);
        $ent = $b->f->newVreg();
        $b->cbr('ne', $first, 0, true, $fromRing, $parked);
        $b->at($fromRing);
        $m = $b->f->newVreg();
        $b->emit(new LirOp('andi', $m, [$j], self::BT_CAP - 1));
        $mo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $mo, [$m], self::$btShift));
        $b->op('add', $ring, $mo, $ent);
        $b->br($store);
        $b->at($parked);
        $base = $b->ld($c, 40);
        $b->cbr('eq', $j, $b->addi($base, -1), false, $below, $inBuf);
        $b->at($below);
        $b->mov($ent, $b->addi($c, FiberRuntime::BASE_ENT));
        $b->br($store);
        $b->at($inBuf);
        $bo = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $bo, [$b->op('sub', $j, $base)], self::$btShift));
        $b->op('add', $b->ld($c, 72), $bo, $ent);
        $b->br($store);
        $b->at($store);
        $io = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $io, [$i], 3));
        $b->st($b->ld($ent, 0), $b->op('add', $names, $io), MemoryAbi::ARRAY_HEADER_SIZE);
        if ($objs) {
            // the object entry is the frame's while its method's name still stands beside it (literals are content-named)
            $w = $b->f->newVreg();
            $b->mov($w, $b->ld($ent, 24));
            $stale = $b->block();
            $put = $b->block();
            $b->cbr('eq', $b->ld($ent, 32), $b->ld($ent, 0), false, $put, $stale);
            $b->at($stale);
            $b->mov($w, $b->k(0));
            $b->br($put);
            $b->at($put);
            $b->st($w, $b->op('add', $lines, $io), MemoryAbi::ARRAY_HEADER_SIZE);
        } else {
            $b->st($b->ld($ent, 8), $b->op('add', $lines, $io), MemoryAbi::ARRAY_HEADER_SIZE);
            $b->st($b->ld($ent, 16), $b->op('add', $files, $io), MemoryAbi::ARRAY_HEADER_SIZE);
        }
        $b->addi($i, 1, $i);
        $b->addi($j, -1, $j);
        $b->br($l3);
        $b->at($segEnd);
        $b->mov($first, $b->k(0));
        $this->nextSeg($b, $c, $top, $l2, $done);
        $b->at($done);
        $vecs = [[$names, $offN, MemoryAbi::ARRAY_ELEM_HINT_STR], [$lines, $offL, MemoryAbi::ARRAY_ELEM_HINT_INT]];
        if (!$objs) {
            $vecs[] = [$files, $offF, MemoryAbi::ARRAY_ELEM_HINT_STR];
        }
        foreach ($vecs as [$a, $off, $hint]) {
            $b->st($i, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
            $b->st($i, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
            $fl = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(~MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $b->st($b->op('orr', $fl, $b->k($hint)), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
            $at = $b->op('add', $o, $off);
            $b->call(ArrayRuntime::RELEASE, [$b->ld($at, 0)], false);
            $b->st($a, $at, 0);
        }
        $b->ret();
    }

    /** The lowest entry of context `c`'s segment: 0 for main (no context, or one without a resumer), else its base - 1 (the entry the fiber's entry hop named). */
    private function segLo(LirBuilder $b, int $c): int
    {
        $lo = $b->f->newVreg();
        $b->mov($lo, $b->k(0));
        $has = $b->block();
        $fib = $b->block();
        $done = $b->block();
        $b->cbr('eq', $c, 0, true, $done, $has);
        $b->at($has);
        $b->cbr('eq', $b->ld($c, FiberRuntime::RESUMER), 0, true, $done, $fib);
        $b->at($fib);
        $b->mov($lo, $b->addi($b->ld($c, 40), -1));
        $b->br($done);
        $b->at($done);
        return $lo;
    }

    /** On to `c`'s resumer (its frames below its top entry, the call that switched: the fiber's base entry stands for it), or `$end`. */
    private function nextSeg(LirBuilder $b, int $c, int $top, LirBlock $loop, LirBlock $end): void
    {
        $has = $b->block();
        $more = $b->block();
        $b->cbr('eq', $c, 0, true, $end, $has);
        $b->at($has);
        $r = $b->ld($c, FiberRuntime::RESUMER);
        $b->cbr('eq', $r, 0, true, $end, $more);
        $b->at($more);
        $b->mov($top, $b->addi($b->ld($r, 56), -1));
        $b->mov($c, $r);
        $b->br($loop);
    }

    /**
     * {@see EXC_SITE}`(e, line, file)`: a Throwable (not an exit / destroy marker: a class id past every class's) whose
     * line is 0 (an internal body built it) → the given file and line. The test lives here, not in each call site's pad.
     */
    private function excSite(LirBuilder $b): void
    {
        $e = $b->param();
        $line = $b->param();
        $file = $b->param();
        $fix = $b->block();
        $skip = $b->block();
        $thr = $b->block();
        $cid = $b->ld($b->ld($e, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $b->cbr('gt', $cid, self::$closureId, true, $skip, $thr);
        $b->at($thr);
        $b->cbr('eq', $b->ld($e, self::$excLineOff), 0, true, $fix, $skip);
        $b->at($fix);
        $b->st($line, $e, self::$excLineOff);
        $b->st($file, $e, self::$excFileOff);
        $b->br($skip);
        $b->at($skip);
        $b->ret();
    }

    /**
     * {@see HOLD}`<k>(e, v)`: a Throwable `e` (not an exit / destroy marker) holds argument `v` (`$k`: `c` a cell, `o` an
     * object, `a` an array; a null object / the empty array holds nothing) in its `traceArgs`, as each pad did inline.
     */
    private function hold(LirBuilder $b, string $k): void
    {
        $e = $b->param();
        $v = $b->param();
        $skip = $b->block();
        $go = $b->block();
        $cid = $b->ld($b->ld($e, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $b->cbr('gt', $cid, self::$closureId, true, $skip, $go);
        $b->at($go);
        if ($k === 'c') {
            $rc = $b->block();
            $add = $b->block();
            $b->cbr('hs', $v, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR)), false, $rc, $add);
            $b->at($rc);
            $b->call(CellRuntime::RETAIN, [$v], false);
            $b->br($add);
            $b->at($add);
            $c = $v;
        } else {
            $add = $b->block();
            $b->cbr('eq', $v, 0, true, $skip, $add);
            $b->at($add);
            $b->call($k === 'o' ? self::RETAIN : ArrayRuntime::RETAIN, [$v], false);
            $c = $b->op('orr', $b->op('and', $v, $b->k(MemoryAbi::CELL_PAYLOAD_MASK)),
                $b->k(MemoryAbi::cellHeader($k === 'o' ? MemoryAbi::CELL_TAG_OBJ : MemoryAbi::CELL_TAG_ARRAY)));
        }
        $arr = $b->call(ArrayRuntime::APPEND, [$b->ld($e, self::$excArgsOff), $c]);
        $fl = $b->op('and', $b->ld($arr, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(~MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $b->st($b->op('orr', $fl, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)), $arr, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->st($arr, $e, self::$excArgsOff);
        $b->br($skip);
        $b->at($skip);
        $b->ret();
    }

    /** {@see PX}`<sym>(v, x)`: `<sym>(v)`, then a pending exception merged over `x` ({@see LowerExceptions::mergeExc}'s sequence, once). */
    private function px(LirBuilder $b, string $sym): void
    {
        $v = $b->param();
        $x = $b->param();
        $b->call($sym, [$v], false);
        $m = $b->block();
        $done = $b->block();
        $b->chkexc($m, $done);
        $b->at($m);
        $b->ret($b->call(self::MERGE, [$b->takeexc(), $x]));
        $b->at($done);
        $b->ret($x);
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
    private function hfind(LirBuilder $b): void
    {
        $tab = $b->param();
        $mask = $b->param();
        $cid = $b->param();
        $hi = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $hi, [$cid], 29));
        $low = $b->op('and', $b->op('eor', $cid, $hi), $b->k(self::HMASK));
        $mixed = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $mixed, [$b->op('mul', $low, $b->k(self::HMUL))], 24));
        $i = $b->op('and', $mixed, $mask);
        $test = $b->block();
        $hit = $b->block();
        $ne = $b->block();
        $next = $b->block();
        $miss = $b->block();
        $b->at($test);
        $off = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $off, [$i], 4));
        $at = $b->op('add', $tab, $off);
        $v = $b->ld($at, 0);
        $b->cbr('eq', $v, $cid, false, $hit, $ne);
        $b->at($hit);
        $b->ret($b->ld($at, 8));
        $b->at($ne);
        $b->cbr('eq', $v, $b->k(0), false, $miss, $next);
        $b->at($next);
        $b->op('and', $b->addi($i, 1), $mask, $i);
        $b->br($test);
        $b->at($miss);
        $b->ret($b->k(0));
    }

    /** The slot {@see hfind} probes first. Class ids of like-named classes are near each other, so they are multiplied apart; 30 bits x 32 bits cannot overflow. */
    public static function hslot(int $cid, int $mask): int
    {
        return (((($cid ^ ($cid >> 29)) & self::HMASK) * self::HMUL) >> 24) & $mask;
    }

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
