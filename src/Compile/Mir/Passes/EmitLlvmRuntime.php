<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Type;

trait EmitLlvmRuntime
{
    /**
     * Size-classed small-object pool (see {@see \Compile\MemoryAbi::POOL_GRAIN}
     * for the shape and the ⚠ that goes with it). Three entry points:
     *
     *  - `@__mir_pool_alloc(n)` — a block of `n` bytes, from a class free list
     *    or carved out of a span; `n > POOL_MAX_SMALL` falls through to malloc.
     *  - `@__mir_pool_free(p)` — back to its class list, or to libc `free` when
     *    `p` is not one of ours.
     *  - `@__mir_pool_size(p)` — the block's class size, or 0 when `p` is not
     *    pooled. Only `__mir_realloc_tagged` needs it, and only because libc
     *    `realloc` on a pooled block would corrupt the heap.
     *
     * Everything is `linkonce_odr`, pools INCLUDED — the string pool's ODR
     * lesson (alloc draining one head while reclaim fills another) applies
     * verbatim, and here the failure would be an abort rather than a leak.
     */
    private function poolRuntime(): string
    {
        if (!\Compile\Debug::$pool) { return ''; }
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['free']   = 'declare void @free(ptr)';
        $this->libcExtra['mmap']   = 'declare ptr @mmap(ptr, i64, i32, i32, i32, i64)';
        $grain  = (string)\Compile\MemoryAbi::POOL_GRAIN;
        $maxSm  = (string)\Compile\MemoryAbi::POOL_MAX_SMALL;
        $nCls   = (string)\Compile\MemoryAbi::POOL_CLASSES;
        $span   = (string)\Compile\MemoryAbi::POOL_SPAN_SIZE;
        $spanHd = (string)\Compile\MemoryAbi::POOL_SPAN_HEADER;
        $region = (string)\Compile\MemoryAbi::POOL_REGION_BYTES;
        $mask   = (string)(-\Compile\MemoryAbi::POOL_SPAN_SIZE);   // ~(SPAN-1)
        $shift  = 4;                                               // log2(GRAIN)
        // MAP_PRIVATE|MAP_ANON — the constant differs between the hosts, same
        // pair the fiber stack allocator uses.
        $mflags = \Manticore\is_darwin() ? 0x1002 : 0x22;

        // base/top bracket the reserved range; both 0 until the first alloc, so
        // an uninitialised (or failed) pool answers "not mine" for every pointer
        // and the whole thing degrades to plain malloc/free.
        $out  = "@__mir_pool_base = linkonce_odr global i64 0\n";
        $out .= "@__mir_pool_top = linkonce_odr global i64 0\n";
        $out .= "@__mir_pool_next = linkonce_odr global i64 0\n";
        $out .= "@__mir_pool_ready = linkonce_odr global i64 0\n";
        $out .= "@__mir_pool_list = linkonce_odr global [" . $nCls . " x ptr] zeroinitializer\n";
        $out .= "@__mir_pool_cur = linkonce_odr global [" . $nCls . " x i64] zeroinitializer\n";
        $out .= "@__mir_pool_lim = linkonce_odr global [" . $nCls . " x i64] zeroinitializer\n";
        if (\Compile\Debug::$verify) {
            $raw = '[VERIFY] pool_free: block already on a free list (double free) p=%p';
            $out .= '@.vfy.pool = private unnamed_addr constant ['
                  . (string)(\strlen($raw) + 2) . ' x i8] c"' . $raw . '\0A\00", align 1' . "\n";

        }

        // Reserve the range once. mmap hands back page-aligned memory, not
        // SPAN-aligned, so round up and reserve one span extra — the mask in
        // free() only finds a span header if spans are SPAN-ALIGNED.
        $out .= "define void @__mir_pool_init() {\n";
        $out .= "entry:\n";
        $out .= "  %r = load i64, ptr @__mir_pool_ready\n";
        $out .= "  %done = icmp ne i64 %r, 0\n";
        $out .= "  br i1 %done, label %ret, label %go\n";
        $out .= "go:\n";
        $out .= "  store i64 1, ptr @__mir_pool_ready\n";
        $out .= "  %m = call ptr @mmap(ptr null, i64 " . (string)(\Compile\MemoryAbi::POOL_REGION_BYTES
              + \Compile\MemoryAbi::POOL_SPAN_SIZE) . ", i32 3, i32 " . (string)$mflags . ", i32 -1, i64 0)\n";
        $out .= "  %mi = ptrtoint ptr %m to i64\n";
        // MAP_FAILED is -1, not null (the fiber allocator learned this the hard
        // way). A failed reserve leaves base/top at 0 ⇒ permanent bypass.
        $out .= "  %bad = icmp eq i64 %mi, -1\n";
        $out .= "  %bad0 = icmp eq i64 %mi, 0\n";
        $out .= "  %nope = or i1 %bad, %bad0\n";
        $out .= "  br i1 %nope, label %ret, label %ok\n";
        $out .= "ok:\n";
        if (!\Manticore\is_darwin()) {
            // MADV_NOHUGEPAGE (15). Under THP `enabled=always` the first touch of
            // a span faulted a whole 2 MiB page: every new span cost 2 MiB of
            // RSS (and of copy-on-write in a forked worker) where malloc's heap
            // grows by 4 KiB pages. A failure only leaves the default policy.
            // Declared by RuntimeFeatures beside mmap.
            $out .= "  %nohp = call i32 @madvise(ptr %m, i64 " . (string)(\Compile\MemoryAbi::POOL_REGION_BYTES
                  + \Compile\MemoryAbi::POOL_SPAN_SIZE) . ", i32 15)\n";
        }
        $out .= "  %up = add i64 %mi, " . (string)(\Compile\MemoryAbi::POOL_SPAN_SIZE - 1) . "\n";
        $out .= "  %al = and i64 %up, " . $mask . "\n";
        $out .= "  store i64 %al, ptr @__mir_pool_base\n";
        $out .= "  store i64 %al, ptr @__mir_pool_next\n";
        $out .= "  %tp = add i64 %al, " . $region . "\n";
        $out .= "  store i64 %tp, ptr @__mir_pool_top\n";
        $out .= "  br label %ret\n";
        $out .= "ret:\n";
        $out .= "  ret void\n";
        $out .= "}\n";

        // One span for class %idx, or 0 when the range is exhausted / absent.
        $out .= "define i64 @__mir_pool_span(i64 %idx) {\n";
        $out .= "entry:\n";
        $out .= "  call void @__mir_pool_init()\n";
        $out .= "  %next = load i64, ptr @__mir_pool_next\n";
        $out .= "  %top = load i64, ptr @__mir_pool_top\n";
        $out .= "  %end = add i64 %next, " . $span . "\n";
        $out .= "  %full = icmp ugt i64 %end, %top\n";
        $out .= "  br i1 %full, label %none, label %take\n";
        $out .= "take:\n";
        $out .= "  store i64 %end, ptr @__mir_pool_next\n";
        $out .= "  %sp = inttoptr i64 %next to ptr\n";
        $out .= "  store i64 %idx, ptr %sp\n";                     // span word 0 = class
        $out .= "  ret i64 %next\n";
        $out .= "none:\n";
        $out .= "  ret i64 0\n";
        $out .= "}\n";

        $out .= "define ptr @__mir_pool_alloc(i64 %n) {\n";
        $out .= "entry:\n";
        $out .= $this->profBump(16);
        $out .= "  %big = icmp ugt i64 %n, " . $maxSm . "\n";
        $out .= "  br i1 %big, label %bypass, label %small\n";
        $out .= "bypass:\n";
        $out .= $this->profBump(20);
        $out .= "  %mb = call ptr @malloc(i64 %n)\n";
        $out .= "  ret ptr %mb\n";
        $out .= "small:\n";
        // idx = ceil(n / GRAIN), floored at 1 so a 0-byte request still gets a
        // real block (callers add headers, but nothing guarantees it).
        $out .= "  %up = add i64 %n, " . (string)(\Compile\MemoryAbi::POOL_GRAIN - 1) . "\n";
        $out .= "  %i0 = lshr i64 %up, " . (string)$shift . "\n";
        $out .= "  %z = icmp eq i64 %i0, 0\n";
        $out .= "  %idx = select i1 %z, i64 1, i64 %i0\n";
        $out .= "  %lp = getelementptr inbounds [" . $nCls . " x ptr], ptr @__mir_pool_list, i64 0, i64 %idx\n";
        $out .= "  %h = load ptr, ptr %lp\n";
        $out .= "  %hn = icmp eq ptr %h, null\n";
        $out .= "  br i1 %hn, label %carve, label %pop\n";
        $out .= "pop:\n";
        $out .= $this->profBump(17);
        $out .= "  %nx = load ptr, ptr %h\n";                      // intrusive next @ +0
        $out .= "  store ptr %nx, ptr %lp\n";
        if (\Compile\Debug::$verify) {
            $out .= "  %clr = getelementptr inbounds i8, ptr %h, i64 8\n";
            $out .= "  store i64 0, ptr %clr\n";                   // clear the free poison
        }
        $out .= "  ret ptr %h\n";
        $out .= "carve:\n";
        $out .= "  %sz = shl i64 %idx, " . (string)$shift . "\n";
        $out .= "  %cp = getelementptr inbounds [" . $nCls . " x i64], ptr @__mir_pool_cur, i64 0, i64 %idx\n";
        $out .= "  %mp = getelementptr inbounds [" . $nCls . " x i64], ptr @__mir_pool_lim, i64 0, i64 %idx\n";
        $out .= "  %cur = load i64, ptr %cp\n";
        $out .= "  %lim = load i64, ptr %mp\n";
        $out .= "  %nend = add i64 %cur, %sz\n";
        $out .= "  %fits = icmp ule i64 %nend, %lim\n";
        $out .= "  %live = icmp ne i64 %cur, 0\n";
        $out .= "  %use = and i1 %fits, %live\n";
        $out .= "  br i1 %use, label %bump, label %fresh\n";
        $out .= "bump:\n";
        $out .= $this->profBump(18);
        $out .= "  store i64 %nend, ptr %cp\n";
        $out .= "  %bb = inttoptr i64 %cur to ptr\n";
        $out .= "  ret ptr %bb\n";
        $out .= "fresh:\n";
        $out .= "  %sp = call i64 @__mir_pool_span(i64 %idx)\n";
        $out .= "  %no = icmp eq i64 %sp, 0\n";
        $out .= "  br i1 %no, label %bypass2, label %first\n";
        $out .= "bypass2:\n";
        $out .= $this->profBump(20);
        $out .= "  %mb2 = call ptr @malloc(i64 %n)\n";
        $out .= "  ret ptr %mb2\n";
        $out .= "first:\n";
        $out .= $this->profBump(18);
        $out .= "  %d0 = add i64 %sp, " . $spanHd . "\n";
        $out .= "  %d1 = add i64 %d0, %sz\n";
        $out .= "  store i64 %d1, ptr %cp\n";
        $out .= "  %slim = add i64 %sp, " . $span . "\n";
        $out .= "  store i64 %slim, ptr %mp\n";
        $out .= "  %fb = inttoptr i64 %d0 to ptr\n";
        $out .= "  ret ptr %fb\n";
        $out .= "}\n";

        // The class size of a pooled block, 0 for anything else. The span
        // header answers it — which is the whole reason the class lives there
        // and not in a per-block word.
        $out .= "define i64 @__mir_pool_size(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %u = ptrtoint ptr %p to i64\n";
        $out .= "  %b = load i64, ptr @__mir_pool_base\n";
        $out .= "  %t = load i64, ptr @__mir_pool_top\n";
        $out .= "  %ge = icmp uge i64 %u, %b\n";
        $out .= "  %lt = icmp ult i64 %u, %t\n";
        $out .= "  %in = and i1 %ge, %lt\n";
        $out .= "  br i1 %in, label %mine, label %not\n";
        $out .= "mine:\n";
        $out .= "  %sb = and i64 %u, " . $mask . "\n";
        $out .= "  %sp = inttoptr i64 %sb to ptr\n";
        $out .= "  %idx = load i64, ptr %sp\n";
        $out .= "  %sz = shl i64 %idx, " . (string)$shift . "\n";
        $out .= "  ret i64 %sz\n";
        $out .= "not:\n";
        $out .= "  ret i64 0\n";
        $out .= "}\n";

        $out .= "define void @__mir_pool_free(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %nul = icmp eq ptr %p, null\n";
        $out .= "  br i1 %nul, label %ret, label %chk\n";
        $out .= "chk:\n";
        $out .= "  %u = ptrtoint ptr %p to i64\n";
        $out .= "  %b = load i64, ptr @__mir_pool_base\n";
        $out .= "  %t = load i64, ptr @__mir_pool_top\n";
        $out .= "  %ge = icmp uge i64 %u, %b\n";
        $out .= "  %lt = icmp ult i64 %u, %t\n";
        $out .= "  %in = and i1 %ge, %lt\n";
        $out .= "  br i1 %in, label %mine, label %libc\n";
        $out .= "libc:\n";
        $out .= "  call void @free(ptr %p)\n";
        $out .= "  ret void\n";
        $out .= "mine:\n";
        $out .= $this->profBump(19);
        $out .= "  %sb = and i64 %u, " . $mask . "\n";
        $out .= "  %sp = inttoptr i64 %sb to ptr\n";
        $out .= "  %idx = load i64, ptr %sp\n";
        $out .= "  %lp = getelementptr inbounds [" . $nCls . " x ptr], ptr @__mir_pool_list, i64 0, i64 %idx\n";
        if (\Compile\Debug::$refQuarantine || \Compile\Debug::$poolPoison) {
            // Measurement build: a freed pooled block is poisoned and never handed out again,
            // so a use after free reads 0xDEDE… instead of a live neighbour's bytes.
            $out .= "  %qsz = shl i64 %idx, " . (string)$shift . "\n";
            $out .= "  call ptr @memset(ptr %p, i32 222, i64 %qsz)\n";
            $out .= "  ret void\n";
            $out .= "qdead:\n";
        }
        if (\Compile\Debug::$verify) {
            // libc used to catch a double free for us and abort with a name.
            // A pooled block would instead be pushed onto its class list twice,
            // making a cycle — silent, and fatal much later somewhere else.
            // Verify mode restores the loud version: word +8 of a free block
            // carries a poison the allocator clears on the way out, so a second
            // free sees it. Every class is >= 16 bytes, so +8 is inside.
            $out .= "  %poisp = getelementptr inbounds i8, ptr %p, i64 8\n";
            $out .= "  %pois = load i64, ptr %poisp\n";
            $out .= "  %dbl = icmp eq i64 %pois, " . (string)\Compile\MemoryAbi::POOL_FREE_POISON . "\n";
            $out .= "  br i1 %dbl, label %vfail, label %push\n";
            $out .= "vfail:\n";
            if ($this->rt->needsOutBuf) { $out .= "  call void @__mir_out_flush()\n"; }
            $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.vfy.pool, ptr %p)\n";
            $out .= "  call void @abort()\n";
            $out .= "  unreachable\n";
            $out .= "push:\n";
        }
        $out .= "  %h = load ptr, ptr %lp\n";
        $out .= "  store ptr %h, ptr %p\n";
        $out .= "  store ptr %p, ptr %lp\n";
        if (\Compile\Debug::$verify) {
            $out .= "  %poisw = getelementptr inbounds i8, ptr %p, i64 8\n";
            $out .= "  store i64 " . (string)\Compile\MemoryAbi::POOL_FREE_POISON . ", ptr %poisw\n";
        }
        $out .= "  ret void\n";
        $out .= "ret:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        return $out;
    }

    /** `@__mir_pool_alloc` when the pool is on, plain `@malloc` when it is not. */
    private function poolAllocCall(string $reg, string $size): string
    {
        if (!\Compile\Debug::$pool) {
            return '  ' . $reg . ' = call ptr @malloc(i64 ' . $size . ")\n";
        }
        return '  ' . $reg . ' = call ptr @__mir_pool_alloc(i64 ' . $size . ")\n";
    }

    /** `@__mir_pool_free` when the pool is on, plain `@free` when it is not. */
    private function poolFreeCall(string $ptr): string
    {
        if (!\Compile\Debug::$pool) {
            return '  call void @free(ptr ' . $ptr . ")\n";
        }
        return '  call void @__mir_pool_free(ptr ' . $ptr . ")\n";
    }

    /**
     * `MANTICORE_CELL_ASSERT=1` — the runtime half of the calibration cross-check
     * (`docs/design/cellguard.md`). `__manticore_is_tagged`
     * reuses the SAME NaN-box tag test every tag-dispatch site in this module
     * open-codes ({@see \Compile\Mir\Passes\EmitLlvmExpr::taggedRuntime}'s
     * `__manticore_tag`, `__manticore_deref`): a boxed cell's header sits above
     * 0xFFF0000000000000 (int=0xFFF1 … object=0xFFF8); a raw word — a genuine
     * double, or a small int/bool/null riding an erased slot uninitialized by
     * a producer that owed this slot a box — is not.
     *
     * ⚠ A genuine double is ALSO not: floats are stored untagged, so every
     * legitimate float in a `mixed` slot fires this assert. The static site
     * table (`CELLASSERTSITE`, {@see EmitLlvmCellGuard::logCellAssertSites})
     * is what lets a reader exclude float-shaped slots post hoc.
     *
     * `__mir_assert_cell` PRINTS `CELLASSERT site=<n> word=<v>` to stderr and
     * RETURNS — it never aborts. A calibration run has to reach the end of the
     * corpus even while every violation the static census predicted fires.
     */
    private function cellAssertRuntime(): string
    {
        $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        $raw = 'CELLASSERT site=%lld word=%lld';
        $out = '@.cellassert.fmt = private unnamed_addr constant ['
             . (string)(\strlen($raw) + 2) . ' x i8] c"' . $raw . '\0A\00", align 1' . "\n";
        $out .= "define i1 @__manticore_is_tagged(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %tagged = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  ret i1 %tagged\n";
        $out .= "}\n";
        $out .= "define void @__mir_assert_cell(i64 %v, i64 %site) {\n";
        $out .= "entry:\n";
        $out .= "  %tagged = call i1 @__manticore_is_tagged(i64 %v)\n";
        $out .= "  br i1 %tagged, label %ok, label %bad\n";
        $out .= "bad:\n";
        $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.cellassert.fmt, i64 %site, i64 %v)\n";
        $out .= "  br label %ok\n";
        $out .= "ok:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * php's object handle table: a handle is a small int, 1,2,3.., handed out at
     * `new` and REUSED (LIFO) once its object is freed — what `spl_object_id` and
     * `var_dump`'s `#N` answer. The handle lives in the object header
     * (`OBJECT_HANDLE_OFFSET`); the table is only the free list, threaded through
     * `links[handle]` like Zend's `objects_store`. Both bodies are idempotent-safe:
     * `free` zeroes the handle word, so a second free of one object is a no-op.
     */
    private function objHandleRuntime(): string
    {
        $this->libcExtra['realloc'] = 'declare ptr @realloc(ptr, i64)';
        $h = (string)\Compile\MemoryAbi::OBJECT_HANDLE_OFFSET;
        $o = "@__mc_oh_next = linkonce_odr global i64 0\n";
        $o .= "@__mc_oh_free = linkonce_odr global i64 0\n";
        $o .= "@__mc_oh_cap = linkonce_odr global i64 0\n";
        $o .= "@__mc_oh_tab = linkonce_odr global ptr null\n";
        $o .= "define void @__mir_obj_handle_alloc(ptr %p) {\nentry:\n";
        $o .= "  %hp = getelementptr i8, ptr %p, i64 " . $h . "\n";
        $o .= "  %fh = load i64, ptr @__mc_oh_free\n";
        $o .= "  %hasf = icmp ne i64 %fh, 0\n";
        $o .= "  br i1 %hasf, label %reuse, label %fresh\n";
        $o .= "reuse:\n";
        $o .= "  %tab0 = load ptr, ptr @__mc_oh_tab\n";
        $o .= "  %lp = getelementptr i32, ptr %tab0, i64 %fh\n";
        $o .= "  %nx32 = load i32, ptr %lp\n";
        $o .= "  %nx = zext i32 %nx32 to i64\n";
        $o .= "  store i64 %nx, ptr @__mc_oh_free\n";
        $o .= "  store i64 %fh, ptr %hp\n";
        $o .= "  ret void\n";
        $o .= "fresh:\n";
        $o .= "  %n0 = load i64, ptr @__mc_oh_next\n";
        $o .= "  %n1 = add i64 %n0, 1\n";
        $o .= "  store i64 %n1, ptr @__mc_oh_next\n";
        $o .= "  %cap = load i64, ptr @__mc_oh_cap\n";
        $o .= "  %need = icmp uge i64 %n1, %cap\n";
        $o .= "  br i1 %need, label %grow, label %done\n";
        $o .= "grow:\n";
        $o .= "  %c2 = shl i64 %cap, 1\n";
        $o .= "  %small = icmp ult i64 %c2, 256\n";
        $o .= "  %nc = select i1 %small, i64 256, i64 %c2\n";
        $o .= "  %nb = shl i64 %nc, 2\n";
        $o .= "  %told = load ptr, ptr @__mc_oh_tab\n";
        $o .= "  %tnew = call ptr @realloc(ptr %told, i64 %nb)\n";
        $o .= "  store ptr %tnew, ptr @__mc_oh_tab\n";
        $o .= "  store i64 %nc, ptr @__mc_oh_cap\n";
        $o .= "  br label %done\n";
        $o .= "done:\n";
        $o .= "  store i64 %n1, ptr %hp\n";
        $o .= "  ret void\n}\n";
        $o .= "define void @__mir_obj_handle_free(ptr %p) {\nentry:\n";
        $o .= "  %hp = getelementptr i8, ptr %p, i64 " . $h . "\n";
        $o .= "  %h = load i64, ptr %hp\n";
        $o .= "  %hz = icmp eq i64 %h, 0\n";
        $o .= "  br i1 %hz, label %out, label %rel\n";
        $o .= "rel:\n";
        $o .= "  store i64 0, ptr %hp\n";
        $o .= "  %tab = load ptr, ptr @__mc_oh_tab\n";
        $o .= "  %lp = getelementptr i32, ptr %tab, i64 %h\n";
        $o .= "  %fh = load i64, ptr @__mc_oh_free\n";
        $o .= "  %fh32 = trunc i64 %fh to i32\n";
        $o .= "  store i32 %fh32, ptr %lp\n";
        $o .= "  store i64 %h, ptr @__mc_oh_free\n";
        $o .= "  br label %out\n";
        $o .= "out:\n  ret void\n}\n";
        return $o;
    }
    private function allocRuntime(): string
    {
        $out  = $this->poolRuntime();
        $out .= "\ndefine ptr @__mir_alloc(i64 %n) {\n";
        $out .= "entry:\n";
        $out .= "  %p = call ptr @malloc(i64 %n)\n";
        $out .= "  ret ptr %p\n";
        $out .= "}\n";
        // Tagged allocator for rc-managed obj/vec: an 8-byte tag
        // (RC_TAG_MAGIC) precedes the data; the returned ptr is base+8 so
        // every in-header offset (class_id@0 / len@0, rc@8, props/elems@16)
        // is unchanged. The rc helpers read ptr-8 to self-route (magic ⇒
        // obj/vec rc@+8; else ⇒ string). Free always releases ptr-8.
        $magic = (string)\Compile\MemoryAbi::RC_TAG_MAGIC;
        $out .= $this->ccWeakHooks();
        $out .= "define ptr @__mir_alloc_tagged(i64 %n) {\n";
        $out .= "entry:\n";
        $out .= $this->profBump(21);
        $out .= $this->profBump(24);
        $out .= $this->profAdd(57, "%n");
        $out .= "  %t = add i64 %n, 8\n";
        $out .= $this->poolAllocCall('%base', '%t');
        $out .= "  store i64 " . $magic . ", ptr %base\n";
        $out .= "  %d = getelementptr inbounds i8, ptr %base, i64 8\n";
        if (\Compile\Debug::$autoGc) {
            // ⚠ The collection runs HERE, at an allocation, and NOT where the
            // root is buffered. Triggering it from `cc_add_root` means running a
            // full mark/scan from INSIDE `__mir_rc_release` — the inliner even
            // flattens the two — while objects are mid-release and the graph is
            // transient. That crashed immediately: `cc_children` dereferenced a
            // null class descriptor, four frames under `__mir_rc_release`.
            //
            // An allocation is the safe point php uses for the same reason:
            // nothing is half-released, and the object being allocated is not
            // yet reachable. The `active` guard still stands, because collection
            // frees objects, which allocates nothing but does release children.
            // Through a WEAK hook, not per-module IR: this body is linkonce_odr,
            // so it must read the same in a module without the collector — which
            // then finds the hook null ({@see ccWeakHooks}).
            $out .= "  %gcon = icmp ne ptr @__manticore_cc_autogc, null\n";
            $out .= "  br i1 %gcon, label %gcrun, label %gcskip\n";
            $out .= "gcrun:\n";
            $out .= "  call void @__manticore_cc_autogc()\n";
            $out .= "  br label %gcskip\n";
            $out .= "gcskip:\n";
        }
        $out .= "  ret ptr %d\n";
        $out .= "}\n";
        $out .= $this->objHandleRuntime();
        // Tagged realloc (vec grow): realloc the BASE (ptr-8), the tag
        // rides along in the copied bytes; return new base+8.
        $this->libcExtra['realloc'] = 'declare ptr @realloc(ptr, i64)';
        // A grow REALLOCS, so the buffer keeps its identity but changes its
        // ADDRESS. A trace keyed on the pointer loses the buffer here — the
        // old address never dies and the new one is never born, so ONE live
        // array reads as one phantom leak plus one invisible allocation.
        // This is what stitches the two halves back together.
        if (\Compile\Debug::$arrRcTrace) {
            $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
            $movRaw = '[ARC] mov old=%p arr=%p fn=%s';
            $out .= '@.arc.mov = private unnamed_addr constant ['
                . (string)(\strlen($movRaw) + 2) . ' x i8] c"' . $movRaw . '\0A\00", align 1' . "\n";
        }
        $out .= "define ptr @__mir_realloc_tagged(ptr %p, i64 %n) {\n";
        $out .= "entry:\n";
        $out .= "  %base0 = getelementptr inbounds i8, ptr %p, i64 -8\n";
        // A shifted PACKED array's block starts `gap*8` before its tag
        // (MemoryAbi::ARRAY_HEAD_GAP_OFFSET). Move tag + header + live slots
        // back to the block start first, so the grow below sees a plain block;
        // when the reclaimed slots already cover the request that is the
        // whole grow.
        $this->libcExtra['memmove'] = 'declare ptr @memmove(ptr, ptr, i64)';
        $out .= "  %gtag = load i64, ptr %base0\n";
        $out .= "  %gisarr = icmp eq i64 %gtag, " . (string)\Compile\MemoryAbi::ARRAY_TAG_MAGIC . "\n";
        $out .= "  br i1 %gisarr, label %gchk, label %gno\n";
        $out .= "gchk:\n";
        $out .= "  %gfp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $out .= "  %gfl = load i64, ptr %gfp\n";
        $out .= "  %gh = and i64 %gfl, " . (string)\Compile\MemoryAbi::ARRAY_FLAG_HASHED . "\n";
        $out .= "  %gpk = icmp eq i64 %gh, 0\n";
        $out .= "  %ggp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::ARRAY_HEAD_GAP_OFFSET . "\n";
        $out .= "  %gap = load i64, ptr %ggp\n";
        $out .= "  %gnz = icmp sgt i64 %gap, 0\n";
        $out .= "  %gdo = and i1 %gpk, %gnz\n";
        $out .= "  br i1 %gdo, label %gcompact, label %gno\n";
        $out .= "gcompact:\n";
        $out .= "  %gsh = shl i64 %gap, 3\n";
        $out .= "  %gneg = sub i64 0, %gsh\n";
        $out .= "  %gblk = getelementptr inbounds i8, ptr %base0, i64 %gneg\n";
        $out .= "  %glen = load i64, ptr %p\n";
        $out .= "  %gdb = shl i64 %glen, 3\n";
        $out .= "  %gmv = add i64 %gdb, " . (string)(8 + \Compile\MemoryAbi::ARRAY_HEADER_SIZE) . "\n";
        $out .= "  call ptr @memmove(ptr %gblk, ptr %base0, i64 %gmv)\n";
        $out .= "  %gp = getelementptr inbounds i8, ptr %gblk, i64 8\n";
        $out .= "  %ggp2 = getelementptr inbounds i8, ptr %gp, i64 " . (string)\Compile\MemoryAbi::ARRAY_HEAD_GAP_OFFSET . "\n";
        $out .= "  store i64 0, ptr %ggp2\n";
        $out .= "  %gcp = getelementptr inbounds i8, ptr %gp, i64 " . (string)\Compile\MemoryAbi::ARRAY_CAPACITY_OFFSET . "\n";
        $out .= "  %gcap = load i64, ptr %gcp\n";
        $out .= "  %gcap2 = add i64 %gcap, %gap\n";
        $out .= "  store i64 %gcap2, ptr %gcp\n";
        $out .= "  %gav0 = shl i64 %gcap2, 3\n";
        $out .= "  %gav = add i64 %gav0, " . (string)\Compile\MemoryAbi::ARRAY_HEADER_SIZE . "\n";
        $out .= "  %gfit = icmp ule i64 %n, %gav\n";
        $out .= "  br i1 %gfit, label %gfits, label %gno\n";
        $out .= "gfits:\n";
        $out .= "  ret ptr %gp\n";
        $out .= "gno:\n";
        $out .= "  %base = phi ptr [ %base0, %entry ], [ %base0, %gchk ], [ %gblk, %gcompact ]\n";
        if (\Compile\Debug::$arenaArrays) {
            // Arena-array grow (Debug::$arenaArrays): an ARRAY_TAG_ARENA buffer
            // is arena-bumped, so libc realloc/free would corrupt — route to
            // __mir_arena_realloc. The old byte size is recovered from the
            // array's OWN header (cap@+8, flags@+32; packed slot 8B / hashed
            // entry 24B), still holding the pre-grow capacity at this point.
            // Only unified arrays ever carry this tag (vec/insert callers pass
            // heap arrays), so reading the array header here is sound. The tag
            // rides along the copy/in-place; re-stamp defensively.
            $atag = (string)\Compile\MemoryAbi::ARRAY_TAG_ARENA;
            $aesz = (string)\Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE;
            $ahdr = (string)\Compile\MemoryAbi::ARRAY_HEADER_SIZE;
            $out .= "  %tag = load i64, ptr %base\n";
            $out .= "  %isarena = icmp eq i64 %tag, " . $atag . "\n";
            $out .= "  br i1 %isarena, label %arena, label %heap\n";
            $out .= "arena:\n";
            $out .= "  %capp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::ARRAY_CAPACITY_OFFSET . "\n";
            $out .= "  %ocap = load i64, ptr %capp\n";
            $out .= "  %flagp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
            $out .= "  %flags = load i64, ptr %flagp\n";
            $out .= "  %flagsh = and i64 %flags, " . (string)\Compile\MemoryAbi::ARRAY_FLAG_HASHED . "\n";
            $out .= "  %ishash = icmp ne i64 %flagsh, 0\n";
            $out .= "  %esz = select i1 %ishash, i64 " . (string)\Compile\MemoryAbi::ARRAY_ENTRY_SIZE . ", i64 " . $aesz . "\n";
            $out .= "  %obody = mul i64 %ocap, %esz\n";
            $out .= "  %obytes = add i64 %obody, " . $ahdr . "\n";
            $out .= "  %osz = add i64 %obytes, 8\n";
            $out .= "  %nsz = add i64 %n, 8\n";
            $out .= "  %nbase = call ptr @__mir_arena_realloc(ptr %base, i64 %osz, i64 %nsz)\n";
            $out .= "  store i64 " . $atag . ", ptr %nbase\n";
            $out .= "  %nd = getelementptr inbounds i8, ptr %nbase, i64 8\n";
            $out .= $this->arcMove('%p', '%nd', 'a');
            $out .= "  ret ptr %nd\n";
            $out .= "heap:\n";
        }
        $out .= "  %t = add i64 %n, 8\n";
        if (\Compile\Debug::$pool) {
            // A POOLED base is mmap memory: libc realloc on it corrupts the
            // heap exactly as free would. `__mir_pool_size` recovers the old
            // block's class size (the span header knows it), so the grow is a
            // plain alloc + copy + release. A base outside the region — a big
            // block, or one from a pre-pool build — takes the realloc arm and
            // nothing changes for it.
            $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
            $out .= "  %posz = call i64 @__mir_pool_size(ptr %base)\n";
            $out .= "  %pooled = icmp ne i64 %posz, 0\n";
            $out .= "  br i1 %pooled, label %pmove, label %plain\n";
            $out .= "pmove:\n";
            $out .= $this->poolAllocCall('%pnew', '%t');
            $out .= "  %shrink = icmp ult i64 %posz, %t\n";
            $out .= "  %cpy = select i1 %shrink, i64 %posz, i64 %t\n";
            $out .= "  call ptr @memcpy(ptr %pnew, ptr %base, i64 %cpy)\n";
            $out .= $this->poolFreeCall('%base');
            $out .= "  %pd = getelementptr inbounds i8, ptr %pnew, i64 8\n";
            $out .= $this->arcMove('%p', '%pd', 'p');
            $out .= "  ret ptr %pd\n";
            $out .= "plain:\n";
        }
        $out .= "  %nb = call ptr @realloc(ptr %base, i64 %t)\n";
        $out .= "  %d = getelementptr inbounds i8, ptr %nb, i64 8\n";
        $out .= $this->arcMove('%p', '%d', 'h');
        $out .= "  ret ptr %d\n";
        $out .= "}\n";
        // String allocator: a 24-byte header `[cap@-24, len@-16, rc@-8]`
        // precedes the bytes; the returned ptr points at the bytes (rc stays
        // at ptr-8 so the rc/free string-vs-obj routing is unchanged). `cap` =
        // byte capacity of the data region; `len` = current content length
        // (the binary-safe source of truth — strlen() / compare read it, not
        // libc strlen). Heap strings start rc=1; arena strings rc=-1 (immortal,
        // arena bulk-frees them). `n` is the capacity (content + NUL); the
        // default `len = n-1` is exact for content+NUL allocs — over-allocating
        // producers (sprintf / append-grow) overwrite len@-16 explicitly. Free
        // base moves to ptr-24.
        // Small-string freelist: heap strings churn (every escaping concat /
        // int→str / array key is a malloc+free). Two size classes recycle freed
        // buffers — bin0 holds 64-byte allocs (data cap 40), bin1 holds 128-byte
        // (data cap 104); larger allocs go straight to malloc/free. A pooled
        // buffer's cap IS its class cap (40/104), so the free path recognises it
        // by cap and the data region is always big enough. Cuts malloc traffic
        // on the small-string hot paths (PHP's pooled emalloc analogue). The
        // intrusive next-ptr lives at base+0 while a buffer sits in a bin.
        // String-header layout constants (single source of truth: MemoryAbi).
        // base = data - HEADER; cap/len/rc live at their base-relative slots.
        $H     = (string)\Compile\MemoryAbi::STRING_HEADER_SIZE;
        $capAt = (string)\Compile\MemoryAbi::STRING_CAP_AT;
        $lenAt = (string)\Compile\MemoryAbi::STRING_LEN_AT;
        $rcAt  = (string)\Compile\MemoryAbi::STRING_RC_AT;
        $p0a   = (string)\Compile\MemoryAbi::STRING_POOL0_ALLOC;
        $p1a   = (string)\Compile\MemoryAbi::STRING_POOL1_ALLOC;
        $p0c   = (string)\Compile\MemoryAbi::STRING_POOL0_CAP;
        $p1c   = (string)\Compile\MemoryAbi::STRING_POOL1_CAP;
        $pmax  = (string)\Compile\MemoryAbi::STRING_POOL_MAX;
        $darwin = \Manticore\is_darwin();
        if ($darwin) {
            // macOS keeps empty malloc-zone pages resident after the compiler
            // releases millions of short-lived IR fragments. Ask the default
            // zone to return pressure-relief pages periodically; Linux does not
            // get this declaration or call, so the generated ABI stays portable.
            $this->libcExtra['malloc_default_zone'] =
                'declare ptr @malloc_default_zone()';
            $this->libcExtra['malloc_zone_pressure_relief'] =
                'declare i64 @malloc_zone_pressure_relief(ptr, i64)';
        }
        // linkonce_odr, NOT internal: __mir_str_alloc / __mir_str_reclaim are
        // linkonce_odr and every linked module (user .o + stdlib .o) carries a
        // copy referencing ITS OWN pool head. With internal pools that is an
        // ODR violation with real teeth — the linker keeps ONE alloc and ONE
        // reclaim, and they can land on DIFFERENT pool globals: alloc drains
        // pool A (always empty → every string mallocs), reclaim feeds pool B
        // (a bottomless list nothing ever pops) — ~64 B leaked per released
        // pooled string across the stdlib boundary (json_decode leaked one
        // string per parsed key/value; RSS 128 MB on the decode bench).
        // linkonce_odr pools coalesce to one head, exactly like the functions.
        $out .= "@__mir_strpool0 = linkonce_odr global ptr null\n";
        $out .= "@__mir_strpool1 = linkonce_odr global ptr null\n";
        $out .= "@__mir_strpool0_n = linkonce_odr global i64 0\n";
        $out .= "@__mir_strpool1_n = linkonce_odr global i64 0\n";
        if ($darwin) {
            $out .= "@__mir_strreclaim_count = linkonce_odr global i64 0\n";
        }
        if (\Compile\Debug::$arrRcTrace) {
            // The ALLOCATION event. Without it the trace cannot tell a
            // RECYCLED address from the original one — the string pool hands
            // the same block back within a few lines of freeing it, so a
            // `rel rc=0` followed by a `ret rc=1` on one address reads as a
            // retain of a dead string and as a fresh allocation equally well.
            // The array half needed the same event for the same reason.
            $nraw = '[SRC] new str=%p len=%lld fn=%s';
            $out .= '@.src.new = private unnamed_addr constant ['
                . (string)(\strlen($nraw) + 2) . ' x i8] c"' . $nraw . '\0A\00", align 1' . "\n";
        }
        $out .= "define ptr @__mir_str_alloc(i64 %n) {\n";
        $out .= "entry:\n";
        $out .= $this->profBump(0);
        $out .= $this->profAdd(58, '%n');
        $out .= "  %le40 = icmp ule i64 %n, " . $p0c . "\n";
        $out .= "  br i1 %le40, label %c0, label %chk1\n";
        $out .= "chk1:\n";
        $out .= "  %le104 = icmp ule i64 %n, " . $p1c . "\n";
        $out .= "  br i1 %le104, label %c1, label %big\n";
        // class 0 (64-byte alloc, data cap 40)
        $out .= "c0:\n";
        $out .= "  %h0 = load ptr, ptr @__mir_strpool0\n";
        $out .= "  %h0n = icmp eq ptr %h0, null\n";
        $out .= "  br i1 %h0n, label %m0, label %pop0\n";
        $out .= "pop0:\n";
        $out .= "  %nx0 = load ptr, ptr %h0\n";
        $out .= "  store ptr %nx0, ptr @__mir_strpool0\n";
        $out .= "  %pn0 = load i64, ptr @__mir_strpool0_n\n";
        $out .= "  %pn01 = sub i64 %pn0, 1\n";
        $out .= "  store i64 %pn01, ptr @__mir_strpool0_n\n";
        $out .= "  br label %i0\n";
        $out .= "m0:\n";
        $out .= "  %a0 = call ptr @malloc(i64 " . $p0a . ")\n";
        $out .= "  br label %i0\n";
        $out .= "i0:\n";
        $out .= "  %b0 = phi ptr [ %h0, %pop0 ], [ %a0, %m0 ]\n";
        $out .= "  %capp0 = getelementptr inbounds i8, ptr %b0, i64 " . $capAt . "\n";
        $out .= "  store i64 " . $p0c . ", ptr %capp0\n";
        $out .= "  br label %fin\n";
        // class 1 (128-byte alloc, data cap 104)
        $out .= "c1:\n";
        $out .= "  %h1 = load ptr, ptr @__mir_strpool1\n";
        $out .= "  %h1n = icmp eq ptr %h1, null\n";
        $out .= "  br i1 %h1n, label %m1, label %pop1\n";
        $out .= "pop1:\n";
        $out .= "  %nx1 = load ptr, ptr %h1\n";
        $out .= "  store ptr %nx1, ptr @__mir_strpool1\n";
        $out .= "  %pn1 = load i64, ptr @__mir_strpool1_n\n";
        $out .= "  %pn11 = sub i64 %pn1, 1\n";
        $out .= "  store i64 %pn11, ptr @__mir_strpool1_n\n";
        $out .= "  br label %i1\n";
        $out .= "m1:\n";
        $out .= "  %a1 = call ptr @malloc(i64 " . $p1a . ")\n";
        $out .= "  br label %i1\n";
        $out .= "i1:\n";
        $out .= "  %b1 = phi ptr [ %h1, %pop1 ], [ %a1, %m1 ]\n";
        $out .= "  %capp1 = getelementptr inbounds i8, ptr %b1, i64 " . $capAt . "\n";
        $out .= "  store i64 " . $p1c . ", ptr %capp1\n";
        $out .= "  br label %fin\n";
        // large: exact malloc, cap = n
        $out .= "big:\n";
        $out .= "  %tb = add i64 %n, " . $H . "\n";
        $out .= "  %ab = call ptr @malloc(i64 %tb)\n";
        $out .= "  %cappb = getelementptr inbounds i8, ptr %ab, i64 " . $capAt . "\n";
        $out .= "  store i64 %n, ptr %cappb\n";
        $out .= "  br label %fin\n";
        $out .= "fin:\n";
        $out .= "  %p = phi ptr [ %b0, %i0 ], [ %b1, %i1 ], [ %ab, %big ]\n";
        $out .= "  %lenp = getelementptr inbounds i8, ptr %p, i64 " . $lenAt . "\n";
        $out .= "  %len0 = sub i64 %n, 1\n";
        $out .= "  store i64 %len0, ptr %lenp\n";
        $out .= "  %rcp = getelementptr inbounds i8, ptr %p, i64 " . $rcAt . "\n";
        $out .= "  store i64 1, ptr %rcp\n";
        $out .= \Compile\Mir\StrHdr::fresh('%p', '%hashp');
        $out .= "  %d = getelementptr inbounds i8, ptr %p, i64 " . $H . "\n";
        if (\Compile\Debug::$arrRcTrace) {
            $out .= "  %srcnewfn = call ptr @__mir_bt_top()\n";
            $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.src.new, ptr %d, i64 %n, ptr %srcnewfn)\n";
        }
        $out .= "  ret ptr %d\n";
        $out .= "}\n";
        // Reclaim a freed string base: recycle into its size-class bin (cap
        // 40/104 — the only pooled caps), else return to libc. Same safety as
        // free (only ever called at rc==0, i.e. no live references).
        $out .= "define void @__mir_str_reclaim(ptr %sbase) {\n";
        $out .= "entry:\n";
        $out .= $this->profBump(23);
        if ($darwin) {
            $out .= "  %q0 = load i64, ptr @__mir_strreclaim_count\n";
            $out .= "  %q1 = add i64 %q0, 1\n";
            $out .= "  store i64 %q1, ptr @__mir_strreclaim_count\n";
            $out .= "  %qmask = and i64 %q1, 1048575\n";
            $out .= "  %qdo = icmp eq i64 %qmask, 0\n";
            $out .= "  br i1 %qdo, label %pressure, label %inspect\n";
            $out .= "pressure:\n";
            $out .= "  %zone = call ptr @malloc_default_zone()\n";
            $out .= "  call i64 @malloc_zone_pressure_relief(ptr %zone, i64 0)\n";
            $out .= "  br label %inspect\n";
            $out .= "inspect:\n";
        }
        $out .= "  %capp = getelementptr inbounds i8, ptr %sbase, i64 " . $capAt . "\n";
        $out .= "  %cap = load i64, ptr %capp\n";
        $out .= "  %is0 = icmp eq i64 %cap, " . $p0c . "\n";
        $out .= "  br i1 %is0, label %p0, label %k1\n";
        $out .= "p0:\n";
        $out .= "  %pn0 = load i64, ptr @__mir_strpool0_n\n";
        $out .= "  %pfull0 = icmp uge i64 %pn0, " . $pmax . "\n";
        $out .= "  br i1 %pfull0, label %p0free, label %p0push\n";
        $out .= "p0push:\n";
        $out .= "  %o0 = load ptr, ptr @__mir_strpool0\n";
        $out .= "  store ptr %o0, ptr %sbase\n";
        $out .= "  store ptr %sbase, ptr @__mir_strpool0\n";
        $out .= "  %pn01 = add i64 %pn0, 1\n";
        $out .= "  store i64 %pn01, ptr @__mir_strpool0_n\n";
        $out .= "  ret void\n";
        $out .= "p0free:\n";
        $out .= "  br label %df\n";
        $out .= "k1:\n";
        $out .= "  %is1 = icmp eq i64 %cap, " . $p1c . "\n";
        $out .= "  br i1 %is1, label %p1, label %gchk\n";
        // A Generator frame is freed through here too (its header is a
        // string's, {@see \Compile\MemoryAbi::GENERATOR_TAG_MAGIC} in the cap
        // word): it lets go of what it holds first.
        $out .= "gchk:\n";
        $out .= "  %isgen = icmp eq i64 %cap, " . (string)\Compile\MemoryAbi::GENERATOR_TAG_MAGIC . "\n";
        $out .= "  br i1 %isgen, label %gen, label %df\n";
        $out .= "gen:\n";
        $out .= "  %gfr = getelementptr inbounds i8, ptr %sbase, i64 " . $H . "\n";
        $out .= "  call void @__mir_gen_destroy(ptr %gfr)\n";
        $out .= "  br label %df\n";
        $out .= "p1:\n";
        $out .= "  %pn1 = load i64, ptr @__mir_strpool1_n\n";
        $out .= "  %pfull1 = icmp uge i64 %pn1, " . $pmax . "\n";
        $out .= "  br i1 %pfull1, label %p1free, label %p1push\n";
        $out .= "p1push:\n";
        $out .= "  %o1 = load ptr, ptr @__mir_strpool1\n";
        $out .= "  store ptr %o1, ptr %sbase\n";
        $out .= "  store ptr %sbase, ptr @__mir_strpool1\n";
        $out .= "  %pn11 = add i64 %pn1, 1\n";
        $out .= "  store i64 %pn11, ptr @__mir_strpool1_n\n";
        $out .= "  ret void\n";
        $out .= "p1free:\n";
        $out .= "  br label %df\n";
        $out .= "df:\n";
        $out .= "  call void @free(ptr %sbase)\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        // `__mir_str_free`: the same reclaim for a base that is a STRING by
        // construction (cell tag 4, array keys, string buffers). It never
        // reaches `__mir_gen_destroy`, so it — and every release built on it —
        // cannot throw, and callers skip the exception check
        // ({@see \Compile\Mir\EhLowerIr}). A frame here is an emitter bug:
        // it traps: freeing the frame without its destroy would skip `finally`.
        $this->libcExtra['llvm.trap'] = 'declare void @llvm.trap()';
        $rcl = \substr($out, \strrpos($out, "define void @__mir_str_reclaim(ptr %sbase) {\n"));
        $out .= \str_replace(
            ['@__mir_str_reclaim(ptr %sbase)', "  call void @__mir_gen_destroy(ptr %gfr)\n  br label %df\n"],
            ['@__mir_str_free(ptr %sbase)', "  call void @llvm.trap()\n  unreachable\n"],
            $rcl);
        // The last reference to a Generator frame is gone. One that is not
        // finished (state ≥ 0: never started, or suspended at yield k) is
        // re-entered at `-2 - state`, where the resume function carries the exit
        // of a generator abandoned there ({@see EmitLlvmGenerator}) — the
        // `finally` blocks around the yield and the drops of its owned locals.
        // Then the header's own cells go: current@16, key@24, sent@40, retval@48,
        // and a closure generator's env@56 (0 for a named one: a no-op drop).
        $this->rt->needsTagged = true;
        $out .= "define void @__mir_gen_destroy(ptr %g) {\n";
        $out .= "entry:\n";
        $out .= "  %sp = getelementptr inbounds i8, ptr %g, i64 8\n";
        $out .= "  %s = load i64, ptr %sp\n";
        $out .= "  %live = icmp sge i64 %s, 0\n";
        $out .= "  br i1 %live, label %run, label %drop\n";
        $out .= "run:\n";
        $out .= "  %ds = sub i64 -2, %s\n";
        $out .= "  store i64 %ds, ptr %sp\n";
        $out .= "  %fnw = load i64, ptr %g\n";
        $out .= "  %fn = inttoptr i64 %fnw to ptr\n";
        $out .= "  call i64 %fn(ptr %g)\n";
        $out .= "  br label %drop\n";
        $out .= "drop:\n";
        foreach ([16, 24, 40, 48, 56] as $goff) {
            $gs = (string)$goff;
            $out .= "  %hp" . $gs . " = getelementptr inbounds i8, ptr %g, i64 " . $gs . "\n";
            $out .= "  %hv" . $gs . " = load i64, ptr %hp" . $gs . "\n";
            $out .= "  call void @__mir_cell_drop(i64 %hv" . $gs . ")\n";
        }
        $out .= "  ret void\n";
        $out .= "}\n";
        $out .= $this->lib->stringCore();
        if ($this->rt->needsArena) {
            $out .= "define ptr @__mir_str_alloc_arena(i64 %n) {\n";
            $out .= "entry:\n";
            $out .= $this->profBump(27);
            $out .= "  %t = add i64 %n, " . $H . "\n";
            $out .= "  %p = call ptr @__mir_arena_alloc(i64 %t)\n";
            $out .= "  %capp = getelementptr inbounds i8, ptr %p, i64 " . $capAt . "\n";
            $out .= "  store i64 %n, ptr %capp\n";
            $out .= "  %lenp = getelementptr inbounds i8, ptr %p, i64 " . $lenAt . "\n";
            $out .= "  %len0 = sub i64 %n, 1\n";
            $out .= "  store i64 %len0, ptr %lenp\n";
            $out .= "  %rcp = getelementptr inbounds i8, ptr %p, i64 " . $rcAt . "\n";
            $out .= "  store i64 -1, ptr %rcp\n";
            $out .= \Compile\Mir\StrHdr::fresh('%p', '%hashp');
            $out .= "  %d = getelementptr inbounds i8, ptr %p, i64 " . $H . "\n";
            $out .= "  ret ptr %d\n";
            $out .= "}\n";
            // Arena unified-array allocators (Debug::$arenaArrays; flag ⇒
            // needsArena so this lives inside the arena block). Mirror the
            // heap __mir_alloc_array_tagged / __mir_array_alloc, but bump the
            // base buffer from the arena and stamp ARRAY_TAG_ARENA so the rc
            // helpers bail (retain/release proceed only on ARRAY_TAG_MAGIC) and
            // the grow/promote/index paths route to the arena allocator. rc is
            // set to 1 (immaterial — retain/release bail on the tag — but a
            // stray cow sees rc<=1 and never clones/decrements). The arena
            // bulk-frees the whole buffer at scope exit; no free() ever runs.
            if (\Compile\Debug::$arenaArrays
                || \Compile\Debug::$memoryMode === \Compile\Debug::MEM_ARENA) {
            $atag = (string)\Compile\MemoryAbi::ARRAY_TAG_ARENA;
            $ahdr = (string)\Compile\MemoryAbi::ARRAY_HEADER_SIZE;
            $aesz = (string)\Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE;
            $acap = (string)\Compile\MemoryAbi::ARRAY_CAPACITY_OFFSET;
            $arc  = (string)\Compile\MemoryAbi::ARRAY_RC_OFFSET;
            $out .= "define ptr @__mir_alloc_array_tagged_arena(i64 %n) {\n";
            $out .= "entry:\n";
            $out .= $this->profBump(28);
            $out .= "  %t = add i64 %n, 8\n";
            $out .= "  %base = call ptr @__mir_arena_alloc(i64 %t)\n";
            $out .= "  store i64 " . $atag . ", ptr %base\n";
            $out .= "  %d = getelementptr inbounds i8, ptr %base, i64 8\n";
            $out .= "  ret ptr %d\n";
            $out .= "}\n";
            $out .= "define ptr @__mir_array_alloc_arena(i64 %capin) {\n";
            $out .= "entry:\n";
            $out .= "  %neg = icmp slt i64 %capin, 0\n";
            $out .= "  %cap = select i1 %neg, i64 0, i64 %capin\n";
            $out .= "  %body = mul i64 %cap, " . $aesz . "\n";
            $out .= "  %bytes = add i64 %body, " . $ahdr . "\n";
            $out .= "  %arr = call ptr @__mir_alloc_array_tagged_arena(i64 %bytes)\n";
            $out .= "  call ptr @memset(ptr %arr, i32 0, i64 " . $ahdr . ")\n";
            $out .= "  %capp = getelementptr inbounds i8, ptr %arr, i64 " . $acap . "\n";
            $out .= "  store i64 %cap, ptr %capp\n";
            $out .= "  %rcp = getelementptr inbounds i8, ptr %arr, i64 " . $arc . "\n";
            $out .= "  store i64 1, ptr %rcp\n";
            $out .= "  ret ptr %arr\n";
            $out .= "}\n";
            }
        }
        if ($this->rt->needsRc) {
            // Reference counting for escaping (RcHeap) vec / obj. Both
            // layouts carry the refcount at header[1] (offset 8): vec is
            // [len, rc, ...], obj is [class_id, rc, ...]. retain bumps it
            // on each extra owner (heap store / obj alias / container
            // element / capture); release drops it at scope exit and
            // frees at zero. Null-safe. Free is shallow (nested rc values
            // leak — recursive drop is a later step).
            // Self-routing retain: read the tag at ptr-8. RC_TAG_MAGIC ⇒
            // genuine obj/vec (rc at ptr+8). Otherwise the ptr is a string
            // (its rc IS the word at ptr-8); a wrong static type that sent a
            // string here can no longer corrupt ptr+8 (the misroute kill).
            $out .= "define void @__mir_rc_retain(ptr %p) {\n";
            $out .= "entry:\n";
            $out .= "  %z = icmp eq ptr %p, null\n";
            $out .= "  br i1 %z, label %done, label %check\n";
            $out .= "check:\n";
            $out .= "  %tagp = getelementptr i8, ptr %p, i64 -8\n";
            $out .= "  %tag = load i64, ptr %tagp\n";
            $out .= "  %isov = icmp eq i64 %tag, " . $magic . "\n";
            $out .= "  br i1 %isov, label %ov, label %str\n";
            $out .= "ov:\n";
            $out .= $this->profBump(3);
            $out .= "  %rcp = getelementptr i8, ptr %p, i64 8\n";
            $out .= "  %rc = load i64, ptr %rcp\n";
            $out .= "  %rc1 = add i64 %rc, 1\n";
            $out .= "  store i64 %rc1, ptr %rcp\n";
            if (\Compile\Debug::$ccTrace && $this->rt->needsCc) {
                $this->libcExtra['retaddr'] = 'declare ptr @llvm.returnaddress(i32)';
                $out .= "  %retra = call ptr @llvm.returnaddress(i32 0)\n";
                $out .= "  %retrc = call i64 @__cc_rcval(ptr %p)\n";
                $out .= $this->btNameIr('ret') . $this->ccTrace('ret', 'ptr %p, i64 %retrc, ptr %retra, ptr %retfn');
            }
            $out .= "  br label %done\n";
            $out .= "str:\n";
            $out .= "  %imm = icmp slt i64 %tag, 0\n";
            $out .= "  br i1 %imm, label %done, label %sinc\n";
            $out .= "sinc:\n";
            $out .= $this->strRcMisrouteGuard('%p', '%tag', 'rt');
            $out .= $this->profBump(50);
            $out .= "  %src1 = add i64 %tag, 1\n";
            $out .= "  store i64 %src1, ptr %tagp\n";
            $out .= "  br label %done\n";
            $out .= "done:\n";
            $out .= "  ret void\n";
            $out .= "}\n";
            // Self-routing release (obj path: recursive prop drop). Magic at
            // ptr-8 ⇒ obj/vec (rc@+8, drop_dispatch + free base=ptr-8). Else
            // the ptr is a string ⇒ its rc@ptr-8, free base=ptr-24 at zero
            // (the string header is [cap@-24, len@-16, rc@-8]; obj/vec base -8).
            $out .= $this->rcVerifyAliveFormat();
            $out .= $this->ccTraceGlobals();
            if (\Compile\Debug::$arrRcTrace) {
                $orcRaw = '[ORC] rel obj=%p rc=%lld';
                $out .= '@.orc.rel = private unnamed_addr constant ['
                    . (string)(\strlen($orcRaw) + 2) . ' x i8] c"' . $orcRaw . '\0A\00", align 1' . "\n";
            }
            $out .= $this->ccWeakHooks();
            $out .= "define void @__mir_rc_release(ptr %p) {\n";
            $out .= "entry:\n";
            $out .= "  %z = icmp eq ptr %p, null\n";
            $out .= "  br i1 %z, label %done, label %check\n";
            $out .= "check:\n";
            $out .= "  %tagp = getelementptr i8, ptr %p, i64 -8\n";
            $out .= "  %tag = load i64, ptr %tagp\n";
            $out .= "  %isov = icmp eq i64 %tag, " . $magic . "\n";
            $out .= "  br i1 %isov, label %ov, label %str\n";
            $out .= "ov:\n";
            $out .= $this->profBump(4);
            $out .= "  %rcp = getelementptr i8, ptr %p, i64 8\n";
            $out .= "  %rc = load i64, ptr %rcp\n";
            // ⚠ The rc WORD LAYOUT is an ABI fact, not a per-module option: the
            // live count is the SIGNED low-56-bit field and the top byte carries
            // the collector's color / buffered bits. This test must therefore
            // read the field the same way in EVERY module.
            //
            // It did not. The zero test used to be a raw `icmp sle i64 %rc1, 0`
            // unless THIS module needed the collector — and `__mir_rc_release`
            // is `linkonce_odr`, so a program links ONE of the two disagreeing
            // bodies. An object created inside `lib/manticore_stdlib.o` (built
            // WITH the collector) carries a word like `0x8100000000000005`,
            // which as a raw i64 is NEGATIVE: the collector-less copy freed it
            // on the FIRST drop, at refcount 5. That is the stream_select loop's
            // dead \Resource — an lldb watchpoint on the rc word caught the
            // decrement 6→5 and the free in the same call. It was invisible at
            // -O0, under MANTICORE_DEBUG_VERIFY and in --memory=arena, because
            // each of those changes which copy or inlining survives.
            $out .= $this->rcVerifyAlive();
            $out .= "  %rc1 = sub i64 %rc, 1\n";
            $out .= "  store i64 %rc1, ptr %rcp\n";
            if (\Compile\Debug::$ccTrace && $this->rt->needsCc) {
                $this->libcExtra['retaddr'] = 'declare ptr @llvm.returnaddress(i32)';
                $out .= "  %relra = call ptr @llvm.returnaddress(i32 0)\n";
                $out .= "  %relrc = call i64 @__cc_rcval(ptr %p)\n";
                $out .= $this->btNameIr('rel') . $this->ccTrace('rel', 'ptr %p, i64 %relrc, ptr %relra, ptr %relfn');
            }
            if (\Compile\Debug::$arrRcTrace) {
                // The OBJECT half of the rc trace. The array half proved every
                // token buffer reaches rc 0 with an element-walking release, so
                // the remaining question is one level down: what each ELEMENT's
                // rc actually does. Same flag — the two halves are one story.
                $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.orc.rel, ptr %p, i64 %rc1)\n";
            }
            $out .= "  %rcsh = shl i64 %rc1, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
            $out .= "  %rcsig = ashr i64 %rcsh, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
            $out .= "  %zero = icmp sle i64 %rcsig, 0\n";
            $out .= "  br i1 %zero, label %free, label %keep\n";
            $out .= "keep:\n";
            // On `rc>0` after a dec the object MIGHT be a cycle root (Bacon-Rajan
            // PossibleRoot). The collector's hooks are WEAK: this body is
            // linkonce_odr and must read the same in every module, and one
            // without the collector finds them null ({@see ccWeakHooks}).
            //
            // The color sits in the word just decremented: an object already
            // PURPLE (buffered) or GREEN (acyclic class) is one `cc_add_root`
            // would leave untouched, so it never makes the call — 581M of the
            // self-compile's root pushes were purple no-ops.
            // PURPLE and GREEN differ in one color bit, so one mask with that
            // bit cleared tests both: (word & mask) == PURPLE << shift.
            $sh = \Compile\MemoryAbi::COLOR_SHIFT;
            $colDiff = \Compile\MemoryAbi::COLOR_PURPLE ^ \Compile\MemoryAbi::COLOR_GREEN;
            if (($colDiff & ($colDiff - 1)) !== 0) { throw new \LogicException("PURPLE/GREEN must differ in one color bit"); }
            $out .= "  %kcm = and i64 %rc1, " . (string)(\Compile\MemoryAbi::COLOR_MASK & ~($colDiff << $sh)) . "\n";
            $out .= "  %kskip = icmp eq i64 %kcm, " . (string)(\Compile\MemoryAbi::COLOR_PURPLE << $sh) . "\n";
            $out .= "  %ccon0 = icmp ne ptr @__manticore_cc_add_root, null\n";
            $out .= "  %kgo = xor i1 %kskip, true\n";
            $out .= "  %ccon = and i1 %ccon0, %kgo\n";
            $out .= "  br i1 %ccon, label %addroot, label %done\n";
            $out .= "addroot:\n";
            $out .= "  call void @__manticore_cc_add_root(ptr %p)\n";
            $out .= "  br label %done\n";
            $out .= "free:\n";
            // A *buffered* object leaves the root buffer first ({@see ccUnrootIr}),
            // else the candidate list dangles; the collector keeps it only during
            // a collection. The bit is never set in a program that never buffers.
            $out .= "  %bufb = and i64 %rc1, " . (string)\Compile\MemoryAbi::BUFFERED_MASK . "\n";
            $out .= "  %isbuf = icmp ne i64 %bufb, 0\n";
            $out .= "  br i1 %isbuf, label %blocked, label %dofree\n";
            $out .= "blocked:\n";
            $out .= $this->ccTrace('blocked', 'ptr %p');
            // Through the weak hook for the same linkonce_odr reason as the root push.
            $out .= "  %ccdd = icmp ne ptr @__manticore_cc_unroot, null\n";
            $out .= "  br i1 %ccdd, label %bdrop, label %done\n";
            $out .= "bdrop:\n";
            $out .= "  %unrooted = call i1 @__manticore_cc_unroot(ptr %p)\n";
            $out .= "  br i1 %unrooted, label %dofree, label %done\n";
            $out .= "dofree:\n";
            if ($this->rt->needsCc) { $out .= $this->ccTrace('rcfree', 'ptr %p'); }
            $out .= $this->profBump(25);
            // Recursive drop: release this object's obj-typed properties
            // before freeing it, so nested objects don't leak.
            $out .= "  call void @__mir_drop_dispatch(ptr %p)\n";
            // A destructor that resurrected the object left rc > 0: it lives on.
            $out .= "  %rwp2 = getelementptr i8, ptr %p, i64 8\n";
            $out .= "  %rw2 = load i64, ptr %rwp2\n";
            $out .= "  %rsh2 = shl i64 %rw2, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
            $out .= "  %rsg2 = ashr i64 %rsh2, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
            $out .= "  %alive2 = icmp sgt i64 %rsg2, 0\n";
            $out .= "  br i1 %alive2, label %done, label %reallyfree\n";
            $out .= "reallyfree:\n";
            $out .= "  call void @__mir_obj_handle_free(ptr %p)\n";
            $out .= "  %obase = getelementptr i8, ptr %p, i64 -8\n";
            $out .= $this->poolFreeCall('%obase');
            $out .= "  br label %done\n";
            $out .= "str:\n";
            $out .= "  %imm = icmp slt i64 %tag, 0\n";
            $out .= "  br i1 %imm, label %done, label %sdec\n";
            $out .= "sdec:\n";
            $out .= $this->strRcMisrouteGuard('%p', '%tag', 'rl');
            $out .= $this->profBump(51);
            $out .= "  %src1 = sub i64 %tag, 1\n";
            $out .= "  store i64 %src1, ptr %tagp\n";
            $out .= "  %szero = icmp sle i64 %src1, 0\n";
            $out .= "  br i1 %szero, label %sfree, label %done\n";
        $out .= "sfree:\n";
        $out .= "  %sbase = getelementptr i8, ptr %tagp, i64 -" . (string)\Compile\MemoryAbi::STRING_RC_AT . "\n";
        $out .= "  call void @__mir_str_reclaim(ptr %sbase)\n";
            $out .= "  br label %done\n";
            $out .= "done:\n";
            $out .= "  ret void\n";
            $out .= "}\n";
            $out .= $this->dropRuntime();
            if ($this->rt->needsCc) { $out .= $this->ccRuntime(); }
            elseif ($this->rt->needsGcFlag) {
                $out .= "@__manticore_cc_gcoff = linkonce_odr global i64 0\n";
                $out .= "@__manticore_cc_count = linkonce_odr global i64 0\n";
                $out .= "@__manticore_cc_ocount = linkonce_odr global i64 0\n";
            }
        }
        // Unconditional: `__mir_cell_retain` / `__mir_cell_drop` reach a
        // closure env boxed as an object, and they are emitted in every module.
        $out .= $this->closureRcRuntime();
        if ($this->rt->needsStrRc) {
            // String rc: the rc word (ptr-8) holds the count; cap@-16
            // precedes it. Immortal strings (literals, arena) carry -1 and
            // are skipped by both ops, so retain never writes read-only
            // memory and release never frees an arena buffer. Heap strings
            // free the malloc base (data ptr - 16) at zero.
            // Self-routing too: a misrouted obj/vec (tag = magic at ptr-8)
            // must take the rc@+8 path, never write the tag word.
            if (\Compile\Debug::$arrRcTrace) {
                // The STRING half of the rc trace. `[ARC]` answers what a
                // BUFFER's rc did and `[ORC]` what an object's did; the
                // question a buffer's element walk raises is one level below
                // both — how many refs the element itself was given, and by
                // whom. Without it an over-release inside an element walk can
                // only be counted, never attributed.
                foreach ([['ret', 'ret'], ['rel', 'rel']] as $sp) {
                    $sraw = '[SRC] ' . $sp[1] . ' str=%p rc=%lld fn=%s';
                    $out .= '@.src.' . $sp[0] . ' = private unnamed_addr constant ['
                        . (string)(\strlen($sraw) + 2) . ' x i8] c"' . $sraw . '\0A\00", align 1' . "\n";
                }
            }
            if (\Compile\Debug::$verify) {
                $mraw = '[VERIFY] str rc misroute: the word at p-8 is not a count (a slot address 8 past a pointer field?) p=%p word=%p ret=%p';
                $out .= '@.vfy.strmis = private unnamed_addr constant ['
                    . (string)(\strlen($mraw) + 2) . ' x i8] c"' . $mraw . '\0A\00", align 1' . "\n";
                $rraw = '[VERIFY] str_retain: rc == 0 (retaining a freed string) str=%p rc=%lld';
                $out .= '@.vfy.strret = private unnamed_addr constant ['
                    . (string)(\strlen($rraw) + 2) . ' x i8] c"' . $rraw . '\0A\00", align 1' . "\n";
            }
            $out .= "define void @__mir_rc_retain_str(ptr %p) {\n";
            $out .= "entry:\n";
            if (\Compile\Debug::$ccTrace) {
                $this->libcExtra['retaddr'] = 'declare ptr @llvm.returnaddress(i32)';
                $out .= "  %sra = call ptr @llvm.returnaddress(i32 0)\n";
                $out .= $this->btNameIr('sret')
                    . $this->ccTrace('sret', 'ptr %p, ptr %sra, ptr %sretfn');
            }
            $out .= "  %z = icmp eq ptr %p, null\n";
            $out .= "  br i1 %z, label %done, label %hdr\n";
            $out .= "hdr:\n";
            $out .= "  %h = getelementptr inbounds i8, ptr %p, i64 -8\n";
            $out .= "  %rc = load i64, ptr %h\n";
            $out .= "  %isov = icmp eq i64 %rc, " . $magic . "\n";
            $out .= "  br i1 %isov, label %ov, label %strchk\n";
            $out .= "ov:\n";
            $out .= $this->profBump(48);
            $out .= "  %rcp = getelementptr i8, ptr %p, i64 8\n";
            $out .= "  %orc = load i64, ptr %rcp\n";
            $out .= "  %orc1 = add i64 %orc, 1\n";
            $out .= "  store i64 %orc1, ptr %rcp\n";
            $out .= "  br label %done\n";
            $out .= "strchk:\n";
            $out .= "  %imm = icmp slt i64 %rc, 0\n";
            $out .= "  br i1 %imm, label %done, label %inc\n";
            $out .= "inc:\n";
            $out .= $this->strRcMisrouteGuard('%p', '%rc', 'srt');
            // The RETAIN half of the guard the release has had since the
            // string path got one. A dead string is reached here at rc 0 —
            // an immortal is rc < 0 and was routed away above — and taking a
            // reference to it is the FIRST illegal touch; without this the
            // program runs on until some later release trips the rc <= 0
            // check, which names a site that only inherited the corruption.
            if (\Compile\Debug::$verify) {
                $out .= "  %vrbad = icmp eq i64 %rc, 0\n";
                $out .= "  br i1 %vrbad, label %vrfail, label %vrok\n";
                $out .= "vrfail:\n";
                if ($this->rt->needsOutBuf) { $out .= "  call void @__mir_out_flush()\n"; }
                $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.vfy.strret, ptr %p, i64 %rc)\n";
                $out .= "  call void @abort()\n";
                $out .= "  unreachable\n";
                $out .= "vrok:\n";
            }
            $out .= $this->profBump(1);
            $out .= "  %rc1 = add i64 %rc, 1\n";
            $out .= "  store i64 %rc1, ptr %h\n";
            if (\Compile\Debug::$arrRcTrace) {
                $out .= "  %srcretfn = call ptr @__mir_bt_top()\n";
                $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.src.ret, ptr %p, i64 %rc1, ptr %srcretfn)\n";
            }
            $out .= "  br label %done\n";
            $out .= "done:\n";
            $out .= "  ret void\n";
            $out .= "}\n";
            if (\Compile\Debug::$verify) {
                $raw = '[VERIFY] str_release: rc <= 0 (double release / UAF) str=%p rc=%lld';
                $out .= '@.vfy.strrc = private unnamed_addr constant ['
                    . (string)(\strlen($raw) + 2) . ' x i8] c"' . $raw . '\0A\00", align 1' . "\n";
            }
            // Self-routing: misrouted obj/vec (tag at ptr-8) → rc@+8 path
            // (no drop_dispatch — a leak is safe; never corrupt the tag).
            $out .= "define void @__mir_rc_release_str(ptr %p) {\n";
            $out .= "entry:\n";
            if (\Compile\Debug::$ccTrace) {
                $this->libcExtra['retaddr'] = 'declare ptr @llvm.returnaddress(i32)';
                $out .= "  %srb = call ptr @llvm.returnaddress(i32 0)\n";
                $out .= $this->btNameIr('srel')
                    . $this->ccTrace('srel', 'ptr %p, ptr %srb, ptr %srelfn');
            }
            $out .= "  %z = icmp eq ptr %p, null\n";
            $out .= "  br i1 %z, label %done, label %hdr\n";
            $out .= "hdr:\n";
            $out .= "  %h = getelementptr inbounds i8, ptr %p, i64 -8\n";
            $out .= "  %rc = load i64, ptr %h\n";
            $out .= "  %isov = icmp eq i64 %rc, " . $magic . "\n";
            $out .= "  br i1 %isov, label %ov, label %strchk\n";
            $out .= "ov:\n";
            $out .= $this->profBump(49);
            $out .= "  %rcp = getelementptr i8, ptr %p, i64 8\n";
            $out .= "  %orc = load i64, ptr %rcp\n";
            $out .= "  %orc1 = sub i64 %orc, 1\n";
            $out .= "  store i64 %orc1, ptr %rcp\n";
            $out .= "  %ozero = icmp sle i64 %orc1, 0\n";
            $out .= "  br i1 %ozero, label %ovfree, label %done\n";
            $out .= "ovfree:\n";
            $out .= $this->poolFreeCall('%h');
            $out .= "  br label %done\n";
            $out .= "strchk:\n";
            $out .= "  %imm = icmp slt i64 %rc, 0\n";
            $out .= "  br i1 %imm, label %done, label %dec\n";
            $out .= "dec:\n";
            $out .= $this->strRcMisrouteGuard('%p', '%rc', 'srl');
            $out .= $this->profBump(2);
            // The array path has had an rc<=0 guard since forever; the STRING
            // path had none, so a string double-release just corrupted the
            // freelist somewhere else entirely. Same guard, same abort.
            if (\Compile\Debug::$verify) {
                $fmt = '@.vfy.strrc';
                $out .= "  %vbad = icmp sle i64 %rc, 0\n";
                $out .= "  br i1 %vbad, label %vfail, label %vok\n";
                $out .= "vfail:\n";
                // Drain stdout first — abort() discards the stdio buffer, so
                // without this the output leading up to the over-release is lost
                // and the trace reads as if nothing had been printed.
                if ($this->rt->needsOutBuf) { $out .= "  call void @__mir_out_flush()\n"; }
                $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr " . $fmt . ", ptr %p, i64 %rc)\n";
                $out .= "  call void @abort()\n";
                $out .= "  unreachable\n";
                $out .= "vok:\n";
            }
            $out .= "  %rc1 = sub i64 %rc, 1\n";
            $out .= "  store i64 %rc1, ptr %h\n";
            if (\Compile\Debug::$arrRcTrace) {
                $out .= "  %srcrelfn = call ptr @__mir_bt_top()\n";
                $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.src.rel, ptr %p, i64 %rc1, ptr %srcrelfn)\n";
            }
            $out .= "  %zero = icmp sle i64 %rc1, 0\n";
            $out .= "  br i1 %zero, label %free, label %done\n";
            $out .= "free:\n";
            $out .= "  %sbase = getelementptr i8, ptr %h, i64 -" . (string)\Compile\MemoryAbi::STRING_RC_AT . "\n";
            $out .= "  call void @__mir_str_reclaim(ptr %sbase)\n";
            $out .= "  br label %done\n";
            $out .= "done:\n";
            $out .= "  ret void\n";
            $out .= "}\n";
            // `__mir_rc_release_s`: the release of a value that is a string by
            // construction, over `__mir_str_free` — nothrow (see there).
            $rel = \substr($out, \strrpos($out, "define void @__mir_rc_release_str(ptr %p) {\n"));
            $out .= \str_replace(
                ['@__mir_rc_release_str(ptr %p)', '@__mir_str_reclaim('],
                ['@__mir_rc_release_s(ptr %p)', '@__mir_str_free('],
                $rel);
        }
        if (!$this->rt->needsArena) {
            return $out;
        }
        // ── Bump-pointer arena (chunk chain + LIFO scope marks) ──
        // Chunk: [i64 next, i64 cap, i64 used, data...]; header = 24B.
        // alloc bumps `used`; a new chunk is malloc'd only when the
        // current one (and any already-linked spare) is full. enter saves
        // (chunk, used); leave restores them and zeroes spare chunks for
        // reuse — bulk free in O(spilled chunks), no per-object tracking.
        // linkonce_odr (NOT internal): the arena runtime helpers are
        // linkonce_odr and dedup to one copy across user.o + stdlib.o. The
        // STATE they touch must coalesce to one address too — else at -O2 a
        // helper inlined into stdlib.o bumps stdlib's own internal cursor
        // while the deduped function uses user.o's → split arena → flaky
        // heap corruption under heavy allocation. linkonce_odr is a no-op for
        // a lone .o (single coalesced symbol == old internal behavior).
        $out .= "@__mir_arena_head  = linkonce_odr global ptr null\n";
        $out .= "@__mir_arena_cur   = linkonce_odr global ptr null\n";
        $out .= "@__mir_arena_marks = linkonce_odr global ptr null\n";
        $out .= "@__mir_arena_sp    = linkonce_odr global i64 0\n";
        $out .= "@__mir_arena_mcap  = linkonce_odr global i64 0\n";
        // alloc: round to 16, bump current chunk, else reuse/append a chunk.
        $out .= "define ptr @__mir_arena_alloc(i64 %sz) {\n";
        $out .= "entry:\n";
        $out .= "  %a1 = add i64 %sz, 15\n";
        $out .= "  %sz16 = and i64 %a1, -16\n";
        $out .= "  br label %retry\n";
        $out .= "retry:\n";
        $out .= "  %cur = load ptr, ptr @__mir_arena_cur\n";
        $out .= "  %curnull = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %curnull, label %need, label %havecur\n";
        $out .= "havecur:\n";
        $out .= "  %usedp = getelementptr i8, ptr %cur, i64 16\n";
        $out .= "  %used = load i64, ptr %usedp\n";
        $out .= "  %capp = getelementptr i8, ptr %cur, i64 8\n";
        $out .= "  %cap = load i64, ptr %capp\n";
        $out .= "  %end = add i64 %used, %sz16\n";
        $out .= "  %fits = icmp ule i64 %end, %cap\n";
        $out .= "  br i1 %fits, label %alloc, label %need\n";
        $out .= "alloc:\n";
        $out .= "  %datab = getelementptr i8, ptr %cur, i64 24\n";
        $out .= "  %p = getelementptr i8, ptr %datab, i64 %used\n";
        $out .= "  store i64 %end, ptr %usedp\n";
        $out .= "  ret ptr %p\n";
        $out .= "need:\n";
        $out .= "  br i1 %curnull, label %fromhead, label %fromnext\n";
        $out .= "fromhead:\n";
        $out .= "  %head = load ptr, ptr @__mir_arena_head\n";
        $out .= "  %headnull = icmp eq ptr %head, null\n";
        $out .= "  br i1 %headnull, label %newchunk, label %reuseh\n";
        $out .= "reuseh:\n";
        $out .= "  %hu = getelementptr i8, ptr %head, i64 16\n";
        $out .= "  store i64 0, ptr %hu\n";
        $out .= "  store ptr %head, ptr @__mir_arena_cur\n";
        $out .= "  br label %retry\n";
        $out .= "fromnext:\n";
        $out .= "  %nxp = getelementptr i8, ptr %cur, i64 0\n";
        $out .= "  %nx = load ptr, ptr %nxp\n";
        $out .= "  %nxnull = icmp eq ptr %nx, null\n";
        // The next chunk doubles this one, up to the 64 KiB ceiling. Computed
        // here because %cur is null on the other edge into newchunk.
        $out .= "  %ccapp = getelementptr i8, ptr %cur, i64 8\n";
        $out .= "  %curcap = load i64, ptr %ccapp\n";
        $out .= "  %grow = shl i64 %curcap, 1\n";
        $out .= "  %growbig = icmp ugt i64 %grow, 65536\n";
        $out .= "  %grown = select i1 %growbig, i64 65536, i64 %grow\n";
        $out .= "  br i1 %nxnull, label %newchunk, label %reusen\n";
        $out .= "reusen:\n";
        $out .= "  %nu = getelementptr i8, ptr %nx, i64 16\n";
        $out .= "  store i64 0, ptr %nu\n";
        $out .= "  store ptr %nx, ptr @__mir_arena_cur\n";
        $out .= "  br label %retry\n";
        $out .= "newchunk:\n";
        // An arena's FIRST chunk is small and every later one doubles it, to a
        // 64 KiB ceiling. Every fiber runs on its own arena (prelude/fiber.php:10
        // — a fresh ctx zeroes these globals), so a flat 64 KiB minimum was 64 KiB
        // of first-touch per concurrent task, which at tens of thousands of tasks
        // is the dominant per-task cost. A light task never leaves the first 4 KiB;
        // an allocation-heavy one pays four extra mallocs to reach the same
        // ceiling, and chunks are retained and reused, so the ramp is paid once
        // per arena lifetime.
        $out .= "  %base = phi i64 [ 4096, %fromhead ], [ %grown, %fromnext ]\n";
        // A big alloc gets 2x slack so a vec that outgrew its chunk (the
        // append-realloc copy path) has headroom to extend in place on the
        // next appends — otherwise an exact-sized chunk is full on arrival
        // and every further append re-copies to a fresh chunk (O(n^2)).
        $out .= "  %big = icmp ugt i64 %sz16, 65536\n";
        $out .= "  %dbl = shl i64 %sz16, 1\n";
        // %ncap >= %sz16 unconditionally: it is the loop invariant of the retry
        // edge, and a chunk that cannot hold the request spins instead of failing.
        $out .= "  %basefits = icmp uge i64 %base, %sz16\n";
        $out .= "  %small = select i1 %basefits, i64 %base, i64 %sz16\n";
        $out .= "  %ncap = select i1 %big, i64 %dbl, i64 %small\n";
        $out .= "  %tot = add i64 %ncap, 24\n";
        $out .= "  %chunk = call ptr @malloc(i64 %tot)\n";
        $out .= "  store ptr null, ptr %chunk\n";
        $out .= "  %ccap = getelementptr i8, ptr %chunk, i64 8\n";
        $out .= "  store i64 %ncap, ptr %ccap\n";
        $out .= "  %cused = getelementptr i8, ptr %chunk, i64 16\n";
        $out .= "  store i64 0, ptr %cused\n";
        $out .= "  br i1 %curnull, label %sethead, label %linkcur\n";
        $out .= "sethead:\n";
        $out .= "  store ptr %chunk, ptr @__mir_arena_head\n";
        $out .= "  store ptr %chunk, ptr @__mir_arena_cur\n";
        $out .= "  br label %retry\n";
        $out .= "linkcur:\n";
        $out .= "  store ptr %chunk, ptr %cur\n";
        $out .= "  store ptr %chunk, ptr @__mir_arena_cur\n";
        $out .= "  br label %retry\n";
        $out .= "}\n";
        // realloc: in-place extend when `old` is the chunk's last alloc
        // (the tight append loop), else bump a fresh block + memcpy.
        $out .= "define ptr @__mir_arena_realloc(ptr %old, i64 %oldsz, i64 %newsz) {\n";
        $out .= "entry:\n";
        $out .= "  %cur = load ptr, ptr @__mir_arena_cur\n";
        $out .= "  %curnull = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %curnull, label %copy, label %trylast\n";
        $out .= "trylast:\n";
        $out .= "  %datab = getelementptr i8, ptr %cur, i64 24\n";
        $out .= "  %usedp = getelementptr i8, ptr %cur, i64 16\n";
        $out .= "  %used = load i64, ptr %usedp\n";
        $out .= "  %curend = getelementptr i8, ptr %datab, i64 %used\n";
        $out .= "  %ao = add i64 %oldsz, 15\n";
        $out .= "  %old16 = and i64 %ao, -16\n";
        $out .= "  %oldend = getelementptr i8, ptr %old, i64 %old16\n";
        $out .= "  %islast = icmp eq ptr %oldend, %curend\n";
        $out .= "  %ge = icmp uge ptr %old, %datab\n";
        $out .= "  %both = and i1 %islast, %ge\n";
        $out .= "  br i1 %both, label %inplace, label %copy\n";
        $out .= "inplace:\n";
        $out .= "  %an = add i64 %newsz, 15\n";
        $out .= "  %new16 = and i64 %an, -16\n";
        $out .= "  %capp = getelementptr i8, ptr %cur, i64 8\n";
        $out .= "  %cap = load i64, ptr %capp\n";
        $out .= "  %oldi = ptrtoint ptr %old to i64\n";
        $out .= "  %datai = ptrtoint ptr %datab to i64\n";
        $out .= "  %oldoff = sub i64 %oldi, %datai\n";
        $out .= "  %nused = add i64 %oldoff, %new16\n";
        $out .= "  %room = icmp ule i64 %nused, %cap\n";
        $out .= "  br i1 %room, label %extend, label %copy\n";
        $out .= "extend:\n";
        $out .= "  store i64 %nused, ptr %usedp\n";
        $out .= "  ret ptr %old\n";
        $out .= "copy:\n";
        $out .= "  %an2 = add i64 %newsz, 15\n";
        $out .= "  %nz = and i64 %an2, -16\n";
        $out .= "  %np = call ptr @__mir_arena_alloc(i64 %nz)\n";
        $out .= "  call ptr @memcpy(ptr %np, ptr %old, i64 %oldsz)\n";
        $out .= "  ret ptr %np\n";
        $out .= "}\n";
        // enter: push (cur, cur.used) as a scope mark (2 i64 each).
        $out .= "define void @__mir_arena_enter() {\n";
        $out .= "entry:\n";
        $out .= "  %cur = load ptr, ptr @__mir_arena_cur\n";
        $out .= "  %curnull = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %curnull, label %uz, label %ul\n";
        $out .= "ul:\n";
        $out .= "  %up = getelementptr i8, ptr %cur, i64 16\n";
        $out .= "  %u = load i64, ptr %up\n";
        $out .= "  br label %m\n";
        $out .= "uz:\n";
        $out .= "  br label %m\n";
        $out .= "m:\n";
        $out .= "  %used = phi i64 [0, %uz], [%u, %ul]\n";
        $out .= "  %sp = load i64, ptr @__mir_arena_sp\n";
        $out .= "  %mcap = load i64, ptr @__mir_arena_mcap\n";
        $out .= "  %full = icmp sge i64 %sp, %mcap\n";
        $out .= "  br i1 %full, label %grow, label %store\n";
        $out .= "grow:\n";
        $out .= "  %z = icmp eq i64 %mcap, 0\n";
        $out .= "  %m2 = mul i64 %mcap, 2\n";
        $out .= "  %ncap = select i1 %z, i64 16, i64 %m2\n";
        $out .= "  %nb = mul i64 %ncap, 16\n";
        $out .= "  %oldm = load ptr, ptr @__mir_arena_marks\n";
        $out .= "  %newm = call ptr @realloc(ptr %oldm, i64 %nb)\n";
        $out .= "  store ptr %newm, ptr @__mir_arena_marks\n";
        $out .= "  store i64 %ncap, ptr @__mir_arena_mcap\n";
        $out .= "  br label %store\n";
        $out .= "store:\n";
        $out .= "  %marks = load ptr, ptr @__mir_arena_marks\n";
        $out .= "  %base = mul i64 %sp, 2\n";
        $out .= "  %s0 = getelementptr i64, ptr %marks, i64 %base\n";
        $out .= "  %curi = ptrtoint ptr %cur to i64\n";
        $out .= "  store i64 %curi, ptr %s0\n";
        $out .= "  %b1 = add i64 %base, 1\n";
        $out .= "  %s1 = getelementptr i64, ptr %marks, i64 %b1\n";
        $out .= "  store i64 %used, ptr %s1\n";
        $out .= "  %sp1 = add i64 %sp, 1\n";
        $out .= "  store i64 %sp1, ptr @__mir_arena_sp\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        // leave: pop mark, restore cur + its used, zero spare chunks.
        $out .= "define void @__mir_arena_leave() {\n";
        $out .= "entry:\n";
        $out .= "  %sp = load i64, ptr @__mir_arena_sp\n";
        $out .= "  %sp1 = sub i64 %sp, 1\n";
        $out .= "  store i64 %sp1, ptr @__mir_arena_sp\n";
        $out .= "  %marks = load ptr, ptr @__mir_arena_marks\n";
        $out .= "  %base = mul i64 %sp1, 2\n";
        $out .= "  %s0 = getelementptr i64, ptr %marks, i64 %base\n";
        $out .= "  %mchunki = load i64, ptr %s0\n";
        $out .= "  %b1 = add i64 %base, 1\n";
        $out .= "  %s1 = getelementptr i64, ptr %marks, i64 %b1\n";
        $out .= "  %mused = load i64, ptr %s1\n";
        $out .= "  %mchunk = inttoptr i64 %mchunki to ptr\n";
        $out .= "  store ptr %mchunk, ptr @__mir_arena_cur\n";
        $out .= "  %mnull = icmp eq ptr %mchunk, null\n";
        $out .= "  br i1 %mnull, label %sh, label %sn\n";
        $out .= "sn:\n";
        $out .= "  %up = getelementptr i8, ptr %mchunk, i64 16\n";
        $out .= "  store i64 %mused, ptr %up\n";
        $out .= "  %np0 = load ptr, ptr %mchunk\n";
        $out .= "  br label %zloop\n";
        $out .= "sh:\n";
        $out .= "  %h0 = load ptr, ptr @__mir_arena_head\n";
        $out .= "  br label %zloop\n";
        $out .= "zloop:\n";
        $out .= "  %c = phi ptr [%np0, %sn], [%h0, %sh], [%cn, %zbody]\n";
        $out .= "  %cnull = icmp eq ptr %c, null\n";
        $out .= "  br i1 %cnull, label %fin, label %zbody\n";
        $out .= "zbody:\n";
        $out .= "  %cu = getelementptr i8, ptr %c, i64 16\n";
        $out .= "  store i64 0, ptr %cu\n";
        $out .= "  %cn = load ptr, ptr %c\n";
        $out .= "  br label %zloop\n";
        $out .= "fin:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        // unwind: a try landing pops the marks of the frames a throw skipped
        // (their `leave` never ran) and rewinds to the first one's entry.
        $out .= "define void @__mir_arena_unwind(i64 %sp0) {\n";
        $out .= "entry:\n";
        $out .= "  %sp = load i64, ptr @__mir_arena_sp\n";
        $out .= "  %more = icmp sgt i64 %sp, %sp0\n";
        $out .= "  br i1 %more, label %pop, label %done\n";
        $out .= "pop:\n";
        $out .= "  %sp1 = add i64 %sp0, 1\n";
        $out .= "  store i64 %sp1, ptr @__mir_arena_sp\n";
        $out .= "  call void @__mir_arena_leave()\n";
        $out .= "  br label %done\n";
        $out .= "done:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        if ($this->rt->needsArenaReset) {
            // Per-loop iteration reset: save the bump position before the
            // loop, restore it at the top of each iteration so confined
            // (Arena) temporaries built in the body are reclaimed instead
            // of accumulating in the whole-frame scope. Restore mirrors
            // `leave`'s tail (restore cur + used, zero spare chunks for
            // reuse) but takes the mark as args — no mark-stack push, so
            // `return` / `break` stay balanced (the frame `leave` cleans up).
            $out .= "define i64 @__mir_arena_used() {\n";
            $out .= "entry:\n";
            $out .= "  %cur = load ptr, ptr @__mir_arena_cur\n";
            $out .= "  %n = icmp eq ptr %cur, null\n";
            $out .= "  br i1 %n, label %z, label %l\n";
            $out .= "l:\n";
            $out .= "  %up = getelementptr i8, ptr %cur, i64 16\n";
            $out .= "  %u = load i64, ptr %up\n";
            $out .= "  ret i64 %u\n";
            $out .= "z:\n";
            $out .= "  ret i64 0\n";
            $out .= "}\n";
            $out .= "define void @__mir_arena_restore(ptr %mchunk, i64 %mused) {\n";
            $out .= "entry:\n";
            $out .= "  store ptr %mchunk, ptr @__mir_arena_cur\n";
            $out .= "  %mnull = icmp eq ptr %mchunk, null\n";
            $out .= "  br i1 %mnull, label %sh, label %sn\n";
            $out .= "sn:\n";
            $out .= "  %up = getelementptr i8, ptr %mchunk, i64 16\n";
            $out .= "  store i64 %mused, ptr %up\n";
            $out .= "  %np0 = load ptr, ptr %mchunk\n";
            $out .= "  br label %zloop\n";
            $out .= "sh:\n";
            $out .= "  %h0 = load ptr, ptr @__mir_arena_head\n";
            $out .= "  br label %zloop\n";
            $out .= "zloop:\n";
            $out .= "  %c = phi ptr [%np0, %sn], [%h0, %sh], [%cn, %zbody]\n";
            $out .= "  %cnull = icmp eq ptr %c, null\n";
            $out .= "  br i1 %cnull, label %fin2, label %zbody\n";
            $out .= "zbody:\n";
            $out .= "  %cu = getelementptr i8, ptr %c, i64 16\n";
            $out .= "  store i64 0, ptr %cu\n";
            $out .= "  %cn = load ptr, ptr %c\n";
            $out .= "  br label %zloop\n";
            $out .= "fin2:\n";
            $out .= "  ret void\n";
            $out .= "}\n";
        }
        return $out;
    }

    /**
     * `__mir_closure_retain` / `__mir_closure_release` — the lifetime of a
     * CAPTURING closure env `[MAGIC@-32, retain@-24, drop@-16, rc@-8][fn, caps…]`
     * ({@see \Compile\MemoryAbi::CLOSURE_TAG_MAGIC}).
     *
     * Both self-guard on the magic, so a `Closure`-typed value that is NOT one
     * of our capturing envs — a first-class callable, a rebound copy, anything
     * a future producer invents — is left completely alone: the old
     * never-freed behaviour, which leaks but cannot corrupt. The per-closure
     * `drop` releases exactly the captures the literal retained (it is
     * generated beside the closure body, from the same type switch), so the
     * two halves cannot drift.
     *
     * ⚠ The guard is a HEURISTIC read, not a proof ({@see \Compile\MemoryAbi::
     * ARRAY_REPR_CLO}): a `callable` slot's string / array word is told apart
     * only by its `p-32` bytes not being the exact magic.
     * The magic lives 32 bytes BEFORE the value pointer, so both helpers
     * read `p-32` on a pointer that might not have a header. That is the same
     * probe the Generator frame does at `-24`: the read stays inside the heap
     * (never a fresh page boundary in practice) and a false positive needs an
     * exact 64-bit magic to appear there by chance.
     */
    private function closureRcRuntime(): string
    {
        $magic = (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC;
        $hdr   = (string)\Compile\MemoryAbi::STRING_HEADER_SIZE;
        $mOff  = (string)\Compile\MemoryAbi::STRING_HASH_OFFSET;
        $dOff  = (string)\Compile\MemoryAbi::CLOSURE_DROP_OFFSET;
        // Only a plain heap address can carry the header: null or a small
        // sentinel is left alone before `p-32` is read. A NaN-tagged word is a
        // cell that reached a closure-typed slot unboxed — a `callable` returned
        // out of a cell property — and counts as the cell it is: left alone
        // here, a cell-typed local's drop of that word released a count nobody
        // took, and the array freed itself under its owner.
        $guard  = "  %pi = ptrtoint ptr %p to i64\n";
        $guard .= "  %lo = icmp ult i64 %pi, 65536\n";
        $guard .= "  br i1 %lo, label %done, label %chkhi\n";
        $guard .= "chkhi:\n";
        $guard .= "  %hi = icmp ugt i64 %pi, " . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $guard .= "  br i1 %hi, label %cell, label %hdr\n";
        $out  = "define void @__mir_closure_retain(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= $guard;
        $out .= "cell:\n";
        $out .= "  call void @__mir_cell_retain(i64 %pi)\n";
        $out .= "  br label %done\n";
        $out .= "hdr:\n";
        // An enum case singleton (ENUM_TAG_MAGIC@-8) is immortal and may open a read-only
        // section: `p-32` is not mapped there, so it is ruled out before the header probe.
        $out .= "  %ep = getelementptr inbounds i8, ptr %p, i64 -8\n";
        $out .= "  %ev = load i64, ptr %ep\n";
        $out .= "  %isen = icmp eq i64 %ev, " . (string)\Compile\MemoryAbi::ENUM_TAG_MAGIC . "\n";
        $out .= "  br i1 %isen, label %done, label %hdr2\n";
        $out .= "hdr2:\n";
        $out .= "  %mp = getelementptr inbounds i8, ptr %p, i64 " . $mOff . "\n";
        $out .= "  %m = load i64, ptr %mp\n";
        $out .= "  %mm = and i64 %m, " . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
        $out .= "  %ism = icmp eq i64 %mm, " . $magic . "\n";
        $out .= "  br i1 %ism, label %rcb, label %other\n";
        $out .= "rcb:\n";
        $out .= "  %rp = getelementptr inbounds i8, ptr %p, i64 -8\n";
        $out .= "  %c = load i64, ptr %rp\n";
        $out .= "  %imm = icmp slt i64 %c, 0\n";
        $out .= "  br i1 %imm, label %done, label %inc\n";
        $out .= "inc:\n";
        $out .= "  %c1 = add i64 %c, 1\n";
        $out .= "  store i64 %c1, ptr %rp\n";
        $out .= "  br label %done\n";
        // A `callable` slot also holds words that are no env: a callable ARRAY
        // (`[$obj, 'm']`) or an invokable OBJECT. The slot takes a count on
        // those too — the release side leaves them alone, so the worst case is
        // a leak, never the UAF a no-op retain gave (the caller's release of
        // the literal freed the array a property still held).
        $out .= "other:\n";
        $out .= "  %hp = getelementptr inbounds i8, ptr %p, i64 -8\n";
        $out .= "  %h = load i64, ptr %hp\n";
        $out .= "  %isobj = icmp eq i64 %h, " . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
        $out .= "  br i1 %isobj, label %objinc, label %arrchk\n";
        $out .= "objinc:\n";
        $out .= "  %orp = getelementptr inbounds i8, ptr %p, i64 8\n";
        $out .= "  %oc = load i64, ptr %orp\n";
        $out .= "  %oc1 = add i64 %oc, 1\n";
        $out .= "  store i64 %oc1, ptr %orp\n";
        $out .= "  br label %done\n";
        $out .= "arrchk:\n";
        $out .= "  %isv = icmp eq i64 %h, " . (string)\Compile\MemoryAbi::ARRAY_TAG_MAGIC . "\n";
        $out .= "  %isa = icmp eq i64 %h, " . (string)\Compile\MemoryAbi::ASSOC_TAG_MAGIC . "\n";
        $out .= "  %isarr = or i1 %isv, %isa\n";
        $out .= "  br i1 %isarr, label %arrinc, label %done\n";
        $out .= "arrinc:\n";
        $out .= "  %arp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::ARRAY_RC_OFFSET . "\n";
        $out .= "  %ac = load i64, ptr %arp\n";
        $out .= "  %ac1 = add i64 %ac, 1\n";
        $out .= "  store i64 %ac1, ptr %arp\n";
        $out .= "  br label %done\n";
        $out .= "done:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        // The handle sits in the first word past the slots the shape counts.
        $out .= "define void @__mir_closure_handle_free(ptr %p) {\nentry:\n";
        $out .= "  %mp = getelementptr i8, ptr %p, i64 " . $mOff . "\n";
        $out .= "  %m = load i64, ptr %mp\n";
        $out .= "  %sh = lshr i64 %m, " . (string)(\Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT + 1) . "\n";
        $out .= "  %n = and i64 %sh, 32767\n";
        $out .= "  %hp = getelementptr i64, ptr %p, i64 %n\n";
        $out .= "  %op = getelementptr i8, ptr %hp, i64 -" . (string)\Compile\MemoryAbi::OBJECT_HANDLE_OFFSET . "\n";
        $out .= "  call void @__mir_obj_handle_free(ptr %op)\n";
        $out .= "  ret void\n}\n";
        $out .= "define void @__mir_closure_release(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= $guard;
        $out .= "cell:\n";
        $out .= "  call void @__mir_cell_drop(i64 %pi)\n";
        $out .= "  br label %done\n";
        $out .= "hdr:\n";
        // An enum case singleton (ENUM_TAG_MAGIC@-8) is immortal and may open a read-only
        // section: `p-32` is not mapped there, so it is ruled out before the header probe.
        $out .= "  %ep = getelementptr inbounds i8, ptr %p, i64 -8\n";
        $out .= "  %ev = load i64, ptr %ep\n";
        $out .= "  %isen = icmp eq i64 %ev, " . (string)\Compile\MemoryAbi::ENUM_TAG_MAGIC . "\n";
        $out .= "  br i1 %isen, label %done, label %hdr2\n";
        $out .= "hdr2:\n";
        $out .= "  %mp = getelementptr inbounds i8, ptr %p, i64 " . $mOff . "\n";
        $out .= "  %m = load i64, ptr %mp\n";
        $out .= "  %mm = and i64 %m, " . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
        $out .= "  %ism = icmp eq i64 %mm, " . $magic . "\n";
        $out .= "  br i1 %ism, label %rcb, label %done\n";
        $out .= "rcb:\n";
        $out .= "  %rp = getelementptr inbounds i8, ptr %p, i64 -8\n";
        $out .= "  %c = load i64, ptr %rp\n";
        $out .= "  %imm = icmp slt i64 %c, 0\n";
        $out .= "  br i1 %imm, label %done, label %dec\n";
        $out .= "dec:\n";
        $out .= "  %c1 = sub i64 %c, 1\n";
        $out .= "  store i64 %c1, ptr %rp\n";
        $out .= "  %zero = icmp sle i64 %c1, 0\n";
        $out .= "  br i1 %zero, label %free, label %done\n";
        $out .= "free:\n";
        // The captures die with the env: one generated fn per closure, its
        // address stamped by the literal. A no-capture env stores null here.
        $out .= "  %dp = getelementptr inbounds i8, ptr %p, i64 " . $dOff . "\n";
        $out .= "  %dv = load i64, ptr %dp\n";
        $out .= "  %hasd = icmp ne i64 %dv, 0\n";
        $out .= "  br i1 %hasd, label %dropit, label %dofree\n";
        $out .= "dropit:\n";
        $out .= "  %df = inttoptr i64 %dv to ptr\n";
        $out .= "  call void %df(ptr %p, i64 4)\n";
        $out .= "  br label %dofree\n";
        $out .= "dofree:\n";
        $out .= $this->closureUnrootIr('%m', '%p', 'u');
        $out .= "  call void @__mir_closure_handle_free(ptr %p)\n";
        // Clear the magic first: a stale pointer released twice then bails at
        // the guard instead of pushing a freed block onto a free list.
        $out .= "  store i64 0, ptr %mp\n";
        $out .= "  %base = getelementptr inbounds i8, ptr %p, i64 -" . $hdr . "\n";
        $out .= "  call void @free(ptr %base)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        // A new env that captures a followable reference box joins the
        // collector's closure root buffer ({@see ccClosureCycleIr}); a program
        // without the collector resolves the hook to null.
        $out .= $this->ccWeakHooks();
        $out .= "define void @__mir_closure_birth(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %mp = getelementptr inbounds i8, ptr %p, i64 " . $mOff . "\n";
        $out .= "  %m = load i64, ptr %mp\n";
        $out .= "  %rb = and i64 %m, " . (string)\Compile\MemoryAbi::CLOSURE_REFCAP_BIT . "\n";
        $out .= "  %isr = icmp ne i64 %rb, 0\n";
        $out .= "  %has = icmp ne ptr @__manticore_cc_closure_root, null\n";
        $out .= "  %go = and i1 %isr, %has\n";
        $out .= "  br i1 %go, label %push, label %done\n";
        $out .= "push:\n";
        $out .= "  call void @__manticore_cc_closure_root(ptr %p)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        return $out;
    }

    /**
     * A buffered env (`$m` = its magic word, `$p` = the env) leaves the closure
     * root buffer before it is freed. One test of the slot bits on the
     * already-loaded magic: an env that never captured a reference box pays
     * nothing more. `$tag` keeps the labels apart within one function.
     */
    private function closureUnrootIr(string $m, string $p, string $tag): string
    {
        $o  = '  %' . $tag . 'sl = and i64 ' . $m . ', ' . (string)\Compile\MemoryAbi::CLOSURE_SLOT_MASK . "\n";
        $o .= '  %' . $tag . 'bf = icmp ne i64 %' . $tag . "sl, 0\n";
        $o .= '  %' . $tag . 'hk = icmp ne ptr @__manticore_cc_closure_unroot, null' . "\n";
        $o .= '  %' . $tag . 'go = and i1 %' . $tag . 'bf, %' . $tag . "hk\n";
        $o .= '  br i1 %' . $tag . 'go, label %' . $tag . 'unroot, label %' . $tag . "kept\n";
        $o .= $tag . "unroot:\n";
        $o .= '  call void @__manticore_cc_closure_unroot(ptr ' . $p . ")\n";
        $o .= '  br label %' . $tag . "kept\n";
        $o .= $tag . "kept:\n";
        return $o;
    }

    /**
     * The registry of live objects whose class declares `__destruct`, and the
     * sweep that runs the destructors still owed at process end. php calls every
     * remaining destructor at shutdown (`zend_call_destructors`), in creation
     * order, for objects the script's scope exit never released: a static
     * property, a function static, a cycle, anything alive at `exit()`.
     *
     * An open-addressing table keyed by object address (`ptr`, `creation seq`),
     * linear probing, backward-shift deletion: register and unregister are O(1)
     * and the table is bounded by the PEAK live count, so a loop that allocates
     * and frees a destructible object forever stays at its first 16 slots.
     * An entry leaves the table the moment its destructor starts (the drop body
     * calls `__mir_dtor_unreg`), so a registered object is live and undestructed.
     *
     * The sweep snapshots the table sorted by sequence and runs each destructor
     * through the class's own drop function in one-shot "destructor only" mode
     * (`__mir_dtor_only`, cleared by the drop body on read): members are NOT
     * released, since other destructors may still read them. An entry a previous
     * destructor already destroyed is skipped (its unregister answers false).
     * The sweep is driven from `main`'s module ({@see emitMain}), which owns the
     * landing pad for a destructor that throws.
     * linkonce_odr: one registry across every separately-linked object.
     */
    private function dtorRegRuntime(): string
    {
        $out  = "@__mir_dtor_tab = linkonce_odr global ptr null\n";
        $out .= "@__mir_dtor_live = linkonce_odr global i64 0\n";
        $out .= "@__mir_dtor_cap = linkonce_odr global i64 0\n";
        $out .= "@__mir_dtor_seq = linkonce_odr global i64 0\n";
        $out .= "@__mir_dtor_only = linkonce_odr global i64 0\n";
        $out .= "@__mir_dtor_done = linkonce_odr global i64 0\n";
        $out .= "@__mir_obj_to_str_hook = linkonce_odr global ptr null\n";
        $out .= "@__mir_obj_to_str_soft_hook = linkonce_odr global ptr null\n";
        $out .= "@__mir_dtor_inh = linkonce_odr global i64 0\n";
        $out .= "define i64 @__mir_dtor_hash(ptr %p, i64 %mask) {\n";
        $out .= "entry:\n";
        $out .= "  %pi = ptrtoint ptr %p to i64\n";
        $out .= "  %a = lshr i64 %pi, 4\n";
        $out .= "  %b = mul i64 %a, -7046029254386353131\n";
        $out .= "  %c = lshr i64 %b, 32\n";
        $out .= "  %d = and i64 %c, %mask\n";
        $out .= "  ret i64 %d\n";
        $out .= "}\n";
        $out .= "define void @__mir_dtor_ins(ptr %tab, i64 %mask, ptr %p, i64 %seq) {\n";
        $out .= "entry:\n";
        $out .= "  %h = call i64 @__mir_dtor_hash(ptr %p, i64 %mask)\n";
        $out .= "  br label %probe\n";
        $out .= "probe:\n";
        $out .= "  %i = phi i64 [ %h, %entry ], [ %i1, %busy ]\n";
        $out .= "  %off = shl i64 %i, 4\n";
        $out .= "  %ep = getelementptr i8, ptr %tab, i64 %off\n";
        $out .= "  %cur = load ptr, ptr %ep\n";
        $out .= "  %free = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %free, label %put, label %busy\n";
        $out .= "busy:\n";
        $out .= "  %n = add i64 %i, 1\n";
        $out .= "  %i1 = and i64 %n, %mask\n";
        $out .= "  br label %probe\n";
        $out .= "put:\n";
        $out .= "  store ptr %p, ptr %ep\n";
        $out .= "  %sp = getelementptr i8, ptr %ep, i64 8\n";
        $out .= "  store i64 %seq, ptr %sp\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        $out .= "define void @__mir_dtor_reg(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %live = load i64, ptr @__mir_dtor_live\n";
        $out .= "  %cap = load i64, ptr @__mir_dtor_cap\n";
        $out .= "  %l1 = add i64 %live, 1\n";
        $out .= "  %dbl = shl i64 %l1, 1\n";
        $out .= "  %need = icmp ugt i64 %dbl, %cap\n";
        $out .= "  br i1 %need, label %grow, label %ins\n";
        $out .= "grow:\n";
        $out .= "  %c2 = shl i64 %cap, 1\n";
        $out .= "  %small = icmp ult i64 %c2, 16\n";
        $out .= "  %ncap = select i1 %small, i64 16, i64 %c2\n";
        $out .= "  %nt = call ptr @calloc(i64 %ncap, i64 16)\n";
        $out .= "  %old = load ptr, ptr @__mir_dtor_tab\n";
        $out .= "  %nmask = sub i64 %ncap, 1\n";
        $out .= "  br label %mv\n";
        $out .= "mv:\n";
        $out .= "  %j = phi i64 [ 0, %grow ], [ %j1, %mvn ]\n";
        $out .= "  %jm = icmp ult i64 %j, %cap\n";
        $out .= "  br i1 %jm, label %mvt, label %mvd\n";
        $out .= "mvt:\n";
        $out .= "  %jo = shl i64 %j, 4\n";
        $out .= "  %jp = getelementptr i8, ptr %old, i64 %jo\n";
        $out .= "  %je = load ptr, ptr %jp\n";
        $out .= "  %jn = icmp eq ptr %je, null\n";
        $out .= "  br i1 %jn, label %mvn, label %mvc\n";
        $out .= "mvc:\n";
        $out .= "  %jsp = getelementptr i8, ptr %jp, i64 8\n";
        $out .= "  %jseq = load i64, ptr %jsp\n";
        $out .= "  call void @__mir_dtor_ins(ptr %nt, i64 %nmask, ptr %je, i64 %jseq)\n";
        $out .= "  br label %mvn\n";
        $out .= "mvn:\n";
        $out .= "  %j1 = add i64 %j, 1\n";
        $out .= "  br label %mv\n";
        $out .= "mvd:\n";
        $out .= "  call void @free(ptr %old)\n";
        $out .= "  store ptr %nt, ptr @__mir_dtor_tab\n";
        $out .= "  store i64 %ncap, ptr @__mir_dtor_cap\n";
        $out .= "  br label %ins\n";
        $out .= "ins:\n";
        $out .= "  %tab = load ptr, ptr @__mir_dtor_tab\n";
        $out .= "  %cap2 = load i64, ptr @__mir_dtor_cap\n";
        $out .= "  %mask = sub i64 %cap2, 1\n";
        $out .= "  %seq = load i64, ptr @__mir_dtor_seq\n";
        $out .= "  %seq1 = add i64 %seq, 1\n";
        $out .= "  store i64 %seq1, ptr @__mir_dtor_seq\n";
        $out .= "  call void @__mir_dtor_ins(ptr %tab, i64 %mask, ptr %p, i64 %seq1)\n";
        $out .= "  store i64 %l1, ptr @__mir_dtor_live\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        $out .= "define i1 @__mir_dtor_unreg(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %hole = alloca i64\n";
        $out .= "  %jv = alloca i64\n";
        $out .= "  %live = load i64, ptr @__mir_dtor_live\n";
        $out .= "  %z = icmp eq i64 %live, 0\n";
        $out .= "  br i1 %z, label %notfound, label %start\n";
        $out .= "start:\n";
        $out .= "  %tab = load ptr, ptr @__mir_dtor_tab\n";
        $out .= "  %cap = load i64, ptr @__mir_dtor_cap\n";
        $out .= "  %mask = sub i64 %cap, 1\n";
        $out .= "  %h = call i64 @__mir_dtor_hash(ptr %p, i64 %mask)\n";
        $out .= "  br label %probe\n";
        $out .= "probe:\n";
        $out .= "  %i = phi i64 [ %h, %start ], [ %i1, %step ]\n";
        $out .= "  %off = shl i64 %i, 4\n";
        $out .= "  %ep = getelementptr i8, ptr %tab, i64 %off\n";
        $out .= "  %cur = load ptr, ptr %ep\n";
        $out .= "  %isnull = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %isnull, label %notfound, label %chk\n";
        $out .= "chk:\n";
        $out .= "  %hit = icmp eq ptr %cur, %p\n";
        $out .= "  br i1 %hit, label %found, label %step\n";
        $out .= "step:\n";
        $out .= "  %n = add i64 %i, 1\n";
        $out .= "  %i1 = and i64 %n, %mask\n";
        $out .= "  br label %probe\n";
        $out .= "found:\n";
        $out .= "  store i64 %i, ptr %hole\n";
        $out .= "  store i64 %i, ptr %jv\n";
        $out .= "  br label %shift\n";
        $out .= "shift:\n";
        $out .= "  %j0 = load i64, ptr %jv\n";
        $out .= "  %jn = add i64 %j0, 1\n";
        $out .= "  %j1 = and i64 %jn, %mask\n";
        $out .= "  store i64 %j1, ptr %jv\n";
        $out .= "  %jo = shl i64 %j1, 4\n";
        $out .= "  %jp = getelementptr i8, ptr %tab, i64 %jo\n";
        $out .= "  %je = load ptr, ptr %jp\n";
        $out .= "  %jnull = icmp eq ptr %je, null\n";
        $out .= "  br i1 %jnull, label %fin, label %mv\n";
        $out .= "mv:\n";
        $out .= "  %k = call i64 @__mir_dtor_hash(ptr %je, i64 %mask)\n";
        $out .= "  %hv = load i64, ptr %hole\n";
        $out .= "  %le = icmp ule i64 %hv, %j1\n";
        $out .= "  %c1 = icmp ugt i64 %k, %hv\n";
        $out .= "  %c2 = icmp ule i64 %k, %j1\n";
        $out .= "  %inA = and i1 %c1, %c2\n";
        $out .= "  %inB = or i1 %c1, %c2\n";
        $out .= "  %inr = select i1 %le, i1 %inA, i1 %inB\n";
        $out .= "  br i1 %inr, label %shift, label %domove\n";
        $out .= "domove:\n";
        $out .= "  %ho = shl i64 %hv, 4\n";
        $out .= "  %hp = getelementptr i8, ptr %tab, i64 %ho\n";
        $out .= "  %jsp = getelementptr i8, ptr %jp, i64 8\n";
        $out .= "  %jseq = load i64, ptr %jsp\n";
        $out .= "  %hsp = getelementptr i8, ptr %hp, i64 8\n";
        $out .= "  store ptr %je, ptr %hp\n";
        $out .= "  store i64 %jseq, ptr %hsp\n";
        $out .= "  store i64 %j1, ptr %hole\n";
        $out .= "  br label %shift\n";
        $out .= "fin:\n";
        $out .= "  %hv2 = load i64, ptr %hole\n";
        $out .= "  %ho2 = shl i64 %hv2, 4\n";
        $out .= "  %hp2 = getelementptr i8, ptr %tab, i64 %ho2\n";
        $out .= "  store ptr null, ptr %hp2\n";
        $out .= "  %lv = sub i64 %live, 1\n";
        $out .= "  store i64 %lv, ptr @__mir_dtor_live\n";
        $out .= "  ret i1 true\n";
        $out .= "notfound:\n";
        $out .= "  ret i1 false\n";
        $out .= "}\n";
        $out .= "define i32 @__mir_dtor_cmp(ptr %a, ptr %b) {\n";
        $out .= "entry:\n";
        $out .= "  %ap = getelementptr i8, ptr %a, i64 8\n";
        $out .= "  %bp = getelementptr i8, ptr %b, i64 8\n";
        $out .= "  %av = load i64, ptr %ap\n";
        $out .= "  %bv = load i64, ptr %bp\n";
        $out .= "  %lt = icmp ult i64 %av, %bv\n";
        $out .= "  %gt = icmp ugt i64 %av, %bv\n";
        $out .= "  %x = zext i1 %lt to i32\n";
        $out .= "  %y = zext i1 %gt to i32\n";
        $out .= "  %r = sub i32 %y, %x\n";
        $out .= "  ret i32 %r\n";
        $out .= "}\n";
        $out .= "define void @__mir_dtor_sweep() {\n";
        $out .= "entry:\n";
        $out .= "  br label %outer\n";
        $out .= "outer:\n";
        $out .= "  %live = load i64, ptr @__mir_dtor_live\n";
        $out .= "  %none = icmp eq i64 %live, 0\n";
        $out .= "  br i1 %none, label %done, label %snap\n";
        $out .= "snap:\n";
        $out .= "  %tab = load ptr, ptr @__mir_dtor_tab\n";
        $out .= "  %cap = load i64, ptr @__mir_dtor_cap\n";
        $out .= "  %bytes = shl i64 %live, 4\n";
        $out .= "  %tmp = call ptr @malloc(i64 %bytes)\n";
        $out .= "  br label %collect\n";
        $out .= "collect:\n";
        $out .= "  %i = phi i64 [ 0, %snap ], [ %i1, %cnext ]\n";
        $out .= "  %k = phi i64 [ 0, %snap ], [ %k2, %cnext ]\n";
        $out .= "  %more = icmp ult i64 %i, %cap\n";
        $out .= "  br i1 %more, label %cget, label %csort\n";
        $out .= "cget:\n";
        $out .= "  %io = shl i64 %i, 4\n";
        $out .= "  %ep = getelementptr i8, ptr %tab, i64 %io\n";
        $out .= "  %e = load ptr, ptr %ep\n";
        $out .= "  %isn = icmp eq ptr %e, null\n";
        $out .= "  br i1 %isn, label %cskip, label %cput\n";
        $out .= "cput:\n";
        $out .= "  %sp = getelementptr i8, ptr %ep, i64 8\n";
        $out .= "  %seq = load i64, ptr %sp\n";
        $out .= "  %ko = shl i64 %k, 4\n";
        $out .= "  %tp = getelementptr i8, ptr %tmp, i64 %ko\n";
        $out .= "  %tsp = getelementptr i8, ptr %tp, i64 8\n";
        $out .= "  store ptr %e, ptr %tp\n";
        $out .= "  store i64 %seq, ptr %tsp\n";
        $out .= "  %k1 = add i64 %k, 1\n";
        $out .= "  br label %cnext\n";
        $out .= "cskip:\n";
        $out .= "  br label %cnext\n";
        $out .= "cnext:\n";
        $out .= "  %k2 = phi i64 [ %k, %cskip ], [ %k1, %cput ]\n";
        $out .= "  %i1 = add i64 %i, 1\n";
        $out .= "  br label %collect\n";
        $out .= "csort:\n";
        $out .= "  call void @qsort(ptr %tmp, i64 %k, i64 16, ptr @__mir_dtor_cmp)\n";
        $out .= "  br label %run\n";
        $out .= "run:\n";
        $out .= "  %j = phi i64 [ 0, %csort ], [ %j1, %rnext ]\n";
        $out .= "  %rmore = icmp ult i64 %j, %k\n";
        $out .= "  br i1 %rmore, label %rget, label %rdone\n";
        $out .= "rget:\n";
        $out .= "  %jo = shl i64 %j, 4\n";
        $out .= "  %rp = getelementptr i8, ptr %tmp, i64 %jo\n";
        $out .= "  %o = load ptr, ptr %rp\n";
        $out .= "  %found = call i1 @__mir_dtor_unreg(ptr %o)\n";
        $out .= "  br i1 %found, label %rdo, label %rnext\n";
        $out .= "rdo:\n";
        $out .= "  %rwp = getelementptr i8, ptr %o, i64 8\n";
        $out .= "  %rw = load i64, ptr %rwp\n";
        $out .= "  %rwh = add i64 %rw, 1\n";
        $out .= "  store i64 %rwh, ptr %rwp\n";
        $out .= "  %di = load i64, ptr %o\n";
        $out .= "  %dp = inttoptr i64 %di to ptr\n";
        $out .= "  %dfp = getelementptr i8, ptr %dp, i64 8\n";
        $out .= "  %df = load ptr, ptr %dfp\n";
        $out .= "  store i64 1, ptr @__mir_dtor_only\n";
        $out .= "  call void %df(ptr %o)\n";
        $out .= "  store i64 0, ptr @__mir_dtor_only\n";
        $out .= "  %rw2 = load i64, ptr %rwp\n";
        $out .= "  %rwd = sub i64 %rw2, 1\n";
        $out .= "  store i64 %rwd, ptr %rwp\n";
        $out .= "  br label %rnext\n";
        $out .= "rnext:\n";
        $out .= "  %j1 = add i64 %j, 1\n";
        $out .= "  br label %run\n";
        $out .= "rdone:\n";
        $out .= "  call void @free(ptr %tmp)\n";
        $out .= "  br label %outer\n";
        $out .= "done:\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * Per-class object destructors + a class_id dispatch, used by
     * `__mir_rc_release` to recursively release an object's obj-typed
     * properties before freeing it. Struct classes and struct-typed
     * properties are skipped (no rc header). `__mir_drop_dispatch` is
     * always emitted (a no-op when no class needs a drop).
     */
    private function dropRuntime(): string
    {
        // Single pass, no intermediate array-valued maps (those get
        // AST-self-host-miscompiled). Build each class's drop body inline;
        // a drop releases obj-handle props (@__mir_rc_release) and string
        // props (@__mir_rc_release_str) before the object is freed.
        // Per-class descriptor `{ i64 class_id, ptr drop_fn }` lives at the
        // object header's slot 0 (a pointer, NOT the raw id). instanceof /
        // method dispatch / catch read class_id THROUGH it; release calls
        // drop_fn INDIRECTLY. linkonce_odr → one descriptor per class across
        // every separately-linked object, so a class only one .o knows still
        // drops correctly (no central id-switch to lose a case).
        return $this->dropRuntimeBody();
    }

    /**
     * rmeta + registry entries for things with no ClassDef: interfaces, traits,
     * and enums that declare no methods. Name + flags only.
     *
     * @param string[] $reflIds appended to, by reference — the registry array
     *                          must list every ctor it should run
     */
    private function reflNameOnlyEntries(array &$reflIds): string
    {
        $out = '';
        $seen = [];
        foreach ($this->enums as $ename => $ed) {
            if (isset($this->classes[$ename])) { continue; }   // already emitted with its ClassDef
            $out .= $this->reflNameOnly($ename, \Compile\MemoryAbi::RMETA_FLAG_ENUM, $reflIds, $seen);
        }
        foreach ($this->interfaceNames as $iname => $_) {
            $out .= $this->reflNameOnly($iname, \Compile\MemoryAbi::RMETA_FLAG_INTERFACE
                | (isset($this->internalInterfaceNames[$iname]) ? \Compile\MemoryAbi::RMETA_FLAG_INTERNAL : 0), $reflIds, $seen);
        }
        foreach ($this->traitNames as $tname => $_) {
            $out .= $this->reflNameOnly($tname, \Compile\MemoryAbi::RMETA_FLAG_TRAIT, $reflIds, $seen);
        }
        return $out;
    }

    /**
     * One name-keyed rmeta entry. `$seen` guards a name that is somehow in two
     * tables: one symbol may be defined once.
     *
     * @param string[] $reflIds
     * @param array<string,bool> $seen
     */
    private function reflNameOnly(string $name, int $flags, array &$reflIds, array &$seen): string
    {
        if (isset($seen[$name])) { return ''; }
        if (!$this->reflectWants($name)) { return ''; }
        $seen[$name] = true;
        $key = 'n_' . $this->mangle($name);
        $nameSym = '@.rmeta.name.' . $key;
        $out = $this->strGlobalDef($nameSym, $name);
        $mFlds = 'i64 0, ptr null';
        if (isset($this->interfaceMethods[$name])) {
            $mPair = $this->rmetaMethodRows($this->interfaceMethods[$name], $name, null, $key);
            $out .= $mPair[0];
            $mFlds = $mPair[1];
        }
        $ifacesFn = \Compile\Mir\Passes\ReflectSynth::ifacesFn($name);
        $ifacesFnFld = isset($this->sigs->paramTypes[$ifacesFn]) ? 'ptr @manticore_' . $this->mangle($ifacesFn) : 'ptr null';
        $out .= \Compile\Mir\RuntimeLibrary::rmetaGlobal(
            $key, 'ptr ' . $this->strSymBytes($nameSym), $flags, 0, 'ptr null', $mFlds,
            'i64 0, ptr null', 'ptr null', 'i64 0, ptr null', 'ptr null', $ifacesFnFld);
        $out .= \Compile\Mir\RuntimeLibrary::reflNodeAndCtor($key);
        $reflIds[] = $key;
        return $out;
    }

    /** Does this class need reflection metadata? {@see ReflectAnalysis}. */
    private function reflectWants(string $name): bool
    {
        if ($this->reflectAll) { return true; }
        return isset($this->reflectNames[$name]);
    }

    /**
     * Build lightweight dynamic-method metadata for one class.
     * @return string[] [definition IR, `ptr` operand]
     */
    private function dynamicMethodTableForClass(\Compile\Mir\ClassDef $cls, string $id): array
    {
        if ($cls->isStruct || $cls->isPreludeClass) { return ['', 'ptr null']; }
        $rows = [];
        $defs = '';
        $i = 0;
        // Sorted by lower-cased name for {@see RuntimeLibrary::dynamicMethodRuntime}'s binary search.
        // php's method names are case-insensitive: an override spelled differently from its parent's
        // is one method, and the class's own row comes first in methodMeta.
        /** @var array<string, string> $byLower */
        $byLower = [];
        foreach ($cls->methodMeta as $mn => $unused) {
            $lower = \strtolower((string)$mn);
            if (!isset($byLower[$lower])) { $byLower[$lower] = (string)$mn; }
        }
        \ksort($byLower, SORT_STRING);
        foreach ($byLower as $mn) {
            $mm = $cls->methodMeta[$mn];
            if ($mn === '__construct' || $mn === '__call') { continue; }
            $nameRef = $this->metaStrRef((string)$mn);
            $trampFld = 'null';
            if (\Compile\Mir\Passes\TrampolineSynth::invokable($mm)) {
                $decl = $mm->declaringClass !== '' ? $mm->declaringClass : $cls->name;
                $tramp = \Compile\Mir\Passes\TrampolineSynth::symBase($decl, $mn);
                if (isset($this->sigs->paramTypes[$tramp])) {
                    $trampFld = '@manticore_' . $this->mangle($tramp);
                }
            }
            // Keep a null-pointer row for declared but unsupported methods.
            // Runtime lookup can then distinguish them from a genuinely missing
            // name and route the call to the old semantic fallback before trying
            // the class's __call handler.
            $declName = \ltrim($mm->declaringClass !== '' ? $mm->declaringClass : $cls->name, '\\');
            $vis = match ($mm->visibility) {
                'private' => \Compile\MemoryAbi::DYN_METHOD_VIS_PRIVATE,
                'protected' => \Compile\MemoryAbi::DYN_METHOD_VIS_PROTECTED,
                default => \Compile\MemoryAbi::DYN_METHOD_VIS_PUBLIC,
            };
            $rows[] = \Compile\Mir\RuntimeLibrary::dynamicMethodRow(
                $nameRef, $trampFld, $this->metaStrRef($declName), $vis);
            $i = $i + 1;
        }
        // A class may have no ordinary fixed-shape methods but still need a
        // table because an erased miss must reach its canonical __call handler.
        // The magic pointer is a separate field: ordinary lookup never treats
        // __call as a named method, and the runtime only reads it after a miss.
        $magicFld = 'ptr null';
        $magicDecl = $this->resolveMethodClass($cls->name, '__call');
        if ($magicDecl !== '' && isset($this->classes[$magicDecl])) {
            $magicMm = $this->classes[$magicDecl]->methodMeta['__call'] ?? null;
            if ($magicMm !== null
                && \Compile\Mir\Passes\TrampolineSynth::magicInvokable($magicMm)) {
                $magicTramp = \Compile\Mir\Passes\TrampolineSynth::magicSymBase($magicDecl);
                if (isset($this->sigs->paramTypes[$magicTramp])) {
                    $magicFld = 'ptr @manticore_' . $this->mangle($magicTramp);
                }
            }
        }
        if ($rows === [] && $magicFld === 'ptr null') { return [$defs, 'ptr null']; }
        $rowFld = 'ptr null';
        if ($rows !== []) {
            $rowSym = '@.dynm.rows.' . $id;
            $pair = \Compile\Mir\RuntimeLibrary::dynamicMethodTable($rowSym, $rows);
            $defs .= $pair[0];
            $rowFld = 'ptr ' . $rowSym;
        }
        $tableSym = '@.dynm.table.' . $id;
        $defs .= $tableSym . ' = linkonce_odr constant '
              . \Compile\Mir\RuntimeLibrary::dynamicMethodTableType()
              . ' { i64 ' . (string)$i . ', ' . $rowFld . ', ' . $magicFld . " }\n";
        return [$defs, 'ptr ' . $tableSym];
    }

    /**
     * The method table for one class: `[{ ptr name, i64 flags }]` in php's
     * getMethods() order (own → trait → inherited), which is the order
     * {@see \Compile\Mir\ClassDef::$methodMeta} already carries.
     *
     * Only USER-DECLARED methods: `$methodNames` also holds compiler-synthesised
     * entries (property hooks, the ctor synthesised for defaulted props) that
     * `$methodMeta` has no declaration for, and php reports none of them. That
     * asymmetry is deliberate — see the ClassDef docblock.
     *
     * @return string[] [globalDef, "i64 n, ptr sym"]
     */
    private function rmetaMethodTable(\Compile\Mir\ClassDef $cls, string $id): array
    {
        return $this->rmetaMethodRows($cls->methodMeta, $cls->name, $cls, $id);
    }

    /**
     * @param array<string, \Compile\Mir\MethodMeta> $methodMeta
     * @param \Compile\Mir\ClassDef|null $cls null for an interface: no trampolines
     * @return string[]
     */
    private function rmetaMethodRows(array $methodMeta, string $clsName, ?\Compile\Mir\ClassDef $cls, string $id): array
    {
        $rows = [];
        $defs = '';
        $i = 0;
        foreach ($methodMeta as $mn => $mm) {
            $pp = $this->rmetaParamTable($mm, $id, $i, $clsName);
            $defs .= $pp[0];
            $mdecl = $mm->declaringClass !== '' ? $mm->declaringClass : $clsName;
            $ap = $this->attrTableFor($mm->attributes, $mdecl, 'm', $mn, '@.rmeta.mattr.' . $id . '.' . (string)$i);
            $defs .= $ap[0];
            // Always a real string (empty when untyped), never a null pointer:
            // hasReturnType()/getReturnType() compare it to "" BY VALUE, and a
            // null pointer read back is 0, which is `!== ""` — a false positive.
            $retFld = $this->metaStrRef($mm->returnType);
            $rows[] = \Compile\Mir\RuntimeLibrary::rmetaRow(
                $this->metaStrRef((string)$mn),
                $this->memberFlags($mm->visibility, $mm->isStatic, $mm->isAbstract, $mm->isFinal, false)
                    | $this->metaIsDeprecated($mm),
                $cls === null ? 'null' : $this->methodTrampField($cls, $mm, $mn),
                $this->methodArity($mm),
                \count($mm->params),
                $pp[1],
                $ap[1], $ap[2], $retFld, $this->metaStrRef($mdecl));
            $i = $i + 1;
        }
        $pair = \Compile\Mir\RuntimeLibrary::rmetaTable('@.rmeta.mt.' . $id, $rows);
        return [$defs . $pair[0], $pair[1]];
    }

    /**
     * A method's parameter table — one `{ ptr name, ptr type, i64 flags }` entry
     * per declared parameter, in order. `type` is the hint with a leading `?`
     * stripped (the nullability is a flag); empty ⇒ null + no HAS_TYPE bit.
     *
     * @return string[] [globalDef, tableSym|'null'] — both strings (the count is
     *   `count($mm->params)`, pushed by the caller as an int so every rmetaTable
     *   column keeps ONE repr across the method + property call sites).
     */
    private function rmetaParamTable(\Compile\Mir\MethodMeta $mm, string $id, int $mi,
                                     string $ownerClass = ''): array
    {
        $names = [];
        $types = [];
        $flags = [];
        /** @var string[] $attrs per param: its attribute table symbol, or 'null' */
        $attrs = [];
        /** @var int[] $nattrs */
        $nattrs = [];
        /** @var string[] $defFns per param: its default-value factory, or 'null' */
        $defFns = [];
        $defs = '';
        /** @var string[] $docs */
        $docs = [];
        $pi = 0;
        foreach ($mm->params as $pm) {
            $names[] = $this->metaStrRef($pm->name);
            $docs[] = $this->metaStrRef($pm->docComment);
            $hint = $pm->typeHint;
            if ($hint !== '' && $hint[0] === '?') { $hint = \substr($hint, 1); }
            $f = 0;
            if ($pm->hasDefault)        { $f = $f | \Compile\MemoryAbi::RMETA_PARAM_HAS_DEFAULT; }
            if ($pm->allowsNull())      { $f = $f | \Compile\MemoryAbi::RMETA_PARAM_ALLOWS_NULL; }
            if ($pm->variadic)          { $f = $f | \Compile\MemoryAbi::RMETA_PARAM_VARIADIC; }
            if ($pm->promoted !== '')   { $f = $f | \Compile\MemoryAbi::RMETA_PARAM_PROMOTED; }
            if ($pm->byRef)             { $f = $f | \Compile\MemoryAbi::RMETA_PARAM_BYREF; }
            if ($pm->typeHint !== '') {
                $f = $f | \Compile\MemoryAbi::RMETA_PARAM_HAS_TYPE;
                $types[] = $this->metaStrRef($hint);
            } else {
                $types[] = 'null';
            }
            $flags[] = $f;
            // The parameter's own attribute rows. The site key must be the SAME
            // string {@see Passes\LowerFromAst::synthAttrFactories} used when it
            // synthesized the factories — `<method>_<position>` — or this table
            // names symbols nothing defines. `attrTableFor` already drops a row
            // whose factory was not synthesized, so an attribute class the
            // module does not declare costs nothing here.
            $pdecl = $mm->declaringClass !== '' ? $mm->declaringClass : $ownerClass;
            $pa = $this->attrTableFor($pm->attributes, $pdecl, 'a',
                $mm->name . '_' . (string)$pi,
                '@.rmeta.paattr.' . $id . '.' . (string)$mi . '.' . (string)$pi);
            $defs .= $pa[0];
            $nattrs[] = $pa[1];
            $attrs[] = $pa[2];
            // The default-value factory, referenced by symbol only when it was
            // actually synthesized — an undefined DATA reference is a link
            // error, the same guard the method trampoline field carries.
            $dfn = \Compile\Mir\Passes\ReflectSynth::paramDefaultFn(
                $pdecl, $mm->name, $pi);
            $defFns[] = isset($this->sigs->paramTypes[$dfn])
                ? ('@manticore_' . $this->mangle($dfn)) : 'null';
            $pi = $pi + 1;
        }
        $pair = \Compile\Mir\RuntimeLibrary::rmetaParamTable(
            '@.rmeta.parm.' . $id . '.' . (string)$mi, $names, $types, $flags,
            $attrs, $nattrs, $defFns, $docs);
        return [$defs . $pair[0], $pair[1]];
    }

    /**
     * The property table for one class. Every property php's getProperties()
     * reports — instance AND static — in {@see \Compile\Mir\ClassDef::$propertyMeta}
     * order (inherited first, then own), carrying real visibility / static /
     * readonly flags now that {@see \Compile\Mir\PropertyMeta} records them.
     *
     * A property row reuses the shared 48-byte row: `name@0`, `flags@8` (member
     * flags), tramp/arity/nparams zero, and `params@40` points at a
     * `{ ptr typeName, ptr getter, ptr setter }` extra struct (the same slot a
     * method row uses for its parameter table). The accessors are
     * {@see ReflectSynth}'s synthesized `__mc_pget_/pset_` functions, referenced
     * by symbol only when actually synthesized (an undefined DATA ref is a link
     * error — the same guard as {@see methodTrampField}). getValue/setValue call
     * them indirectly.
     *
     * @return string[] [globalDef, "i64 n, ptr sym"]
     */
    private function rmetaPropTable(\Compile\Mir\ClassDef $cls, string $id): array
    {
        $rows = [];
        $defs = '';
        $i = 0;
        foreach ($cls->propertyMeta as $pn => $pm) {
            // An ancestor's redeclared private: php does not list it on this class.
            if ($pn !== $pm->name) { continue; }
            // The throwables' stack storage is ours, not php's property set.
            if (($pn === 'traceNames' || $pn === 'traceLines' || $pn === 'traceFiles' || $pn === 'traceArgs')
                && \in_array($pm->declaringClass !== '' ? $pm->declaringClass : $cls->name, ['Exception', 'Error'], true)) {
                continue;
            }
            $sym = '@.rmeta.p.' . $id . '.' . (string)$i;
            $defs .= $this->strGlobalDef($sym, $pn);
            // Type name — the hint AS WRITTEN (`?App\Foo`). getType() derives
            // nullability + the clean name from it in the prelude; a property has
            // no ALLOWS_NULL flag slot the way a parameter does. Always a real
            // string (empty when untyped) so hasType()/getType() compare it to ""
            // BY VALUE — a null pointer reads back 0, which is `!== ""`.
            $tsym = '@.rmeta.pty.' . $id . '.' . (string)$i;
            $defs .= $this->strGlobalDef($tsym, $pm->typeHint);
            $typeFld = 'ptr ' . $this->strSymBytes($tsym);
            $decl = $pm->declaringClass !== '' ? $pm->declaringClass : $cls->name;
            $getFld = $this->accessorField($decl, $pm->name, false);
            $setFld = $this->accessorField($decl, $pm->name, true);
            $extra = 'null';
            if ($typeFld !== 'null' || $getFld !== 'ptr null' || $setFld !== 'ptr null') {
                $exSym = '@.rmeta.px.' . $id . '.' . (string)$i;
                $tf = $typeFld === 'null' ? 'ptr null' : $typeFld;
                // The 4th word: the set-hook-bypassing setter of a hooked property, else the plain one.
                $rawSym = \Compile\Mir\Passes\ReflectSynth::propRawSetter($decl, $pm->name);
                $rawFld = isset($this->sigs->paramTypes[$rawSym]) ? 'ptr @manticore_' . $this->mangle($rawSym) : $setFld;
                $defs .= $exSym . ' = linkonce_odr constant { ptr, ptr, ptr, ptr } { '
                       . $tf . ', ' . $getFld . ', ' . $setFld . ', ' . $rawFld . " }\n";
                $extra = $exSym;
            }
            $ap = $this->attrTableFor($pm->attributes, $decl, 'p', $pm->name, '@.rmeta.pattr.' . $id . '.' . (string)$i);
            $defs .= $ap[0];
            $rows[] = \Compile\Mir\RuntimeLibrary::rmetaRow(
                $this->strSymBytes($sym),
                $this->memberFlags($pm->visibility, $pm->isStatic, false, false, $pm->isReadonly)
                    | ($pm->hasDefault ? \Compile\MemoryAbi::RMETA_MEM_HAS_DEFAULT : 0)
                    | ($pm->declaringClass === '' || $pm->declaringClass === $cls->name ? \Compile\MemoryAbi::RMETA_MEM_DECLARED_HERE : 0)
                    | ($pm->setVisibility === 'protected' ? \Compile\MemoryAbi::RMETA_MEM_PROTECTED_SET : 0)
                    | ($pm->setVisibility === 'private' ? \Compile\MemoryAbi::RMETA_MEM_PRIVATE_SET : 0)
                    | (isset($cls->virtualProps[$pn]) ? \Compile\MemoryAbi::RMETA_MEM_VIRTUAL : 0),
                'null', 0, 0, $extra,
                $ap[1], $ap[2]);
            $i = $i + 1;
        }
        $pair = \Compile\Mir\RuntimeLibrary::rmetaTable('@.rmeta.pt.' . $id, $rows);
        return [$defs . $pair[0], $pair[1]];
    }

    /**
     * The class-constant table: a name + attribute-table row per OWN constant
     * that carries attributes. Same row shape as a property row.
     *
     * @return string[] [globalDefs, "i64 n, ptr sym"]
     */
    private function rmetaConstTable(\Compile\Mir\ClassDef $cls, string $id): array
    {
        $rows = [];
        $defs = '';
        $i = 0;
        foreach ($cls->constAttributes as $cn => $names) {
            $mods = $cls->constModifiers[$cn] ?? ['public', false];
            $sym = '@.rmeta.k.' . $id . '.' . (string)$i;
            $defs .= $this->strGlobalDef($sym, (string)$cn);
            $ap = $this->attrTableFor($names, $cls->name, 'k', (string)$cn, '@.rmeta.kattr.' . $id . '.' . (string)$i);
            $defs .= $ap[0];
            $rows[] = \Compile\Mir\RuntimeLibrary::rmetaRow(
                $this->strSymBytes($sym), $this->memberFlags($mods[0], false, false, $mods[1], false),
                'null', 0, 0, 'null', $ap[1], $ap[2]);
            $i = $i + 1;
        }
        $pair = \Compile\Mir\RuntimeLibrary::rmetaTable('@.rmeta.kt.' . $id, $rows);
        return [$defs . $pair[0], $pair[1]];
    }

    /**
     * A property accessor field: `ptr @manticore_…` when {@see ReflectSynth}
     * synthesized it (guarded by its presence in the signature table — a data
     * reference to an undefined symbol is a link error), else `ptr null`.
     */
    private function accessorField(string $declClass, string $prop, bool $setter): string
    {
        $sym = \Compile\Mir\Passes\ReflectSynth::propAccessor($declClass, $prop, $setter);
        if (!isset($this->sigs->paramTypes[$sym])) { return 'ptr null'; }
        return 'ptr @manticore_' . $this->mangle($sym);
    }

    /**
     * The attribute table for one member (Ф4): a `{name, args_factory,
     * new_factory}` row per attribute whose factory {@see ReflectSynth}
     * synthesized — the presence of the args factory in the signature table is
     * what tells a real attribute class from a compiler marker (`#[Struct]` …),
     * whose factory was never emitted. `$declClass` is the DECLARING class (an
     * inherited method's attrs key by its origin, where the factory was made).
     *
     * @param string[] $names attribute names, in declaration order (the index is
     *                        the factory site key, so a skipped one keeps its k)
     * @return array{0:string,1:int,2:string} [defs, nattrs, tableSym|'null']
     */
    private function attrTableFor(array $names, string $declClass, string $kind, string $member, string $sym): array
    {
        $rows = [];
        $defs = '';
        $target = \Compile\BuiltinAttributes::TARGET_CLASS;
        if ($kind === 'm') { $target = \Compile\BuiltinAttributes::TARGET_METHOD; }
        elseif ($kind === 'p') { $target = \Compile\BuiltinAttributes::TARGET_PROPERTY; }
        elseif ($kind === 'a') { $target = \Compile\BuiltinAttributes::TARGET_PARAMETER; }
        elseif ($kind === 'k') { $target = \Compile\BuiltinAttributes::TARGET_CLASS_CONSTANT; }
        // A repeat is a property of the SITE, so it is counted over all names
        // here, not per surviving row.
        $counts = [];
        foreach ($names as $an) { $counts[$an] = ($counts[$an] ?? 0) + 1; }
        $k = -1;
        foreach ($names as $an) {
            $k = $k + 1;
            $argsFn = \Compile\Mir\Passes\ReflectSynth::attrFn($declClass, $kind, $member, $k, false);
            if (!isset($this->sigs->paramTypes[$argsFn])) { continue; }
            $newFn = \Compile\Mir\Passes\ReflectSynth::attrFn($declClass, $kind, $member, $k, true);
            $nameSym = $sym . '.n.' . (string)$k;
            $defs .= $this->strGlobalDef($nameSym, $an);
            $argsFld = 'ptr @manticore_' . $this->mangle($argsFn);
            $newFld = isset($this->sigs->paramTypes[$newFn])
                ? 'ptr @manticore_' . $this->mangle($newFn) : 'ptr null';
            // The newInstance() verdict, baked at lowering (see
            // Module::$attrSiteErrors) — php raises it only when the instance is
            // actually constructed.
            $err = $this->attrSiteErrors[$declClass . '|' . $kind . '|' . $member . '|' . (string)$k] ?? '';
            // Emitted as its OWN global beside the name, never interned: the
            // string pool has already been written out by the time rmeta is
            // built, so a fresh intern here dangles ("use of undefined value
            // @.str.N" out of clang). A VALID use still gets a real EMPTY
            // string rather than null — the prelude reads this field as a
            // `string` and tests `!== ""`, and a null pointer is not the empty
            // string object, so every attribute would have thrown.
            $errSym = $sym . '.e.' . (string)$k;
            $defs .= $this->strGlobalDef($errSym, $err);
            $errFld = 'ptr ' . $this->strSymBytes($errSym);
            $rows[] = \Compile\Mir\RuntimeLibrary::rmetaAttrRow(
                $this->strSymBytes($nameSym), $argsFld, $newFld,
                $target, ($counts[$an] ?? 1) > 1 ? 1 : 0, $errFld,
            );
        }
        $n = \count($rows);
        if ($n === 0) { return [$defs, 0, 'null']; }
        $defs .= $sym . ' = linkonce_odr constant [' . (string)$n . ' x '
               . \Compile\Mir\RuntimeLibrary::rmetaAttrType() . '] [' . \implode(', ', $rows) . "]\n";
        return [$defs, $n, $sym];
    }

    /**
     * The invoke-trampoline symbol field for a method row: `ptr @manticore_…`
     * when a uniform `(recv, args)` entry was synthesized for it, else `null`.
     *
     * Keyed by the DECLARING class (a `Dog` inheriting `Animal::feed` shares
     * `__mc_rtramp_Animal__feed` — the body's `$t->feed()` still dispatches
     * virtually to Dog's copy). Not invokable — and so `null` — for an abstract
     * or interface method, or one with a by-ref parameter (Ф2 does not forward
     * by-ref through the boxed args array; see the plan).
     */
    private function methodTrampField(\Compile\Mir\ClassDef $cls, \Compile\Mir\MethodMeta $mm, string $name): string
    {
        if (!\Compile\Mir\Passes\TrampolineSynth::reflectable($mm)) { return 'null'; }
        $decl = $mm->declaringClass !== '' ? $mm->declaringClass : $cls->name;
        $tramp = \Compile\Mir\Passes\TrampolineSynth::symBase($decl, $name === '__construct' ? \Compile\Mir\Passes\TrampolineSynth::CTOR_CALL : $name);
        // Only reference a trampoline that was actually synthesized — a data
        // reference to an undefined symbol is a LINK error (unlike a call, which
        // the stub generator fills). Synthesis is not gated per class, so any
        // reflectable class's methods resolve.
        if (!isset($this->sigs->paramTypes[$tramp])) { return 'null'; }
        return '@manticore_' . $this->mangle($tramp);
    }

    /**
     * The constructor-trampoline field for a class's rmeta: `ptr @manticore_…`
     * when a ctor trampoline was synthesized (a non-abstract user class), else
     * `null`. `newInstance()` reads it; `getConstructor()` instead consults the
     * method table for a user `__construct`, so the two disagree exactly when a
     * class has no explicit ctor (php: newInstance works, getConstructor null).
     */
    private function ctorTrampField(\Compile\Mir\ClassDef $cls): string
    {
        $tramp = \Compile\Mir\Passes\TrampolineSynth::symBase($cls->name, '__construct');
        if (!isset($this->sigs->paramTypes[$tramp])) { return 'ptr null'; }
        return 'ptr @manticore_' . $this->mangle($tramp);
    }

    /** Pack a method's arity word: `required | (total << 8) | (variadic << 16)`. */
    private function methodArity(\Compile\Mir\MethodMeta $mm): int
    {
        $total = \count($mm->params);
        $variadic = 0;
        foreach ($mm->params as $p) {
            if ($p->variadic) { $variadic = 1; }
        }
        return $mm->requiredParams() | ($total << 8) | ($variadic << 16);
    }

    /** Whether a member carries `#[\Deprecated]` (names only reach rmeta). */
    private function metaIsDeprecated(\Compile\Mir\MethodMeta $mm): int
    {
        foreach ($mm->attributes as $an) {
            if (\ltrim($an, '\\') === 'Deprecated') { return \Compile\MemoryAbi::RMETA_MEM_DEPRECATED; }
        }
        return 0;
    }

    /** Pack a member's flags word. Visibility is an enum in the low bits. */
    private function memberFlags(string $vis, bool $static, bool $abstract, bool $final, bool $readonly): int
    {
        $f = \Compile\MemoryAbi::RMETA_MEM_PUBLIC;
        if ($vis === 'protected') { $f = \Compile\MemoryAbi::RMETA_MEM_PROTECTED; }
        if ($vis === 'private')   { $f = \Compile\MemoryAbi::RMETA_MEM_PRIVATE; }
        if ($static)   { $f = $f | \Compile\MemoryAbi::RMETA_MEM_STATIC; }
        if ($abstract) { $f = $f | \Compile\MemoryAbi::RMETA_MEM_ABSTRACT; }
        if ($final)    { $f = $f | \Compile\MemoryAbi::RMETA_MEM_FINAL; }
        if ($readonly) { $f = $f | \Compile\MemoryAbi::RMETA_MEM_READONLY; }
        return $f;
    }

    /**
     * Ф5 — a metadata row `@__mc_fnmeta_<f>` per reflected free function, plus
     * a name→row registry (`@__mc_refl_fn_head` + `__mc_refl_fn_find`). A
     * function reuses the method ROW layout unchanged (flags 0, no attrs); its
     * invoke trampoline is {@see TrampolineSynth::fnTrampBase}, referenced only
     * when synthesized (variadic / by-ref functions have none → invoke throws).
     *
     * @param string[] $fnRegCtors appended with each registry ctor symbol, to
     *                             join the single @llvm.global_ctors array
     */
    private function fnMetaRuntime(array &$fnRegCtors): string
    {
        // head + find are emitted UNCONDITIONALLY (even with no reflected
        // functions): the `__mc_refl_fn_find` builtin a ReflectionFunction ctor
        // calls needs the symbol defined, and a dynamic-name program registers
        // none. `define` becomes linkonce_odr (linkonceRuntime) so it coalesces;
        // dead-strip drops it when unused.
        $out = '';
        foreach ($this->reflFnMeta as $fn => $mm) {
            $id = $this->mangle($fn);
            $nameSym = '@.fnmeta.name.' . $id;
            $out .= $this->strGlobalDef($nameSym, $fn);
            $pp = $this->rmetaParamTable($mm, $id, 0);
            $out .= $pp[0];
            $rsym = '@.fnmeta.ret.' . $id;
            $out .= $this->strGlobalDef($rsym, $mm->returnType);
            $trampSym = \Compile\Mir\Passes\TrampolineSynth::fnTrampBase($fn);
            $trampFld = isset($this->sigs->paramTypes[$trampSym])
                ? '@manticore_' . $this->mangle($trampSym) : 'null';
            $row = \Compile\Mir\RuntimeLibrary::rmetaRow(
                $this->strSymBytes($nameSym), $this->metaIsDeprecated($mm), $trampFld,
                $this->methodArity($mm), \count($mm->params), $pp[1],
                0, 'null', $this->strSymBytes($rsym));
            $out .= '@__mc_fnmeta_' . $id . ' = linkonce_odr constant ' . $row . "\n";
            $node = '@__mc_reflfn_node_' . $id;
            $out .= $node . ' = linkonce_odr global { ptr, ptr, i64 } { ptr @__mc_fnmeta_'
                  . $id . ", ptr null, i64 0 }\n";
            $out .= 'define void @__mc_reflfn_reg_' . $id . "() {\nentry:\n";
            $out .= '  %f = getelementptr i8, ptr ' . $node . ", i64 16\n";
            $out .= "  %fv = load i64, ptr %f\n";
            $out .= "  %done = icmp ne i64 %fv, 0\n";
            $out .= "  br i1 %done, label %skip, label %reg\n";
            $out .= "reg:\n  store i64 1, ptr %f\n";
            $out .= "  %h = load ptr, ptr @__mc_refl_fn_head\n";
            $out .= '  %np = getelementptr i8, ptr ' . $node . ", i64 8\n";
            $out .= "  store ptr %h, ptr %np\n";
            $out .= '  store ptr ' . $node . ", ptr @__mc_refl_fn_head\n";
            $out .= "  br label %skip\nskip:\n  ret void\n}\n";
            $fnRegCtors[] = '@__mc_reflfn_reg_' . $id;
        }
        // Closures: no name registry (a closure has no name). A reflected closure
        // carries its row in two prefix words ahead of its entry point
        // ({@see EmitLlvmCalls::closureMetaPrefix}); `__mc_refl_clo_find` reads
        // them off the code pointer at env slot 0, answering 0 for a closure
        // without. Not a table keyed by address: a split build gives every part
        // its own copy of an internal closure, so the address is no identity.
        foreach ($this->reflClosureMeta as $fn => $mm) {
            $id = $this->mangle($fn);
            $nameSym = '@.fnmeta.name.' . $id;
            $out .= $this->strGlobalDef($nameSym, '{closure}');
            $pp = $this->rmetaParamTable($mm, $id, 0);
            $out .= $pp[0];
            $rsym = '@.fnmeta.ret.' . $id;
            $out .= $this->strGlobalDef($rsym, $mm->returnType);
            $caps = 'null';
            $capNames = $this->closureCapNames[$fn] ?? [];
            if ($capNames !== []) {
                // The captured names, with how to read each env slot back as a cell
                // (ReflectionFunctionAbstract::getClosureUsedVariables).
                $ents = [];
                $ci = 0;
                foreach ($capNames as $cn) {
                    $csym = '@.fnmeta.cap.' . $id . '.' . (string)$ci;
                    $out .= $this->strGlobalDef($csym, $cn);
                    $kind = $this->closureCapKinds[$fn][$ci] ?? \Compile\MemoryAbi::RMETA_CAP_UNSUPPORTED;
                    $ents[] = '{ ptr, i64 } { ptr ' . $this->strSymBytes($csym) . ', i64 ' . (string)$kind . ' }';
                    $ci = $ci + 1;
                }
                $cn2 = (string)\count($ents);
                $caps = '@__mc_fncaps_' . $id;
                $out .= $caps . ' = linkonce_odr constant { i64, [' . $cn2 . ' x { ptr, i64 }] } { i64 ' . $cn2
                      . ', [' . $cn2 . ' x { ptr, i64 }] [' . \implode(', ', $ents) . "] }\n";
            }
            $row = \Compile\Mir\RuntimeLibrary::rmetaRow(
                $this->strSymBytes($nameSym), 0, 'null',
                $this->methodArity($mm), \count($mm->params), $pp[1],
                0, 'null', $this->strSymBytes($rsym), 'null', $caps);
            $out .= '@__mc_fnmeta_' . $id . ' = linkonce_odr constant ' . $row . "\n";
        }
        $out .= "define i64 @__mc_refl_clo_find(i64 %fp) {\nentry:\n";
        $out .= "  %ta = sub i64 %fp, 40\n  %tp = inttoptr i64 %ta to ptr\n  %t = load i64, ptr %tp\n";
        $out .= '  %ok = icmp eq i64 %t, ' . (string)self::CLOSURE_ROW_MAGIC . "\n";
        $out .= "  br i1 %ok, label %hit, label %miss\n";
        $out .= "hit:\n  %ra = sub i64 %fp, 32\n  %rp = inttoptr i64 %ra to ptr\n  %d = load i64, ptr %rp\n  %r = add i64 %fp, %d\n  ret i64 %r\n";
        $out .= "miss:\n  ret i64 0\n}\n";
        $noff = (string)\Compile\MemoryAbi::RMETA_ROW_NAME_OFFSET;
        $out .= "@__mc_refl_fn_head = linkonce_odr global ptr null\n";
        $out .= "define i64 @__mc_refl_fn_find(ptr %name) {\nentry:\n";
        $out .= "  %p0 = load ptr, ptr @__mc_refl_fn_head\n  br label %loop\n";
        $out .= "loop:\n  %p = phi ptr [ %p0, %entry ], [ %next, %cont ]\n";
        $out .= "  %end = icmp eq ptr %p, null\n  br i1 %end, label %miss, label %body\n";
        $out .= "body:\n  %m = load ptr, ptr %p\n";
        $out .= '  %nmp = getelementptr i8, ptr %m, i64 ' . $noff . "\n";
        $out .= "  %nm = load ptr, ptr %nmp\n";
        $out .= "  %c = call i32 @strcmp(ptr %nm, ptr %name)\n";
        $out .= "  %eq = icmp eq i32 %c, 0\n  br i1 %eq, label %hit, label %cont\n";
        $out .= "hit:\n  %r = ptrtoint ptr %m to i64\n  ret i64 %r\n";
        $out .= "cont:\n  %nxp = getelementptr i8, ptr %p, i64 8\n";
        $out .= "  %next = load ptr, ptr %nxp\n  br label %loop\n";
        $out .= "miss:\n  ret i64 0\n}\n";
        return $out;
    }

    private function dropRuntimeBody(): string
    {
        $descs = '';
        $defs = '';
        /** @var string[] class ids to register in the name→rmeta registry */
        $reflIds = [];
        /** @var string[] id/name-pointer words for the collector's census ({@see ccCensusIr}) */
        $ccNameWords = [];
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $id = (string)$cls->classId;
            if ($this->rt->needsCc) {
                $ccNameWords[] = 'i64 ' . $id;
                $ccNameWords[] = 'i64 ptrtoint (ptr ' . $this->strLitId($this->pool->intern($cls->name)) . ' to i64)';
            }
            $body = '';
            $i = 0;
            // The FREE half of the class census. Here rather than at the raw
            // free: this body is already per-class, so the dense index is a
            // compile-time constant and no id→index switch is needed — the very
            // cost that keeps the ALLOC side at the `new` sites.
            if (\Compile\Debug::$profile || \Compile\Debug::$allocTrace) {
                $censusIx = $this->classCensusIndex()[$cls->name] ?? -1;
                if ($censusIx >= 0) {
                    $body .= '  call void @__prof_class_free(i64 ' . (string)$censusIx . ")\n";
                }
            }
            // __destruct runs FIRST (PHP calls it before properties are
            // released), on the most-derived __destruct the class resolves.
            $dtorCls = $this->resolveMethodClass($cls->name, '__destruct');
            $hasDtor = $dtorCls !== '';
            if ($hasDtor) {
                // Once, and with the object HELD: the destructor runs at rc 1 so
                // its own `$this` traffic cannot re-enter this drop, and an object
                // it resurrected (rc still > 0 after the hold is given back) keeps
                // its properties — the caller then sees rc > 0 and does not free
                // it. A second rc → 0 skips the destructor (bit 62).
                $rcMask = (string)\Compile\MemoryAbi::RC_MASK;
                $dtorBit = (string)\Compile\MemoryAbi::DTOR_CALLED_MASK;
                // Shutdown sweep (@__mir_dtor_sweep): destructor only, one shot,
                // members and storage untouched.
                $body .= "  %dsm = load i64, ptr @__mir_dtor_only\n";
                $body .= "  store i64 0, ptr @__mir_dtor_only\n";
                // Mode 2 is the cycle collector's pre-pass ({@see ccRuntime}): a prelude class's
                // destructor frees native storage the collector frees itself, so it is skipped.
                if ($this->classes[$dtorCls]->isPreludeClass) {
                    $body .= "  %dsc = icmp eq i64 %dsm, 2\n";
                    $body .= "  br i1 %dsc, label %ccskip, label %dsw\n";
                    $body .= "ccskip:\n  ret void\n";
                    $body .= "dsw:\n";
                }
                $body .= "  %dso = icmp ne i64 %dsm, 0\n";
                $body .= "  br i1 %dso, label %sweepd, label %dchk\n";
                $body .= "sweepd:\n";
                $body .= "  %swp = getelementptr i8, ptr %o, i64 8\n";
                $body .= "  %sw0 = load i64, ptr %swp\n";
                $body .= "  %sw1 = or i64 %sw0, " . (string)\Compile\MemoryAbi::DTOR_CALLED_MASK . "\n";
                $body .= "  store i64 %sw1, ptr %swp\n";
                $body .= '  %swi = ptrtoint ptr %o to i64' . "\n";
                $body .= '  %swr = call i64 @manticore_' . $this->mangle($dtorCls)
                       . '____destruct(i64 %swi)' . "\n";
                $body .= "  ret void\n";
                $body .= "dchk:\n";
                $body .= "  %dwp = getelementptr i8, ptr %o, i64 8\n";
                $body .= "  %dw0 = load i64, ptr %dwp\n";
                $body .= "  %dcb = and i64 %dw0, " . $dtorBit . "\n";
                $body .= "  %dcalled = icmp ne i64 %dcb, 0\n";
                $body .= "  br i1 %dcalled, label %members, label %dtor\n";
                $body .= "dtor:\n";
                $body .= "  call i1 @__mir_dtor_unreg(ptr %o)\n";
                $body .= "  %dfl = and i64 %dw0, " . (string)~\Compile\MemoryAbi::RC_MASK . "\n";
                $body .= "  %dhold = or i64 %dfl, " . (string)(\Compile\MemoryAbi::DTOR_CALLED_MASK | 1) . "\n";
                $body .= "  store i64 %dhold, ptr %dwp\n";
                $body .= '  %oi = ptrtoint ptr %o to i64' . "\n";
                $body .= '  %dr = call i64 @manticore_' . $this->mangle($dtorCls)
                       . '____destruct(i64 %oi)' . "\n";
                $body .= "  %dw1 = load i64, ptr %dwp\n";
                $body .= "  %dsh = shl i64 %dw1, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
                $body .= "  %drc = ashr i64 %dsh, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
                $body .= "  %drc1 = sub i64 %drc, 1\n";
                $body .= "  %dfl1 = and i64 %dw1, " . (string)~\Compile\MemoryAbi::RC_MASK . "\n";
                $body .= "  %drcm = and i64 %drc1, " . $rcMask . "\n";
                $body .= "  %dw2 = or i64 %dfl1, %drcm\n";
                $body .= "  store i64 %dw2, ptr %dwp\n";
                $body .= "  %dlive = icmp sgt i64 %drc1, 0\n";
                $body .= "  br i1 %dlive, label %resurrected, label %members\n";
                $body .= "resurrected:\n  ret void\n";
                $body .= "members:\n";
            }
            foreach ($cls->propertyNames as $pn) {
                // The native buffer dies with the object ({@see isBufSlot}); a
                // null handle is a no-op in the runtime.
                if ($this->isBufSlot($cls, $pn)) {
                    $s = (string)$i;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %o, i64 '
                        . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void @__mir_nbuf_free(i64 %v' . $s . ")\n";
                    $i = $i + 1;
                    continue;
                }
                $pt = $cls->propertyTypes[$pn] ?? null;
                if ($pt === null) { continue; }
                // Release obj / string / vec / assoc props (flavor picks the
                // right element-walking helper). Flags were pre-set in
                // scanDropFlags so the helper is already emitted.
                // A CELL slot owns what it holds — every store takes a count
                // ({@see EmitLlvmObjects::emitStoreProperty}) — and gives it back
                // by tag; a slot a `&` promoted holds `cell(REF, box)` and the
                // object's count on the box, which the same tag dispatch returns.
                // Decided by the declared type alone, because this body
                // coalesces by name across modules.
                if ($pt->kind === Type::KIND_CELL && $cls->propertyWidth($pn) === 8) {
                    $s = (string)$i;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %o, i64 '
                        . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void @__mir_cell_drop(i64 %v' . $s . ")\n";
                    $i = $i + 1;
                    continue;
                }
                $flavor = $this->classDropFlavor($cls, $pn, $pt);
                if ($flavor === '') { continue; }
                $rel = $this->dropHelperFor($flavor);
                if ($rel === '') { continue; }
                $s = (string)$i;
                $off = (string)$cls->propertyOffset($pn);
                $body .= '  %g' . $s . ' = getelementptr i8, ptr %o, i64 ' . $off . "\n";
                $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                $body .= '  %p' . $s . ' = inttoptr i64 %v' . $s . " to ptr\n";
                $body .= '  call void ' . $rel . '(ptr %p' . $s . ")\n";
                $i = $i + 1;
            }
            // ★ The DYNAMIC-PROPERTY BAG is a slot like any other, but it is not
            // in propertyNames, so the loop above never saw it and no `$o->dyn =
            // …` object ever gave its bag back: 215 B an object, every stdClass
            // json_decode builds. It is an assoc of cells stamped
            // ARRAY_REPR_CELL whose stores retain the payload, so release_cell
            // is its partner — element-walking at rc → 0 only, which is what
            // lets `clone` share the pointer (it retains, {@see
            // EmitLlvmObjects::emitClone}). Null-safe: the bag is null until the
            // first dynamic store and the helper self-guards.
            if ($cls->usesBag()) {
                $body .= '  %bg = getelementptr i8, ptr %o, i64 ' . (string)$cls->bagOffset() . "\n";
                $body .= "  %bv = load i64, ptr %bg\n";
                $body .= "  %bp = inttoptr i64 %bv to ptr\n";
                $body .= "  call void @__mir_array_release_cell(ptr %bp)\n";
                $i = $i + 1;
            }
            $dropFld = 'ptr null';
            // ⚠ A class with no rc property and no __destruct normally emits NO
            // drop body at all. Under the census that would report alloc > 0,
            // free = 0 and read as a leak for every such class, so the counter
            // itself is reason enough to emit the body.
            $censusOnly = ($body !== '' && $i === 0 && !$hasDtor);
            if ($i > 0 || $hasDtor || $censusOnly) {
                // Plain define → linkonceRuntime promotes it; coalesces by name.
                $defs .= 'define void @__mir_drop_' . $id . "(ptr %o) {\nentry:\n"
                    . $body . "  ret void\n}\n";
                $dropFld = 'ptr @__mir_drop_' . $id;
            }
            $dynFld = 'ptr null';
            if ($this->dynamicMethodMeta) {
                $dynPair = $this->dynamicMethodTableForClass($cls, (string)$id);
                $descs .= $dynPair[0];
                $dynFld = $dynPair[1];
            }
            // The class's DECLARED properties, reachable from a GENERIC runtime
            // helper. `manticore_stdlib.o` holds no user class table, so the
            // json walker's `(array)$v` there yielded `[]` and every object
            // encoded as `{}` ({@see \Compile\Mir\RuntimeLibrary::propsFnSymbol}).
            // Derived from the class alone — identical bytes in every module
            // that emits it, which is what the linkonce_odr coalescing needs.
            $propsFld = 'ptr null';
            $visitFld = 'ptr null';
            // A METHOD enum owns a class row here, and an enum declares no
            // properties — so this loop would leave its descriptor pointing at
            // nothing while {@see EmitLlvm::emitEnumCellSingletons} emitted the
            // body. Point at it; one enum, one answer.
            if (isset($this->enums[$cls->name])) {
                $propsFld = 'ptr ' . \Compile\Mir\RuntimeLibrary::propsFnSymbol((int)$id);
            }
            $hasProps = false;
            foreach ($cls->propertyNames as $pn) {
                if (($cls->propertyTypes[$pn] ?? null) !== null) { $hasProps = true; break; }
            }
            // The props, visit and compare views are functions of their own: each numbers
            // its registers afresh, or every one took the counters the module's last
            // function left behind, and one edit anywhere rewrote all of them.
            $viewSsa = $this->ssa;
            if (($hasProps || $cls->usesBag()) && !$cls->isStruct) {
                $this->ssa = new \Compile\Mir\SsaBuilder();
                $this->ssa->reset();
                $pIr = $this->emitDeclaredPropsArray('%o', $cls->name, true);
                $pRes = $this->lastValue;
                // …then the DYNAMIC bag, in php's order: declared first, then
                // whatever was set on the instance. `stdClass` — every
                // `json_decode` result and every `(object)` cast — declares
                // nothing at all, so without this arm it is the one shape that
                // still encoded as `{}`. `__mir_array_union` is php's `+`: a
                // copy of the left plus the right's missing keys, so the
                // object's own bag is never mutated.
                if ($cls->usesBag()) {
                    $bg = $this->ssa->allocReg();
                    $bv = $this->ssa->allocReg();
                    $un = $this->ssa->allocReg();
                    $pIr .= '  ' . $bg . ' = getelementptr inbounds i8, ptr %o, i64 '
                          . (string)$cls->bagOffset() . "\n";
                    $pIr .= '  ' . $bv . ' = load ptr, ptr ' . $bg . "\n";
                    $pIr .= '  ' . $un . ' = call ptr @__mir_array_union(ptr '
                          . $pRes . ', ptr ' . $bv . ")\n";
                    // `+` COPIES its left side, co-owning its REPR_CELL elements: the
                    // declared map is dead now.
                    $pIr .= '  call void @__mir_array_release(ptr ' . $pRes . ")\n";
                    $pRes = $un;
                }
                $sym = \Compile\Mir\RuntimeLibrary::propsFnSymbol((int)$id);
                $defs .= 'define i64 ' . $sym . "(ptr %o) {\nentry:\n" . $pIr
                    . '  %pri = ptrtoint ptr ' . $pRes . " to i64\n"
                    . "  ret i64 %pri\n}\n";
                $propsFld = 'ptr ' . $sym;
                // The same view WALKED ({@see \Compile\MemoryAbi::
                // DESCRIPTOR_VISIT_FN_OFFSET}): what the json encoder reads, so
                // an object costs no map.
                $vsym = \Compile\Mir\RuntimeLibrary::visitFnSymbol((int)$id);
                $this->ssa = new \Compile\Mir\SsaBuilder();
                $this->ssa->reset();
                $defs .= 'define void ' . $vsym . "(ptr %o, ptr %ctx, ptr %cb) {\nentry:\n"
                    . $this->emitDeclaredPropsVisit($cls->name) . "  ret void\n}\n";
                $visitFld = 'ptr ' . $vsym;
                $this->ssa = $viewSsa;
            }
            // The COMPARE view and group ({@see \Compile\MemoryAbi::
            // DESCRIPTOR_CMP_VIEW_FN_OFFSET}). Same derivation rule as the props
            // view above — a pure function of the class — so it coalesces too.
            $cmpViewFld = 'ptr null';
            $cmpGroup = (int)$id;
            $cmpMark = $this->classCmpMark($cls);
            if (isset($this->enums[$cls->name]) || $cmpMark === 'Uncomparable') {
                // A case is compared by identity alone (its singleton carries
                // ENUM_TAG_MAGIC, which the runtime checks first), and so is a
                // class php declares uncomparable (a CurlHandle, a DeflateContext).
                $cmpGroup = 0;
            } elseif ($cmpMark === 'CompareNone') {
                // php's class has no properties: two instances are equal
                // whatever hidden state this one keeps (a HashContext).
            } elseif (($view = $this->resolveMethodClass($cls->name, '__mcCompareView')) !== '') {
                // php's own compare handler (Time\Duration): the class builds its view.
                $csym = \Compile\Mir\RuntimeLibrary::cmpViewFnSymbol((int)$id);
                $defs .= 'define i64 ' . $csym . "(ptr %o) {\nentry:\n  %oi = ptrtoint ptr %o to i64\n"
                    . '  %cvi = call i64 @manticore_' . $this->mangle($view) . "____mcCompareView(i64 %oi)\n  ret i64 %cvi\n}\n";
                $cmpViewFld = 'ptr ' . $csym;
            } elseif (($hasProps || $cls->usesBag()) && !$cls->isStruct) {
                $keyed = $this->cmpKeyProps($cls);
                if ($keyed !== []) { $cmpGroup = \Compile\MemoryAbi::CMP_GROUP_KEYED; }
                $this->ssa = new \Compile\Mir\SsaBuilder();
                $this->ssa->reset();
                $cIr = $this->emitDeclaredPropsArray('%o', $cls->name, false, true);
                $cRes = $this->lastValue;
                if ($keyed === [] && $cls->usesBag()) {
                    $cbg = $this->ssa->allocReg();
                    $cbv = $this->ssa->allocReg();
                    $cun = $this->ssa->allocReg();
                    $cIr .= '  ' . $cbg . ' = getelementptr inbounds i8, ptr %o, i64 '
                          . (string)$cls->bagOffset() . "\n";
                    $cIr .= '  ' . $cbv . ' = load ptr, ptr ' . $cbg . "\n";
                    $cIr .= '  ' . $cun . ' = call ptr @__mir_array_union(ptr '
                          . $cRes . ', ptr ' . $cbv . ")\n";
                    $cIr .= '  call void @__mir_array_release(ptr ' . $cRes . ")\n";
                    $cRes = $cun;
                }
                $csym = \Compile\Mir\RuntimeLibrary::cmpViewFnSymbol((int)$id);
                $defs .= 'define i64 ' . $csym . "(ptr %o) {\nentry:\n" . $cIr
                    . '  %cvi = ptrtoint ptr ' . $cRes . " to i64\n"
                    . "  ret i64 %cvi\n}\n";
                $cmpViewFld = 'ptr ' . $csym;
                $this->ssa = $viewSsa;
            }
            // Reflection metadata — only for classes reflection can actually
            // reach ({@see ReflectAnalysis}). A class outside the set keeps
            // `ptr null` in its descriptor and emits no full reflection block.
            $jsonFld = 'ptr null';
            $jsonFn = \Compile\Mir\RuntimeLibrary::jsonSerFn((int)$id);
            if (isset($this->sigs->paramTypes[$jsonFn])
                && ($this->classImplements($cls->name, 'JsonSerializable') || $this->resolveMethodClass($cls->name, '__mcJson') !== '' || isset($this->enums[$cls->name])
                    || $cls->name === 'Resource')) {
                $jsonFld = 'ptr @manticore_' . $this->mangle($jsonFn);
            }
            if (!$this->reflectWants($cls->name)) {
                $descs .= \Compile\Mir\RuntimeLibrary::descriptorGlobal(
                    (int)$id, $dropFld, 'ptr null', $dynFld, $propsFld, $cmpViewFld, $cmpGroup, $jsonFld, $visitFld);
                continue;
            }
            // Every field is derived from the class itself, never from anything
            // module-local, so each module emitting this class emits identical
            // bytes — what makes the linkonce_odr coalescing sound (the epic's
            // ODR invariant).
            //
            // The name is a HEADERED, immortal (rc -1) string literal, so
            // __mc_refl_name hands the pointer straight back: no allocation, no
            // retain/release, and it cannot be freed under a caller.
            //
            // Its own symbol, keyed by CLASS ID — deliberately NOT the string
            // pool's `litStr()`. Pool symbols are `@.str.<n>` where n is a
            // module-local counter, so `@.str.7` is a different string in every
            // object: an rmeta referencing one would not be a pure function of
            // the class, breaking exactly the invariant that lets these
            // coalesce. (It would also depend on the pool still being open at
            // emit time.)
            $nameSym = '@.rmeta.name.' . $id;
            $descs .= $this->strGlobalDef($nameSym, $cls->display());
            $flags = 0;
            if ($cls->isFinal)    { $flags = $flags | \Compile\MemoryAbi::RMETA_FLAG_FINAL; }
            if ($cls->isAbstract) { $flags = $flags | \Compile\MemoryAbi::RMETA_FLAG_ABSTRACT; }
            if ($cls->isInternal) { $flags = $flags | \Compile\MemoryAbi::RMETA_FLAG_INTERNAL; }
            // An enum with methods DOES get a ClassDef and lands here; one
            // without is registered separately below. php reports an enum as a
            // class (class_exists('E') is true), so the ENUM bit is additive,
            // not exclusive.
            if (isset($this->enums[$cls->name])) { $flags = $flags | \Compile\MemoryAbi::RMETA_FLAG_ENUM; }
            $parentId = 0;
            $parentNameFld = 'ptr null';
            // A reified specialization (`Voter$of$string`) reports its ORIGIN's name, and its parent is that origin: a
            // name-keyed lookup of the parent would find the specialization again and `getParentClass()` would never end.
            // php sees one class, so skip to the first ancestor with another name.
            $pcd = ($cls->parent !== '' && isset($this->classes[$cls->parent])) ? $this->classes[$cls->parent] : null;
            $hops = 0;
            while ($pcd !== null && $pcd->display() === $cls->display() && $hops < 8) {
                $pcd = ($pcd->parent !== '' && isset($this->classes[$pcd->parent])) ? $this->classes[$pcd->parent] : null;
                $hops = $hops + 1;
            }
            if ($pcd !== null && $pcd->display() !== $cls->display()) {
                $parentId = $pcd->classId;
                // The parent's name, so getParentClass() is find(parent_name) —
                // the registry is name-keyed, and this saves a second lookup
                // structure keyed by id. Its own symbol for the same reason the
                // class name has one.
                $pnSym = '@.rmeta.pname.' . $id;
                $descs .= $this->strGlobalDef($pnSym, $pcd->display());
                $parentNameFld = 'ptr ' . $this->strSymBytes($pnSym);
            }
            $mPair = $this->rmetaMethodTable($cls, $id);
            $descs .= $mPair[0];
            $mFlds = $mPair[1];
            $pPair = $this->rmetaPropTable($cls, $id);
            $descs .= $pPair[0];
            $pFlds = $pPair[1];
            $aPair = $this->attrTableFor($cls->attributes, $cls->name, 'c', '', '@.rmeta.cattr.' . $id);
            $descs .= $aPair[0];
            $attrsFlds = 'i64 ' . (string)$aPair[1] . ', '
                       . ($aPair[2] === 'null' ? 'ptr null' : 'ptr ' . $aPair[2]);
            $kPair = $this->rmetaConstTable($cls, $id);
            $descs .= $kPair[0];
            $constsFnFld = 'ptr null';
            $constsFn = \Compile\Mir\Passes\ReflectSynth::constsFn($cls->name);
            if (isset($this->sigs->paramTypes[$constsFn])) {
                $constsFnFld = 'ptr @manticore_' . $this->mangle($constsFn);
            }
            $ifacesFnFld = 'ptr null';
            $ifacesFn = \Compile\Mir\Passes\ReflectSynth::ifacesFn($cls->name);
            if (isset($this->sigs->paramTypes[$ifacesFn])) {
                $ifacesFnFld = 'ptr @manticore_' . $this->mangle($ifacesFn);
            }
            $fileFnFld = 'ptr null';
            $fileFn = \Compile\Mir\Passes\ReflectSynth::fileFn($cls->name);
            if (isset($this->sigs->paramTypes[$fileFn])) {
                $fileFnFld = 'ptr @manticore_' . $this->mangle($fileFn);
            }
            $docFnFld = 'ptr null';
            $docFn = \Compile\Mir\Passes\ReflectSynth::docFn($cls->name);
            if (isset($this->sigs->paramTypes[$docFn])) {
                $docFnFld = 'ptr @manticore_' . $this->mangle($docFn);
            }
            $descs .= \Compile\Mir\RuntimeLibrary::rmetaGlobal(
                $id, 'ptr ' . $this->strSymBytes($nameSym), $flags, $parentId,
                $parentNameFld, $mFlds, $pFlds, $this->ctorTrampField($cls), $attrsFlds,
                $constsFnFld, $ifacesFnFld, $fileFnFld, $docFnFld, $kPair[1]);
            $descs .= \Compile\Mir\RuntimeLibrary::descriptorGlobal(
                (int)$id, $dropFld, \Compile\Mir\RuntimeLibrary::rmetaField((int)$id),
                $dynFld, $propsFld, $cmpViewFld, $cmpGroup, $jsonFld, $visitFld);
            // Registry entry, so a NAME can find this class at runtime.
            $descs .= \Compile\Mir\RuntimeLibrary::reflNodeAndCtor($id);
            $reflIds[] = $id;
        }
        // Interfaces, traits, and enums WITHOUT methods never reach the loop
        // above: an interface has no ClassDef at all (Module::$interfaceNames is
        // names only), and an enum gets one only when it declares a method. They
        // still belong in the registry — it is the runtime CLASS TABLE, and
        // interface_exists($runtimeName) / get_declared_interfaces() have nothing
        // else to ask.
        //
        // They key by NAME, not class id, because they have no id: still a pure
        // function of the entry's own identity, so the linkonce_odr coalescing
        // stays sound. They carry no parent/method/property tables — nothing
        // reads those for a name-existence answer.
        $descs .= $this->reflNameOnlyEntries($reflIds);
        if ($this->rt->needsCc) {
            $descs .= '@__mir_cc_names_n = internal constant i64 ' . (string)(\count($ccNameWords) >> 1) . "\n";
            $descs .= '@__mir_cc_names = internal constant [' . (string)\count($ccNameWords) . ' x i64] '
                . ($ccNameWords === [] ? 'zeroinitializer' : '[' . \implode(', ', $ccNameWords) . ']') . "\n";
        }
        // Ф5 ReflectionFunction: a metadata row + registry entry per reflected
        // free function. Its startup ctors join the SAME @llvm.global_ctors array
        // (LLVM permits only one), so they are handed to reflRegistry below.
        $fnRegCtors = [];
        $descs .= $this->fnMetaRuntime($fnRegCtors);
        // The name→rmeta registry: list head, the global_ctors array that fills
        // it, and __mc_refl_find. Nothing is emitted for a module with no
        // classes, so a program that declares none carries no startup cost.
        $this->rt->needsStrcmp = true;
        $descs .= $this->nameIcmpFn() . \Compile\Mir\RuntimeLibrary::reflRegistry($reflIds, $fnRegCtors);
        // Indirect dispatch: load the per-object descriptor (header slot 0),
        // then its drop_fn (descriptor offset 8), and call it. The body is
        // identical in every object → linkonce_odr coalesces it cleanly.
        $dynRuntime = '';
        if ($this->dynamicMethodMeta) {
            $this->rt->needsStrcmp = true;
            $dynRuntime = $this->nameIcmpFn() . \Compile\Mir\RuntimeLibrary::dynamicMethodRuntime();
        }
        // The weak-reference death hook (prelude/weak.php): null until a
        // WeakMap / WeakReference first enrolls an object, then the prelude's
        // `__mc_weak_forget(addr)`. Every free — rc zero or the cycle
        // collector — passes here, in every module, so the pointer is the one
        // shared word and no module names the prelude function itself.
        $out = "@__mc_weak_hook = linkonce_odr global ptr null\n";
        $out .= "define void @__mir_drop_dispatch(ptr %p) {\nentry:\n";
        $out .= "  %wh = load ptr, ptr @__mc_weak_hook\n";
        $out .= "  %whz = icmp eq ptr %wh, null\n";
        $out .= "  br i1 %whz, label %drop, label %weak\n";
        $out .= "weak:\n";
        $out .= "  %wa = ptrtoint ptr %p to i64\n";
        $out .= "  %wr = call i64 %wh(i64 %wa)\n";
        $out .= "  br label %drop\n";
        $out .= "drop:\n";
        $out .= "  %descI = load i64, ptr %p\n";
        $out .= "  %dz = icmp eq i64 %descI, 0\n";
        $out .= "  br i1 %dz, label %end, label %have\n";
        $out .= "have:\n";
        $out .= "  %desc = inttoptr i64 %descI to ptr\n";
        $out .= "  %dfp = getelementptr i8, ptr %desc, i64 8\n";
        $out .= "  %df = load ptr, ptr %dfp\n";
        $out .= "  %fz = icmp eq ptr %df, null\n";
        $out .= "  br i1 %fz, label %end, label %call\n";
        $out .= "call:\n";
        $out .= "  call void %df(ptr %p)\n";
        $out .= "  br label %end\n";
        $out .= "end:\n  ret void\n}\n";
        // Class descriptors, reflection tables and drop bodies are the bulk of a large program's
        // preamble (237 MB for Laravel); passed up as a string they were copied at every level that
        // appends them. A staged module spools them straight to a file and sends up a marker.
        return $this->spoolPreamble([$dynRuntime, $descs, $defs, $out]);
    }

    /**
     * Bacon-Rajan synchronous cycle collector (opt-in, gated by needsCc).
     * The obj rc word packs `rc | color | buffered` (see MemoryAbi); rc is
     * the SIGNED low-56-bit field (trial deletion drives it negative).
     * `gc_collect_cycles()` runs MarkRoots → ScanRoots → CollectRoots over
     * the candidate buffer populated by `cc_add_root` (from obj release's
     * keep branch). Children = obj-typed (non-struct) properties only —
     * strings/vecs don't hold object refs that form collectable cycles.
     */

    /** `MANTICORE_CC_TRACE` line formats, keyed by trace-point id. */
    private const CC_TRACE_FMTS = [
        'rcfree' => '[RC] free %p',
        'cwfree' => '[CC] cw free %p',
        'mrfree' => '[CC] mr free %p',
        'push'   => '[CC] push %p cnt=%lld buf=%p',
        'begin'  => '[CC] begin cnt=%lld buf=%p',
        'end'    => '[CC] end cnt=%lld buf=%p',
        'pushact' => '[CC] push-during-collect %p col=%lld',
        'cwskip'  => '[CC] cw-skip %p col=%lld buf=%lld',
        'blocked' => '[CC] free-blocked-buffered %p',
        'root'    => '[CC] root %p col=%lld',
        'mg'      => '[CC] mg-dec %p rc=%lld',
        'sb'      => '[CC] sb-inc %p rc=%lld',
        'scan'    => '[CC] scan %p col=%lld rc=%lld',
        'white'   => '[CC] white %p',
        'rel'     => '[RC] rel %p rc=%lld from=%p fn=%s',
        'ret'     => '[RC] ret %p rc=%lld from=%p fn=%s',
        // The STRING half carries `fn=` for the same reason the obj half does:
        // `from=` is a return address in a PIE and nothing in-process knows
        // the slide, so it names nobody. A string UAF on the symfony T5 build
        // came down to four releases against three retains in one window, and
        // without the frame the four were indistinguishable.
        'sret'    => '[SR] ret %p from=%p fn=%s',
        'srel'    => '[SR] rel %p from=%p fn=%s',
    ];

    /** The trace's format strings, at module scope (a global cannot sit in a body). */
    private function ccTraceGlobals(): string
    {
        if (!\Compile\Debug::$ccTrace) { return ''; }
        $out = '';
        $out .= self::NOFN_GLOBAL;
        // The trace calls are BAKED into the binary but SILENT until the
        // runtime env `MANTICORE_CC_TRACE_RT` is set: every line goes through
        // this function pointer, a no-op by default. A compiler built with the
        // trace baked in would otherwise trace its OWN pass-1 self-build —
        // gigabytes before the binary under study ever runs (it filled the disk
        // once). `main` flips the pointer to dprintf when the env is present.
        $out .= "@__mir_cc_trace_fn = global ptr @__mir_cc_trace_noop\n";
        $out .= "define i32 @__mir_cc_trace_noop(i32 %fd, ptr %fmt, ...) {\nentry:\n  ret i32 0\n}\n";
        $out .= "@.cct.env = private unnamed_addr constant [22 x i8] c\"MANTICORE_CC_TRACE_RT\\00\", align 1\n";
        foreach (self::CC_TRACE_FMTS as $id => $fmt) {
            $out .= '@.cct.' . $id . ' = private unnamed_addr constant ['
                . (string)(\strlen($fmt) + 2) . ' x i8] c"' . $fmt . '\0A\00", align 1' . "\n";
        }
        return $out;
    }

    /** Printed for an rc event with no compiler frame on the backtrace. */
    private const NOFN_GLOBAL =
        "@.cct.nofn = private unnamed_addr constant [2 x i8] c\"?\\00\", align 1\n";

    /**
     * The PHP function name at the top of the compiler's own backtrace, as a
     * `%s` operand for {@see ccTrace}.
     *
     * `llvm.returnaddress` alone needs the image slide to symbolise and the
     * binary is PIE, so the raw `from=` is unreadable in practice. The compiler
     * already maintains `@__mir_bt_name` for its own backtraces; reading the
     * top frame names the site outright, which is the whole reason this trace
     * gets read. `$tag` prefixes the registers so retain and release can both
     * use it in one module without colliding.
     */
    /** `MANTICORE_DEBUG_VERIFY`: a string rc word is a small count (an
     *  immortal is negative and was routed away before this); a word above
     *  2^31 is not a count but the WORD AT `p-8` OF SOMETHING ELSE — the
     *  string rc paths are self-routing, so a pointer 8 past a pointer-sized
     *  field (`&$obj->prop`, a slot address) lands here and the increment
     *  corrupts that field by exactly one. Abort at the first touch, naming
     *  the pointer, the word and the return address (lldb: `image lookup -a`). */
    private function strRcMisrouteGuard(string $p, string $w, string $tag): string
    {
        if (!\Compile\Debug::$verify) { return ''; }
        $this->libcExtra['retaddr'] = 'declare ptr @llvm.returnaddress(i32)';
        $o  = '  %' . $tag . 'mbig = icmp ugt i64 ' . $w . ", 2147483648\n";
        $o .= '  br i1 %' . $tag . 'mbig, label %' . $tag . 'mfail, label %' . $tag . "mok\n";
        $o .= $tag . "mfail:\n";
        $o .= '  %' . $tag . "mra = call ptr @llvm.returnaddress(i32 0)\n";
        if ($this->rt->needsOutBuf) { $o .= "  call void @__mir_out_flush()\n"; }
        $o .= '  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.vfy.strmis, ptr ' . $p . ', i64 ' . $w
            . ', ptr %' . $tag . "mra)\n";
        $o .= "  call void @abort()\n  unreachable\n";
        $o .= $tag . "mok:\n";
        return $o;
    }

    private function btNameIr(string $tag): string
    {
        $o  = '  %' . $tag . "btd = load i64, ptr @__mir_bt_depth\n";
        $o .= '  %' . $tag . 'btok = icmp sgt i64 %' . $tag . "btd, 0\n";
        $o .= '  %' . $tag . 'btc = icmp slt i64 %' . $tag . "btd, 4096\n";
        $o .= '  %' . $tag . 'btm = select i1 %' . $tag . 'btc, i64 %' . $tag . 'btd, i64 4096' . "\n";
        $o .= '  %' . $tag . 'btr = sub i64 %' . $tag . "btm, 1\n";
        $o .= '  %' . $tag . 'bti = select i1 %' . $tag . 'btok, i64 %' . $tag . "btr, i64 0\n";
        $o .= '  %' . $tag . 'btg = getelementptr inbounds [4096 x i64], ptr @__mir_bt_name, i64 0, i64 %'
            . $tag . "bti\n";
        $o .= '  %' . $tag . 'btv = load i64, ptr %' . $tag . "btg\n";
        $o .= '  %' . $tag . 'btp = inttoptr i64 %' . $tag . "btv to ptr\n";
        $o .= '  %' . $tag . 'fn = select i1 %' . $tag . 'btok, ptr %' . $tag
            . "btp, ptr @.cct.nofn\n";
        return $o;
    }

    /** One `[ARC] mov` line: the grow that moved `$old` to `$new`. `$tag`
     *  keeps the three arms' registers apart within the one function. */
    private function arcMove(string $old, string $new, string $tag): string
    {
        if (!\Compile\Debug::$arrRcTrace) { return ''; }
        return '  %mv' . $tag . " = call ptr @__mir_bt_top()\n"
             . '  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.arc.mov, ptr '
             . $old . ', ptr ' . $new . ', ptr %mv' . $tag . ")\n";
    }

    /** `MANTICORE_CC_TRACE` line: one dprintf to fd 2, args already in regs. */
    private function ccTrace(string $id, string $args): string
    {
        if (!\Compile\Debug::$ccTrace) { return ''; }
        $fp = '%cct.fp.' . (string)($this->ccTraceSeq++);
        return '  ' . $fp . " = load ptr, ptr @__mir_cc_trace_fn\n"
            . '  call i32 (i32, ptr, ...) ' . $fp . '(i32 2, ptr @.cct.' . $id
            . ', ' . $args . ")\n";
    }

    /** Unique register suffix for the {@see ccTrace} function-pointer load. */
    private int $ccTraceSeq = 0;

    /**
     * The collector's entry points a SHARED runtime body calls. `__mir_rc_release`
     * and `__mir_alloc_tagged` are linkonce_odr: a program links ONE copy, which
     * may come from a module that carries no collector (the stdlib). Their bodies
     * must therefore not depend on this module's features — they call these
     * hooks, declared `extern_weak` where the collector is absent and null-tested
     * before each call. A program with the collector anywhere resolves them.
     */
    private function ccWeakHooks(): string
    {
        if ($this->rt->needsCc || $this->ccHooksDeclared) { return ''; }
        $this->ccHooksDeclared = true;
        $this->weakSyms['__manticore_cc_add_root'] = true;
        $this->weakSyms['__manticore_cc_unroot'] = true;
        $this->weakSyms['__manticore_cc_autogc'] = true;
        $this->weakSyms['__manticore_cc_collect_cycles'] = true;
        $this->weakSyms['__manticore_cc_closure_root'] = true;
        $this->weakSyms['__manticore_cc_closure_unroot'] = true;
        // `gc_collect_cycles()` in a LIBRARY ({@see EmitLlvmBuiltins::biGcCollect})
        // runs the program's collector, or frees nothing when it has none.
        return "declare extern_weak void @__manticore_cc_add_root(ptr)\n"
            . "declare extern_weak i1 @__manticore_cc_unroot(ptr)\n"
            . "declare extern_weak void @__manticore_cc_autogc()\n"
            . "declare extern_weak i64 @__manticore_cc_collect_cycles()\n"
            . "declare extern_weak void @__manticore_cc_closure_root(ptr)\n"
            . "declare extern_weak void @__manticore_cc_closure_unroot(ptr)\n"
            . "define i64 @__mc_gc_collect_weak() {\nentry:\n"
            . "  %has = icmp ne ptr @__manticore_cc_collect_cycles, null\n"
            . "  br i1 %has, label %run, label %none\n"
            . "run:\n  %n = call i64 @__manticore_cc_collect_cycles()\n  ret i64 %n\n"
            . "none:\n  ret i64 0\n}\n";
    }

    /** {@see ccWeakHooks} declares the hooks once per module. */
    private bool $ccHooksDeclared = false;

    /**
     * A buffered object whose count reached zero outside a collection leaves the
     * root buffer NOW: its slot ({@see MemoryAbi::CC_SLOT_MASK}) names its entry,
     * the last entry moves into it, and the answer 1 tells `__mir_rc_release` to
     * free the object like an unbuffered one. The buffer then holds only live
     * candidates. It used to keep a dropped SHELL there until the next collection,
     * which grew the heap with automatic collection off and made every
     * collection walk the corpses.
     *
     * Answer 0 = the collector keeps it: during a collection (its CollectRoots arm
     * decides), or a slot past the field's range, where the object is dropped as
     * php does and only its shell waits ({@see MemoryAbi::COLOR_DEAD}).
     */
    private function ccUnrootIr(): string
    {
        $DEAD = (string)\Compile\MemoryAbi::COLOR_DEAD;
        $out = "define i1 @__manticore_cc_unroot(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %bact = load i64, ptr @__manticore_cc_active\n";
        $out .= "  %bbusy = icmp ne i64 %bact, 0\n";
        $out .= "  br i1 %bbusy, label %keep, label %bchk\n";
        $out .= "bchk:\n";
        $out .= "  %bcol = call i64 @__cc_color(ptr %p)\n";
        $out .= "  %bdead = icmp eq i64 %bcol, " . $DEAD . "\n";
        $out .= "  br i1 %bdead, label %keep, label %slot\n";
        $out .= "slot:\n";
        $out .= "  %got = call i1 @__cc_detach(ptr %p)\n";
        $out .= "  br i1 %got, label %freed, label %shell\n";
        $out .= "freed:\n";
        $out .= "  ret i1 1\n";
        $out .= "shell:\n";
        $out .= "  call void @__cc_setcolor(ptr %p, i64 " . $DEAD . ")\n";
        $out .= $this->profBump(25);
        $out .= "  call void @__mir_drop_dispatch(ptr %p)\n";
        $out .= "  br label %keep\n";
        $out .= "keep:\n";
        $out .= "  ret i1 0\n}\n";
        return $out;
    }

    /**
     * Auto-collection at an allocation ({@see __mir_alloc_tagged}): when the root
     * buffer reaches the adaptive threshold, collect, then adjust the threshold as
     * php's gc_adjust_threshold does.
     */
    /** A full collection runs once the old generation grew by 1/RATIO ({@see ccAutoGcIr}). */
    private const CC_FULL_RATIO = 4;

    /** Young collections in a row after which old candidates force a full one. */
    private const CC_YOUNG_PER_FULL = 64;

    private function ccAutoGcIr(): string
    {
        $out = "define void @__manticore_cc_autogc() {\n";
        $out .= "entry:\n";
        $out .= "  %gcact = load i64, ptr @__manticore_cc_active\n";
        $out .= "  %gcoff = load i64, ptr @__manticore_cc_gcoff\n";
        $out .= "  %gcact2 = or i64 %gcact, %gcoff\n";
        $out .= "  %gcbusy = icmp ne i64 %gcact2, 0\n";
        $out .= "  br i1 %gcbusy, label %gcskip, label %gccheck\n";
        // The closure root buffer has its own trigger ({@see ccClosureCycleIr}).
        $out .= "gccheck:\n";
        $out .= "  %cgcnt = load i64, ptr @__manticore_cc_ccount\n";
        $out .= "  %cgthr = load i64, ptr @__cc_cg_thr\n";
        $out .= "  %cghit = icmp sge i64 %cgcnt, %cgthr\n";
        $out .= "  br i1 %cghit, label %cgrun, label %gcobj\n";
        $out .= "cgrun:\n";
        $out .= "  %cgfreed = call i64 @__cc_cg_collect()\n";
        $out .= "  br label %gcobj\n";
        $out .= "gcobj:\n";
        $out .= "  %gccnt = load i64, ptr @__manticore_cc_count\n";
        $out .= "  %gcthr = load i64, ptr @__manticore_cc_threshold\n";
        // FULL when the old generation has grown by 1/RATIO since the last full
        // collection, or holds as many candidates as it held survivors (both
        // measured against at least the default threshold): CPython's 25% rule,
        // plus a bound on old garbage when nothing is promoted. A young
        // collection becomes full after CC_YOUNG_PER_FULL young ones while old
        // candidates wait, so every garbage cycle is collected eventually.
        $out .= "  %gcoc = load i64, ptr @__manticore_cc_ocount\n";
        $out .= "  %gcpr = load i64, ptr @__manticore_cc_promoted\n";
        $out .= "  %gcol = load i64, ptr @__manticore_cc_oldlive\n";
        $out .= "  %gcflo = icmp slt i64 %gcol, " . (string)\Compile\Debug::$autoGcThreshold . "\n";
        $out .= "  %gcbase = select i1 %gcflo, i64 " . (string)\Compile\Debug::$autoGcThreshold . ", i64 %gcol\n";
        $out .= "  %gcpr4 = mul i64 %gcpr, " . (string)self::CC_FULL_RATIO . "\n";
        $out .= "  %gcpend = add i64 %gcpr4, %gcoc\n";
        $out .= "  %gcgrew = icmp sgt i64 %gcpend, %gcbase\n";
        $out .= "  br i1 %gcgrew, label %gcfull, label %gcyq\n";
        $out .= "gcyq:\n";
        $out .= "  %gchit = icmp sge i64 %gccnt, %gcthr\n";
        $out .= "  br i1 %gchit, label %gcyrun, label %gcskip\n";
        $out .= "gcyrun:\n";
        $out .= "  %gcys = load i64, ptr @__manticore_cc_ysince\n";
        $out .= "  %gcyold = icmp sge i64 %gcys, " . (string)self::CC_YOUNG_PER_FULL . "\n";
        $out .= "  %gcwait = icmp sgt i64 %gcoc, 0\n";
        $out .= "  %gcdue = and i1 %gcyold, %gcwait\n";
        $out .= "  %gcmode = zext i1 %gcdue to i64\n";
        $out .= "  br label %gcrun\n";
        $out .= "gcfull:\n";
        $out .= "  br label %gcrun\n";
        $out .= "gcrun:\n";
        $out .= "  %gcm = phi i64 [ %gcmode, %gcyrun ], [ 1, %gcfull ]\n";
        $out .= "  %gcfreed = call i64 @__manticore_cc_collect(i64 %gcm)\n";
        // php's gc_adjust_threshold: under 100 freed, +10000 (to 1e9); a
        // productive run steps back toward the default. Every Token of a
        // php-cs-fixer run is a root, and a fixed threshold re-walked the
        // live token graph every 10000 of them.
        $out .= "  %gcfew = icmp slt i64 %gcfreed, 100\n";
        $out .= "  %gcup = add i64 %gcthr, 10000\n";
        $out .= "  %gccap = icmp sgt i64 %gcup, 1000000000\n";
        $out .= "  %gcupc = select i1 %gccap, i64 %gcthr, i64 %gcup\n";
        $out .= "  %gcabove = icmp sgt i64 %gcthr, " . (string)\Compile\Debug::$autoGcThreshold . "\n";
        $out .= "  %gcdn = sub i64 %gcthr, 10000\n";
        $out .= "  %gcdnc = select i1 %gcabove, i64 %gcdn, i64 %gcthr\n";
        $out .= "  %gcnew = select i1 %gcfew, i64 %gcupc, i64 %gcdnc\n";
        $out .= "  store i64 %gcnew, ptr @__manticore_cc_threshold\n";
        $out .= "  br label %gcskip\n";
        $out .= "gcskip:\n";
        $out .= "  ret void\n}\n";
        return $out;
    }

    /**
     * `MANTICORE_CC_STATS=1` — a census of what the cycle collector does, read at
     * RUN time (the first collection looks the variable up once; unset, a
     * collection costs two calls that return at once and one load). At exit it
     * prints collections run, roots scanned, objects freed and the 15 classes
     * with the most objects on the collector's garbage list (white cycle members
     * and black rc-0 roots), keyed by class id and named from `@__mir_cc_names`.
     */
    private function ccCensusIr(): string
    {
        $this->libcExtra['getenv'] = 'declare ptr @getenv(ptr)';
        $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
        $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        $this->libcExtra['clock'] = 'declare i64 @clock()';
        $out = "@__cc_census_inited = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_on = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_runs = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_roots = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_freed = linkonce_odr global i64 0\n";
        // process CPU time inside the collector (clock(), microseconds)
        $out .= "@__cc_census_t0 = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_us = linkonce_odr global i64 0\n";
        $out .= "@__cc_census_tab = linkonce_odr global [8192 x i64] zeroinitializer\n";
        $out .= "@__cc_census_rtab = linkonce_odr global [8192 x i64] zeroinitializer\n";
        $out .= "@.cc.env = private unnamed_addr constant [19 x i8] c\"MANTICORE_CC_STATS\\00\"\n";
        $hdr = '[cc-stats] collections=%lld full=%lld roots=%lld marked=%lld freed=%lld garbage=%lld cpu_ms=%lld';
        $out .= '@.cc.hdr = private unnamed_addr constant [' . (string)(\strlen($hdr) + 2) . ' x i8] c"' . $hdr . '\0A\00"' . "\n";
        $out .= "@.cc.row = private unnamed_addr constant [25 x i8] c\"  %9lld  id=%lld  %c %s\\0A\\00\"\n";
        $out .= "@.cc.rhdr = private unnamed_addr constant [36 x i8] c\"[cc-stats] roots scanned, by class\\0A\\00\"\n";
        $out .= "@.cc.unk = private unnamed_addr constant [2 x i8] c\"?\\00\"\n";
        $out .= "define void @__cc_census_begin(i64 %roots) {\n";
        $out .= "entry:\n";
        $out .= "  %ini = load i64, ptr @__cc_census_inited\n";
        $out .= "  %isi = icmp ne i64 %ini, 0\n";
        $out .= "  br i1 %isi, label %chk, label %init\n";
        $out .= "init:\n";
        $out .= "  store i64 1, ptr @__cc_census_inited\n";
        $out .= "  %e = call ptr @getenv(ptr @.cc.env)\n";
        $out .= "  %enz = icmp ne ptr %e, null\n";
        $out .= "  br i1 %enz, label %arm, label %chk\n";
        $out .= "arm:\n";
        $out .= "  store i64 1, ptr @__cc_census_on\n";
        $out .= "  call i32 @atexit(ptr @__cc_census_report)\n";
        $out .= "  br label %chk\n";
        $out .= "chk:\n";
        $out .= "  %on = load i64, ptr @__cc_census_on\n";
        $out .= "  %ison = icmp ne i64 %on, 0\n";
        $out .= "  br i1 %ison, label %acc, label %done\n";
        $out .= "acc:\n";
        $out .= "  %r0 = load i64, ptr @__cc_census_runs\n";
        $out .= "  %r1 = add i64 %r0, 1\n";
        $out .= "  store i64 %r1, ptr @__cc_census_runs\n";
        $out .= "  %s0 = load i64, ptr @__cc_census_roots\n";
        $out .= "  %s1 = add i64 %s0, %roots\n";
        $out .= "  store i64 %s1, ptr @__cc_census_roots\n";
        $out .= "  %ip = alloca i64\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %rl\n";
        $out .= "rl:\n";
        $out .= "  %i = load i64, ptr %ip\n";
        $out .= "  %rgo = icmp slt i64 %i, %roots\n";
        $out .= "  br i1 %rgo, label %rb, label %tim\n";
        $out .= "rb:\n";
        $out .= "  %buf = load ptr, ptr @__manticore_cc_roots\n";
        $out .= "  %sp = getelementptr ptr, ptr %buf, i64 %i\n";
        $out .= "  %p = load ptr, ptr %sp\n";
        $out .= "  call void @__cc_census_note(ptr @__cc_census_rtab, ptr %p)\n";
        $out .= "  %in = add i64 %i, 1\n";
        $out .= "  store i64 %in, ptr %ip\n";
        $out .= "  br label %rl\n";
        $out .= "tim:\n";
        $out .= "  %t0 = call i64 @clock()\n";
        $out .= "  store i64 %t0, ptr @__cc_census_t0\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        $out .= "define void @__cc_census_end(i64 %freed) {\n";
        $out .= "entry:\n";
        $out .= "  %on = load i64, ptr @__cc_census_on\n";
        $out .= "  %ison = icmp ne i64 %on, 0\n";
        $out .= "  br i1 %ison, label %acc, label %done\n";
        $out .= "acc:\n";
        $out .= "  %f0 = load i64, ptr @__cc_census_freed\n";
        $out .= "  %f1 = add i64 %f0, %freed\n";
        $out .= "  store i64 %f1, ptr @__cc_census_freed\n";
        $out .= "  %t1 = call i64 @clock()\n";
        $out .= "  %t0 = load i64, ptr @__cc_census_t0\n";
        $out .= "  %dt = sub i64 %t1, %t0\n";
        $out .= "  %u0 = load i64, ptr @__cc_census_us\n";
        $out .= "  %u1 = add i64 %u0, %dt\n";
        $out .= "  store i64 %u1, ptr @__cc_census_us\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        $out .= "define void @__cc_census_note(ptr %tab, ptr %o) {\n";
        $out .= "entry:\n";
        $out .= "  %di = load i64, ptr %o\n";
        $out .= "  %dp = inttoptr i64 %di to ptr\n";
        $out .= "  %id = load i64, ptr %dp\n";
        $out .= "  %hm = mul i64 %id, -7046029254386353131\n";
        $out .= "  %h0 = lshr i64 %hm, 52\n";
        $out .= "  %hp = alloca i64\n";
        $out .= "  store i64 %h0, ptr %hp\n";
        $out .= "  br label %probe\n";
        $out .= "probe:\n";
        $out .= "  %h = load i64, ptr %hp\n";
        $out .= "  %ki = mul i64 %h, 2\n";
        $out .= "  %kp = getelementptr i64, ptr %tab, i64 %ki\n";
        $out .= "  %key = load i64, ptr %kp\n";
        $out .= "  %hit = icmp eq i64 %key, %id\n";
        $out .= "  %empty = icmp eq i64 %key, 0\n";
        $out .= "  %take = or i1 %hit, %empty\n";
        $out .= "  br i1 %take, label %bump, label %next\n";
        $out .= "next:\n";
        $out .= "  %hn = add i64 %h, 1\n";
        $out .= "  %hw = and i64 %hn, 4095\n";
        $out .= "  store i64 %hw, ptr %hp\n";
        $out .= "  br label %probe\n";
        $out .= "bump:\n";
        $out .= "  store i64 %id, ptr %kp\n";
        $out .= "  %cp = getelementptr i64, ptr %kp, i64 1\n";
        $out .= "  %c0 = load i64, ptr %cp\n";
        $out .= "  %c1 = add i64 %c0, 1\n";
        $out .= "  store i64 %c1, ptr %cp\n";
        $out .= "  ret void\n}\n";
        $out .= "define void @__cc_census_garbage() {\n";
        $out .= "entry:\n";
        $out .= "  %ip = alloca i64\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %lp\n";
        $out .= "lp:\n";
        $out .= "  %i = load i64, ptr %ip\n";
        $out .= "  %n = load i64, ptr @__manticore_cc_gcount\n";
        $out .= "  %go = icmp slt i64 %i, %n\n";
        $out .= "  br i1 %go, label %body, label %done\n";
        $out .= "body:\n";
        $out .= "  %buf = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %sp = getelementptr i64, ptr %buf, i64 %i\n";
        $out .= "  %w = load i64, ptr %sp\n";
        $out .= "  %pi = and i64 %w, -2\n";
        $out .= "  %p = inttoptr i64 %pi to ptr\n";
        $out .= "  call void @__cc_census_note(ptr @__cc_census_tab, ptr %p)\n";
        $out .= "  %in = add i64 %i, 1\n";
        $out .= "  store i64 %in, ptr %ip\n";
        $out .= "  br label %lp\n";
        $out .= "done:\n  ret void\n}\n";
        $out .= "define ptr @__cc_census_name(i64 %id) {\n";
        $out .= "entry:\n";
        $out .= "  %n = load i64, ptr @__mir_cc_names_n\n";
        $out .= "  %ip = alloca i64\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %lp\n";
        $out .= "lp:\n";
        $out .= "  %i = load i64, ptr %ip\n";
        $out .= "  %go = icmp slt i64 %i, %n\n";
        $out .= "  br i1 %go, label %body, label %miss\n";
        $out .= "body:\n";
        $out .= "  %ki = mul i64 %i, 2\n";
        $out .= "  %kp = getelementptr i64, ptr @__mir_cc_names, i64 %ki\n";
        $out .= "  %key = load i64, ptr %kp\n";
        $out .= "  %eq = icmp eq i64 %key, %id\n";
        $out .= "  br i1 %eq, label %hit, label %cont\n";
        $out .= "hit:\n";
        $out .= "  %vp = getelementptr i64, ptr %kp, i64 1\n";
        $out .= "  %v = load i64, ptr %vp\n";
        $out .= "  %np = inttoptr i64 %v to ptr\n";
        $out .= "  ret ptr %np\n";
        $out .= "cont:\n";
        $out .= "  %in = add i64 %i, 1\n";
        $out .= "  store i64 %in, ptr %ip\n";
        $out .= "  br label %lp\n";
        $out .= "miss:\n  ret ptr @.cc.unk\n}\n";
        $out .= "define void @__cc_census_report() {\n";
        $out .= "entry:\n";
        // total of the garbage table = objects that went through the garbage list
        $out .= "  %j = alloca i64\n  %tot = alloca i64\n";
        $out .= "  store i64 0, ptr %tot\n  store i64 0, ptr %j\n";
        $out .= "  br label %sum\n";
        $out .= "sum:\n";
        $out .= "  %sj = load i64, ptr %j\n";
        $out .= "  %sgo = icmp slt i64 %sj, 4096\n";
        $out .= "  br i1 %sgo, label %sumb, label %hdr\n";
        $out .= "sumb:\n";
        $out .= "  %sci = mul i64 %sj, 2\n";
        $out .= "  %scp0 = getelementptr i64, ptr @__cc_census_tab, i64 %sci\n";
        $out .= "  %scp = getelementptr i64, ptr %scp0, i64 1\n";
        $out .= "  %sc = load i64, ptr %scp\n";
        $out .= "  %st = load i64, ptr %tot\n";
        $out .= "  %st1 = add i64 %st, %sc\n";
        $out .= "  store i64 %st1, ptr %tot\n";
        $out .= "  %sj1 = add i64 %sj, 1\n";
        $out .= "  store i64 %sj1, ptr %j\n";
        $out .= "  br label %sum\n";
        $out .= "hdr:\n";
        $out .= "  %runs = load i64, ptr @__cc_census_runs\n";
        $out .= "  %roots = load i64, ptr @__cc_census_roots\n";
        $out .= "  %freed = load i64, ptr @__cc_census_freed\n";
        $out .= "  %total = load i64, ptr %tot\n";
        $out .= "  %us = load i64, ptr @__cc_census_us\n";
        $out .= "  %ms = sdiv i64 %us, 1000\n";
        $out .= "  %nfull = load i64, ptr @__manticore_cc_nfull\n";
        $out .= "  %marked = load i64, ptr @__manticore_cc_marked\n";
        $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.cc.hdr, i64 %runs, i64 %nfull, i64 %roots, i64 %marked, i64 %freed, i64 %total, i64 %ms)\n";
        $out .= "  call void @__cc_census_top(ptr @__cc_census_tab)\n";
        $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.cc.rhdr)\n";
        $out .= "  call void @__cc_census_top(ptr @__cc_census_rtab)\n";
        $out .= "  ret void\n}\n";
        // the 15 biggest rows of a table, largest first; `*` = a cyclic class,
        // `-` = one `cc_add_root` never buffers
        $out .= "define void @__cc_census_top(ptr %tab) {\n";
        $out .= "entry:\n";
        $out .= "  %kk = alloca i64\n  %j = alloca i64\n  %best = alloca i64\n  %bestc = alloca i64\n";
        $out .= "  store i64 0, ptr %kk\n";
        $out .= "  br label %outer\n";
        $out .= "outer:\n";
        $out .= "  %k = load i64, ptr %kk\n";
        $out .= "  %kgo = icmp slt i64 %k, 15\n";
        $out .= "  br i1 %kgo, label %pick, label %fin\n";
        $out .= "pick:\n";
        $out .= "  store i64 -1, ptr %best\n  store i64 0, ptr %bestc\n  store i64 0, ptr %j\n";
        $out .= "  br label %scan\n";
        $out .= "scan:\n";
        $out .= "  %j1 = load i64, ptr %j\n";
        $out .= "  %jgo = icmp slt i64 %j1, 4096\n";
        $out .= "  br i1 %jgo, label %scanb, label %scand\n";
        $out .= "scanb:\n";
        $out .= "  %ci = mul i64 %j1, 2\n";
        $out .= "  %cp0 = getelementptr i64, ptr %tab, i64 %ci\n";
        $out .= "  %cp = getelementptr i64, ptr %cp0, i64 1\n";
        $out .= "  %c = load i64, ptr %cp\n";
        $out .= "  %bc = load i64, ptr %bestc\n";
        $out .= "  %gt = icmp sgt i64 %c, %bc\n";
        $out .= "  br i1 %gt, label %setb, label %scann\n";
        $out .= "setb:\n";
        $out .= "  store i64 %c, ptr %bestc\n  store i64 %j1, ptr %best\n";
        $out .= "  br label %scann\n";
        $out .= "scann:\n";
        $out .= "  %j2 = add i64 %j1, 1\n";
        $out .= "  store i64 %j2, ptr %j\n";
        $out .= "  br label %scan\n";
        $out .= "scand:\n";
        $out .= "  %bcf = load i64, ptr %bestc\n";
        $out .= "  %none = icmp eq i64 %bcf, 0\n";
        $out .= "  br i1 %none, label %fin, label %emit\n";
        $out .= "emit:\n";
        $out .= "  %bi = load i64, ptr %best\n";
        $out .= "  %bki = mul i64 %bi, 2\n";
        $out .= "  %bkp = getelementptr i64, ptr %tab, i64 %bki\n";
        $out .= "  %bid = load i64, ptr %bkp\n";
        $out .= "  %bcp = getelementptr i64, ptr %bkp, i64 1\n";
        $out .= "  store i64 0, ptr %bcp\n";
        $out .= "  %nm = call ptr @__cc_census_name(i64 %bid)\n";
        $out .= "  %tr = call i1 @__manticore_cc_cyclic(i64 %bid)\n";
        $out .= "  %trc = select i1 %tr, i32 42, i32 45\n";
        $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.cc.row, i64 %bcf, i64 %bid, i32 %trc, ptr %nm)\n";
        $out .= "  %k1 = add i64 %k, 1\n";
        $out .= "  store i64 %k1, ptr %kk\n";
        $out .= "  br label %outer\n";
        $out .= "fin:\n  ret void\n}\n";
        return $out;
    }
    /**
     * What the cycle collector follows through property `$pn` of `$cls`: 'obj'
     * (a direct rc object handle), the name of the walker it calls for a
     * native buffer / closure / cell slot, or '' (not a collector edge). The
     * child walker and {@see ccCyclicClassIds} both ask here, so the analysis
     * sees exactly the edges MarkGray walks.
     */
    private function ccChildSlot(\Compile\Mir\ClassDef $cls, string $pn): string
    {
        $bw = $this->ccBufWalker($cls, $pn);
        if ($bw !== '') { return $bw; }
        $pt = $cls->propertyTypes[$pn] ?? null;
        if ($pt === null) { return ''; }
        if ($this->isClosureValueType($pt)) { return '@__cc_closure_walk'; }
        $fl = $this->discardReleaseFlavor($pt);
        if ($fl === 'cell') { return '@__cc_cellclo_walk'; }
        return $fl === 'obj' ? 'obj' : '';
    }

    /**
     * Class ids whose objects can lie on a cycle the collector can find: the
     * classes on a cycle of the class graph, whose edges are the collector's
     * own ({@see ccChildSlot}). A slot typed `X` reaches X and every class
     * below it (parent, interface, reified origin); a cell whose declared type
     * admits no object is no edge; a closure, other cell, buffer,
     * `object` slot or a name this module does not know reaches every class.
     * An object of any other class is never a cycle member — MarkGray from it
     * cannot come back to it — so `cc_add_root` need not buffer it (Bacon-Rajan's
     * green objects, php's GC_NOT_COLLECTABLE). Decided over the classes of
     * the module that emits the collector, as the walker is: a class it does
     * not list has no walker, so it is no edge to the collector either.
     *
     * @return array<int, bool>
     */
    private function ccCyclicClassIds(): array
    {
        /** @var array<string, int> */
        $tnode = [];
        /** @var array<int, int[]> */
        $adj = [[]];
        $n = 1; // node 0 = ANY
        /** @var array<string, int> */
        $cnode = [];
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $cnode[$cls->name] = $n;
            $adj[$n] = [];
            $n = $n + 1;
            $adj[0][] = $cnode[$cls->name];
        }
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $sups = $cls->interfaces;
            if ($cls->parent !== '') { $sups[] = $cls->parent; }
            if ($cls->originClass !== '') { $sups[] = $cls->originClass; }
            $self = \strtolower($cls->name);
            if (!isset($tnode[$self])) { $tnode[$self] = $n; $adj[$n] = []; $n = $n + 1; }
            $adj[$tnode[$self]][] = $cnode[$cls->name];
            foreach ($sups as $sup) {
                $k = \strtolower(\ltrim($sup, '\\'));
                if (!isset($tnode[$k])) { $tnode[$k] = $n; $adj[$n] = []; $n = $n + 1; }
                $adj[$tnode[$k]][] = $tnode[$self];
            }
        }
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $from = $cnode[$cls->name];
            foreach ($cls->propertyNames as $pn) {
                $slot = $this->ccChildSlot($cls, $pn);
                if ($slot === '') { continue; }
                // A cell the declared type keeps objects (closures too) out of walks nothing.
                if ($slot === '@__cc_cellclo_walk' && ($cls->propertyNeverObject[$pn] ?? false)) { continue; }
                $to = 0;
                if ($slot === 'obj') {
                    $pt = $cls->propertyTypes[$pn] ?? null;
                    $k = $pt === null ? '' : \strtolower(\ltrim($pt->class ?? '', '\\'));
                    if ($k === 'self' || $k === 'static') { $k = \strtolower($this->ccPropRootClass($cls, $pn)); }
                    if ($k !== '' && $k !== 'stringable' && $k !== 'traversable' && isset($tnode[$k])) {
                        $to = $tnode[$k];
                    }
                }
                $adj[$from][] = $to;
            }
        }
        // Tarjan, iterative: a C node is cyclic iff its component has > 1 node
        // (a class node has no self edge — its edges go to type nodes).
        /** @var int[] */
        $index = \array_fill(0, $n, -1);
        /** @var int[] */
        $low = \array_fill(0, $n, 0);
        /** @var bool[] */
        $onStack = \array_fill(0, $n, false);
        /** @var int[] */
        $comp = \array_fill(0, $n, -1);
        /** @var int[] */
        $compSize = [];
        /** @var int[] */
        $stack = [];
        $next = 0;
        for ($root = 0; $root < $n; $root++) {
            if ($index[$root] !== -1) { continue; }
            /** @var int[] */
            $work = [$root];
            /** @var int[] */
            $pos = [0];
            $index[$root] = $next; $low[$root] = $next; $next = $next + 1;
            $stack[] = $root; $onStack[$root] = true;
            while (\count($work) > 0) {
                $top = \count($work) - 1;
                $v = $work[$top];
                $i = $pos[$top];
                if ($i < \count($adj[$v])) {
                    $pos[$top] = $i + 1;
                    $w = $adj[$v][$i];
                    if ($index[$w] === -1) {
                        $index[$w] = $next; $low[$w] = $next; $next = $next + 1;
                        $stack[] = $w; $onStack[$w] = true;
                        $work[] = $w; $pos[] = 0;
                    } elseif ($onStack[$w] && $index[$w] < $low[$v]) {
                        $low[$v] = $index[$w];
                    }
                    continue;
                }
                \array_pop($work);
                \array_pop($pos);
                if (\count($work) > 0) {
                    $u = $work[\count($work) - 1];
                    if ($low[$v] < $low[$u]) { $low[$u] = $low[$v]; }
                }
                if ($low[$v] === $index[$v]) {
                    $c = \count($compSize);
                    $size = 0;
                    do {
                        $w = \array_pop($stack);
                        $onStack[$w] = false;
                        $comp[$w] = $c;
                        $size = $size + 1;
                    } while ($w !== $v);
                    $compSize[] = $size;
                }
            }
        }
        /** @var array<int, bool> */
        $out = [];
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            if ($compSize[$comp[$cnode[$cls->name]]] > 1) { $out[$cls->classId] = true; }
        }
        return $out;
    }
    /**
     * The topmost ancestor of `$cls` that lists property `$pn`: what a `self` /
     * `static` slot type of it may hold is that class or below. A redeclaring
     * subclass only narrows that, so the answer stays an upper bound.
     */
    private function ccPropRootClass(\Compile\Mir\ClassDef $cls, string $pn): string
    {
        $root = $cls->name;
        $c = $cls->parent;
        while ($c !== '' && isset($this->classes[$c])) {
            $cd = $this->classes[$c];
            if (\in_array($pn, $cd->propertyNames, true)) { $root = $cd->name; }
            $c = $cd->parent;
        }
        return $root;
    }
    /**
     * The cycle-collector walker of a native-buffer slot: `@__cc_hmap_walk` for
     * the table behind Manticore\Ds\Map / Set, `@__cc_nbuf_walk` for a
     * SplFixedArray / Ds\Vec CELL buffer, '' for any other property. Both take the
     * handle and the walk action (0..3 as {@see ccRuntime}'s child apply; -1
     * releases the non-object cells and frees the buffer, for a collected node
     * whose object children the walk reclaims itself).
     */
    private function ccBufWalker(\Compile\Mir\ClassDef $cls, string $pn): string
    {
        if ($pn !== '__mcbuf') { return ''; }
        if ($this->classIsA($cls->name, 'Manticore\\Ds\\Map') || $this->classIsA($cls->name, 'Manticore\\Ds\\Set')) {
            return '@__cc_hmap_walk';
        }
        if ($this->classIsA($cls->name, 'SplFixedArray') || $this->classIsA($cls->name, 'Manticore\\Ds\\Vec')
            || $this->classIsA($cls->name, 'Manticore\\Ds\\TypedArray')) { return '@__cc_nbuf_walk'; }
        return '';
    }

    /** The two walker bodies, emitted only when a class owns such a slot. */
    private function ccBufWalkers(): string
    {
        $used = false;
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            foreach ($cls->propertyNames as $pn) {
                if ($this->ccBufWalker($cls, $pn) !== '') { $used = true; }
            }
        }
        if (!$used) { return ''; }
        $this->rt->needsTagged = true;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $this->rt->needsHmap = true;
        $this->rt->needsBuf = true;
        $r = [
            '{TAGMIN}' => (string)\Compile\MemoryAbi::CELL_TAGGED_MIN,
            '{TSH}' => (string)\Compile\MemoryAbi::CELL_TAG_SHIFT,
            '{TMASK}' => (string)\Compile\MemoryAbi::CELL_TAG_MASK,
            '{TOBJ}' => (string)\Compile\MemoryAbi::CELL_TAG_OBJ,
            '{MINPTR}' => (string)\Compile\MemoryAbi::CELL_OBJ_MIN_PAYLOAD,
            '{PAY}' => (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK,
            '{MAGIC}' => (string)\Compile\MemoryAbi::RC_TAG_MAGIC,
            '{USED}' => (string)\Compile\MemoryAbi::HMAP_USED_OFFSET,
            '{FLAGS}' => (string)\Compile\MemoryAbi::HMAP_FLAGS_OFFSET,
            '{ENTRIES}' => (string)\Compile\MemoryAbi::HMAP_ENTRIES_OFFSET,
            '{FSET}' => (string)\Compile\MemoryAbi::HMAP_FLAG_SET,
            '{EKEY}' => (string)\Compile\MemoryAbi::HMAP_ENTRY_KEY,
            '{EVAL}' => (string)\Compile\MemoryAbi::HMAP_ENTRY_VAL,
            '{TOMB}' => (string)\Compile\MemoryAbi::HMAP_TOMB_HASH,
            '{CELL}' => (string)\Compile\MemoryAbi::BUF_KIND_CELL,
        ];
        $ir = '
define void @__cc_cell_step(i64 %v, i64 %a) {
entry:
  %tg = icmp ugt i64 %v, {TAGMIN}
  br i1 %tg, label %tagged, label %raw
tagged:
  %sh = lshr i64 %v, {TSH}
  %nib = and i64 %sh, {TMASK}
  %isobj = icmp eq i64 %nib, {TOBJ}
  br i1 %isobj, label %obj, label %raw
obj:
  %neg = icmp slt i64 %a, 0
  br i1 %neg, label %done, label %chk
chk:
  %pl = and i64 %v, {PAY}
  %big = icmp ugt i64 %pl, {MINPTR}
  br i1 %big, label %mg, label %done
mg:
  %op = inttoptr i64 %pl to ptr
  %hp = getelementptr inbounds i8, ptr %op, i64 -8
  %hv = load i64, ptr %hp
  %ok = icmp eq i64 %hv, {MAGIC}
  br i1 %ok, label %go, label %done
go:
  call void @__manticore_cc_child_apply(ptr %op, i64 %a)
  br label %done
raw:
  %rn = icmp slt i64 %a, 0
  br i1 %rn, label %rel, label %done
rel:
  call void @__mir_cell_drop(i64 %v)
  br label %done
done:
  ret void
}

define void @__cc_hmap_walk(i64 %h, i64 %a) {
entry:
  %z = icmp eq i64 %h, 0
  br i1 %z, label %end, label %go
go:
  %used = call i64 @__mir_hmap_hld(i64 %h, i64 {USED})
  %fl = call i64 @__mir_hmap_hld(i64 %h, i64 {FLAGS})
  %set = and i64 %fl, {FSET}
  %isn = icmp ne i64 %set, 0
  %st = call i64 @__mir_hmap_stride(i64 %h)
  %ew = call i64 @__mir_hmap_hld(i64 %h, i64 {ENTRIES})
  %ents = inttoptr i64 %ew to ptr
  br label %loop
loop:
  %i = phi i64 [ 0, %go ], [ %i2, %next ]
  %c = icmp slt i64 %i, %used
  br i1 %c, label %body, label %fin
body:
  %o = mul i64 %i, %st
  %e = getelementptr inbounds i8, ptr %ents, i64 %o
  %eh = load i64, ptr %e
  %t = icmp eq i64 %eh, {TOMB}
  br i1 %t, label %next, label %live
live:
  %kp = getelementptr inbounds i8, ptr %e, i64 {EKEY}
  %k = load i64, ptr %kp
  call void @__cc_cell_step(i64 %k, i64 %a)
  br i1 %isn, label %next, label %val
val:
  %vp = getelementptr inbounds i8, ptr %e, i64 {EVAL}
  %v = load i64, ptr %vp
  call void @__cc_cell_step(i64 %v, i64 %a)
  br label %next
next:
  %i2 = add i64 %i, 1
  br label %loop
fin:
  %neg = icmp slt i64 %a, 0
  br i1 %neg, label %fr, label %end
fr:
  call void @__mir_hmap_freebuf(i64 %h)
  br label %end
end:
  ret void
}

define void @__cc_nbuf_walk(i64 %h, i64 %a) {
entry:
  %z = icmp eq i64 %h, 0
  br i1 %z, label %end, label %go
go:
  %p = inttoptr i64 %h to ptr
  %k = call i64 @__mir_nbuf_kindof(i64 %h)
  %isc = icmp eq i64 %k, {CELL}
  br i1 %isc, label %cell, label %fin
cell:
  %len = load i64, ptr %p
  %d = call ptr @__mir_nbuf_data(i64 %h)
  br label %loop
loop:
  %i = phi i64 [ 0, %cell ], [ %i2, %body ]
  %c = icmp slt i64 %i, %len
  br i1 %c, label %body, label %fin
body:
  %sp = getelementptr inbounds i64, ptr %d, i64 %i
  %v = load i64, ptr %sp
  call void @__cc_cell_step(i64 %v, i64 %a)
  %i2 = add i64 %i, 1
  br label %loop
fin:
  %neg = icmp slt i64 %a, 0
  br i1 %neg, label %fr, label %end
fr:
  call void @free(ptr %p)
  br label %end
end:
  ret void
}
';
        return \strtr($ir, $r);
    }

    /**
     * A Closure-typed property is a TRANSPARENT edge of the object holding it:
     * `Request -> Closure -> Request` is a cycle the object-only walk could not
     * see. When the env's only reference is that property (rc == 1) its
     * captured objects are the holder's children, walked through the env's own
     * drop fn ({@see EmitLlvmCalls::closureRcFn} modes 0..3). An env shared with
     * anyone else is left alone — its count is not the holder's to subtract.
     * `__cc_closure_free` is the white-node release: the env's non-object
     * captures go back, the captured objects were reclaimed by the walk, and
     * the env itself is freed; a shared env takes the ordinary release.
     */
    private function ccClosureIr(): string
    {
        $magic = (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC;
        $mask = (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK;
        $mOff = (string)\Compile\MemoryAbi::STRING_HASH_OFFSET;
        $dOff = (string)\Compile\MemoryAbi::CLOSURE_DROP_OFFSET;
        $hdr = (string)\Compile\MemoryAbi::STRING_HEADER_SIZE;
        $sole = "  %pi = ptrtoint ptr %p to i64\n"
            . "  %lo = icmp ult i64 %v, 65536\n"
            . '  %hi = icmp ugt i64 %v, ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . "  %bad = or i1 %lo, %hi\n"
            . "  br i1 %bad, label %none, label %hdr\n"
            . "hdr:\n"
            . '  %mp = getelementptr inbounds i8, ptr %p, i64 ' . $mOff . "\n"
            . "  %m = load i64, ptr %mp\n"
            . '  %mm = and i64 %m, ' . $mask . "\n"
            . '  %ism = icmp eq i64 %mm, ' . $magic . "\n"
            . "  br i1 %ism, label %rcb, label %none\n"
            . "rcb:\n"
            . "  %rp = getelementptr inbounds i8, ptr %p, i64 -8\n"
            . "  %c = load i64, ptr %rp\n"
            . "  %one = icmp eq i64 %c, 1\n"
            . "  br i1 %one, label %solec, label %none\n";
        $out = "define void @__cc_closure_walk(i64 %v, i64 %a) {\nentry:\n"
            . "  %p = inttoptr i64 %v to ptr\n" . $sole
            . "solec:\n"
            . '  %dp = getelementptr inbounds i8, ptr %p, i64 ' . $dOff . "\n"
            . "  %dv = load i64, ptr %dp\n"
            . "  %hasd = icmp ne i64 %dv, 0\n"
            . "  br i1 %hasd, label %dropit, label %none\n"
            . "dropit:\n"
            . "  %df = inttoptr i64 %dv to ptr\n"
            . "  call void %df(ptr %p, i64 %a)\n"
            . "  br label %none\n"
            . "none:\n  ret void\n}\n";
        $out .= "define void @__cc_closure_free(i64 %v) {\nentry:\n"
            . "  %p = inttoptr i64 %v to ptr\n"
            . "  %nul = icmp eq i64 %v, 0\n"
            . "  br i1 %nul, label %done, label %chk\n"
            . "chk:\n"
            . str_replace('label %none', 'label %shared', $sole)
            . "solec:\n"
            . '  %dp = getelementptr inbounds i8, ptr %p, i64 ' . $dOff . "\n"
            . "  %dv = load i64, ptr %dp\n"
            . "  %hasd = icmp ne i64 %dv, 0\n"
            . "  br i1 %hasd, label %dropit, label %dofree\n"
            . "dropit:\n"
            . "  %df = inttoptr i64 %dv to ptr\n"
            . "  call void %df(ptr %p, i64 -1)\n"
            . "  br label %dofree\n"
            . "dofree:\n"
            . $this->closureUnrootIr('%m', '%p', 'u')
            . "  call void @__mir_closure_handle_free(ptr %p)\n"
            . "  store i64 0, ptr %mp\n"
            . '  %base = getelementptr inbounds i8, ptr %p, i64 -' . $hdr . "\n"
            . "  call void @free(ptr %base)\n"
            . "  br label %done\n"
            . "shared:\n"
            . "  call void @__mir_closure_release(ptr %p)\n"
            . "  br label %done\n"
            . "done:\n  ret void\n}\n";
        // A `Closure|X|null` slot is a CELL holding the env as an object-tagged
        // word; the env is told apart from an object by its header magic. An
        // object has an allocator magic at -8 and nothing owned below it, so -32
        // is read only when -8 carries none (#413: an object first in its malloc
        // region put -32 on an unmapped page).
        // A cell slot is an ordinary edge too: an OBJECT in it (allocator magic at
        // -8) is the holder's child exactly as an obj-typed slot's is. Walking only
        // a closure there left every cycle through an untyped property
        // (`$route->req = $req; $req->route = $route`) uncollected — all of
        // Laravel's per-request object graph. The release half drops what is
        // neither an object (the walk accounted for it) nor a closure: a string or
        // array a collected node held.
        $cellEnv = "  %tg = icmp ugt i64 %v, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
            . '  %sh = lshr i64 %v, ' . (string)\Compile\MemoryAbi::CELL_TAG_SHIFT . "\n"
            . '  %nib = and i64 %sh, ' . (string)\Compile\MemoryAbi::CELL_TAG_MASK . "\n"
            . '  %isobj = icmp eq i64 %nib, ' . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n"
            . "  %okt = and i1 %tg, %isobj\n"
            . '  %pl = and i64 %v, ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . '  %big = icmp ugt i64 %pl, ' . (string)\Compile\MemoryAbi::CELL_OBJ_MIN_PAYLOAD . "\n"
            . "  %okp = and i1 %okt, %big\n"
            . "  br i1 %okp, label %hdr, label %other\n"
            . "hdr:\n"
            . "  %p = inttoptr i64 %pl to ptr\n"
            . "  %t8p = getelementptr inbounds i8, ptr %p, i64 -8\n"
            . "  %t8 = load i64, ptr %t8p\n"
            . "  %t8h = lshr i64 %t8, 48\n"
            . '  %t8m = icmp eq i64 %t8h, ' . (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48) . "\n"
            . "  br i1 %t8m, label %objc, label %env\n"
            . "env:\n"
            . '  %mp = getelementptr inbounds i8, ptr %p, i64 ' . $mOff . "\n"
            . "  %m = load i64, ptr %mp\n"
            . '  %mm = and i64 %m, ' . $mask . "\n"
            . '  %ism = icmp eq i64 %mm, ' . $magic . "\n"
            . "  br i1 %ism, label %clo, label %done\n"
            . "clo:\n";
        $rcMagic = (string)\Compile\MemoryAbi::RC_TAG_MAGIC;
        $out .= "define void @__cc_cellclo_walk(i64 %v, i64 %a) {\nentry:\n" . $cellEnv
            . "  call void @__cc_closure_walk(i64 %pl, i64 %a)\n  br label %done\n"
            . "objc:\n"
            . '  %isrc = icmp eq i64 %t8, ' . $rcMagic . "\n"
            . "  br i1 %isrc, label %child, label %done\n"
            . "child:\n"
            . "  call void @__manticore_cc_child_apply(ptr %p, i64 %a)\n  br label %done\n"
            . "other:\n  br label %done\n"
            . "done:\n  ret void\n}\n";
        $out .= "define void @__cc_cellclo_free(i64 %v) {\nentry:\n" . $cellEnv
            . "  call void @__cc_closure_free(i64 %pl)\n  br label %done\n"
            . "objc:\n  br label %done\n"
            . "other:\n  call void @__mir_cell_drop(i64 %v)\n  br label %done\n"
            . "done:\n  ret void\n}\n";
        return $out;
    }

    /**
     * Cycles through REFERENCES: `$f = function () use (&$f) {}` is
     * `env -> box -> env`, and `use (&$list)` with `$list[] = $f` is
     * `env -> box -> array -> env`. Neither holds an object, so the object
     * collector never sees them. An env that captures a followable reference box
     * ({@see MemoryAbi::CLOSURE_REFCAP_BIT}) joins the closure root buffer at
     * birth and leaves it at its free; this pass runs trial deletion over the
     * graph those roots reach.
     *
     * An env or a box whose count is 0 is being released right now: its captures
     * or its value are going back and a destructor among them started this pass.
     * It is no node and no edge leaves it; the release under way frees it.
     *
     * Nodes are closure envs and reference boxes. An array is a transparent edge
     * while its count is 1 (it is part of its sole holder), exactly as an env is
     * to the object walk; objects are left to the object collector. The trial
     * counts live in a side table, not in the headers (an env's count is a plain
     * word every closure helper reads): each node records the edges the walk
     * found into it, a node whose count exceeds them has a holder outside the
     * graph, and everything reachable from such a node is live. The rest is
     * garbage, reclaimed CPython's way — each garbage node is held once more,
     * every garbage box gives up its value (every such cycle runs through a box:
     * a value capture cannot reach a closure made after it), and the extra counts
     * are dropped, so plain reference counting frees the lot in a safe order.
     *
     * A live root stays buffered: it can become garbage through the box alone,
     * without a decrement on itself. The automatic trigger re-arms at twice the
     * survivors, so a program holding many such closures is not re-walked at
     * every allocation.
     */
    private function ccClosureCycleIr(): string
    {
        $this->libcExtra['memset'] = 'declare ptr @memset(ptr, i32, i64)';
        $this->libcExtra['calloc'] = 'declare ptr @calloc(i64, i64)';
        $r = [
            '{MOFF}' => (string)\Compile\MemoryAbi::STRING_HASH_OFFSET,
            '{DOFF}' => (string)\Compile\MemoryAbi::CLOSURE_DROP_OFFSET,
            '{MASK}' => (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK,
            '{MAGIC}' => (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC,
            '{SLOTM}' => (string)\Compile\MemoryAbi::CLOSURE_SLOT_MASK,
            '{SLOTC}' => (string)~\Compile\MemoryAbi::CLOSURE_SLOT_MASK,
            '{SHIFT}' => (string)\Compile\MemoryAbi::CLOSURE_SLOT_SHIFT,
            '{SMAX}' => (string)\Compile\MemoryAbi::CLOSURE_SLOT_MAX,
            '{THR}' => (string)\Compile\Debug::$autoGcThreshold,
            '{PAY}' => (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK,
            '{TAGMIN}' => (string)\Compile\MemoryAbi::CELL_TAGGED_MIN,
            '{TSH}' => (string)\Compile\MemoryAbi::CELL_TAG_SHIFT,
            '{TMASK}' => (string)\Compile\MemoryAbi::CELL_TAG_MASK,
            '{TREF}' => (string)\Compile\MemoryAbi::CELL_TAG_REF,
            '{TOBJ}' => (string)\Compile\MemoryAbi::CELL_TAG_OBJ,
            '{TARR}' => (string)\Compile\MemoryAbi::CELL_TAG_ARRAY,
            '{CNULL}' => (string)\Compile\MemoryAbi::CELL_NULL,
            '{RMAGIC}' => (string)\Compile\MemoryAbi::REF_TAG_MAGIC,
            '{RMOFF}' => (string)\Compile\MemoryAbi::REF_MAGIC_OFFSET,
            '{RRC}' => (string)\Compile\MemoryAbi::REF_RC_OFFSET,
            '{AMAGIC}' => (string)\Compile\MemoryAbi::ARRAY_TAG_MAGIC,
            '{HI16}' => (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48),
            '{ARC}' => (string)\Compile\MemoryAbi::ARRAY_RC_OFFSET,
            '{AFL}' => (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET,
            '{AHDR}' => (string)\Compile\MemoryAbi::ARRAY_HEADER_SIZE,
            '{AES}' => (string)\Compile\MemoryAbi::ARRAY_ENTRY_SIZE,
            '{AEK}' => (string)\Compile\MemoryAbi::ARRAY_ENTRY_KIND_OFFSET,
            '{AEV}' => (string)\Compile\MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET,
            '{ADEL}' => (string)\Compile\MemoryAbi::ARRAY_KIND_DELETED,
            '{AHASH}' => (string)\Compile\MemoryAbi::ARRAY_FLAG_HASHED,
            '{HMASK}' => (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK,
            '{HCELL}' => (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL,
            '{HOBJ}' => (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_OBJ,
            '{HARR}' => (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR,
            '{RMASK}' => (string)\Compile\MemoryAbi::ARRAY_REPR_MASK,
            '{RCELL}' => (string)\Compile\MemoryAbi::ARRAY_REPR_CELL,
            '{ROBJ}' => (string)\Compile\MemoryAbi::ARRAY_REPR_OBJ,
            '{RARR}' => (string)\Compile\MemoryAbi::ARRAY_REPR_ARR,
            '{RCLO}' => (string)\Compile\MemoryAbi::ARRAY_REPR_CLO,
        ];
        $ir = '
@__manticore_cc_croots = linkonce_odr global ptr null
@__manticore_cc_ccount = linkonce_odr global i64 0
@__manticore_cc_ccap = linkonce_odr global i64 0
@__cc_cg_busy = linkonce_odr global i64 0
@__cc_cg_thr = linkonce_odr global i64 {THR}
@__cc_cg_nodes = linkonce_odr global ptr null
@__cc_cg_n = linkonce_odr global i64 0
@__cc_cg_ncap = linkonce_odr global i64 0
@__cc_cg_hash = linkonce_odr global ptr null
@__cc_cg_hcap = linkonce_odr global i64 0

define void @__manticore_cc_closure_root(ptr %p) {
entry:
  %mp = getelementptr inbounds i8, ptr %p, i64 {MOFF}
  %m = load i64, ptr %mp
  %sl = and i64 %m, {SLOTM}
  %has = icmp ne i64 %sl, 0
  br i1 %has, label %done, label %chk
chk:
  %cnt = load i64, ptr @__manticore_cc_ccount
  %full = icmp sge i64 %cnt, {SMAX}
  br i1 %full, label %done, label %capchk
capchk:
  %cap = load i64, ptr @__manticore_cc_ccap
  %need = icmp sge i64 %cnt, %cap
  br i1 %need, label %grow, label %store
grow:
  %dbl = mul i64 %cap, 2
  %small = icmp slt i64 %dbl, 16
  %ncap = select i1 %small, i64 16, i64 %dbl
  %bytes = mul i64 %ncap, 8
  %old = load ptr, ptr @__manticore_cc_croots
  %nb = call ptr @realloc(ptr %old, i64 %bytes)
  store ptr %nb, ptr @__manticore_cc_croots
  store i64 %ncap, ptr @__manticore_cc_ccap
  br label %store
store:
  %buf = load ptr, ptr @__manticore_cc_croots
  %sp = getelementptr ptr, ptr %buf, i64 %cnt
  store ptr %p, ptr %sp
  %s1 = add i64 %cnt, 1
  %ss = shl i64 %s1, {SHIFT}
  %nm = or i64 %m, %ss
  store i64 %nm, ptr %mp
  store i64 %s1, ptr @__manticore_cc_ccount
  br label %done
done:
  ret void
}

define void @__manticore_cc_closure_unroot(ptr %p) {
entry:
  %mp = getelementptr inbounds i8, ptr %p, i64 {MOFF}
  %m = load i64, ptr %mp
  %sl = and i64 %m, {SLOTM}
  %s = lshr i64 %sl, {SHIFT}
  %clr = and i64 %m, {SLOTC}
  %z = icmp eq i64 %s, 0
  br i1 %z, label %fin, label %rng
rng:
  %i = sub i64 %s, 1
  %cnt = load i64, ptr @__manticore_cc_ccount
  %inr = icmp ult i64 %i, %cnt
  br i1 %inr, label %chk, label %fin
chk:
  %buf = load ptr, ptr @__manticore_cc_croots
  %sp = getelementptr ptr, ptr %buf, i64 %i
  %sv = load ptr, ptr %sp
  %mine = icmp eq ptr %sv, %p
  br i1 %mine, label %swap, label %fin
swap:
  %last = sub i64 %cnt, 1
  %lp = getelementptr ptr, ptr %buf, i64 %last
  %lv = load ptr, ptr %lp
  store ptr %lv, ptr %sp
  %lmp = getelementptr inbounds i8, ptr %lv, i64 {MOFF}
  %lm = load i64, ptr %lmp
  %lc = and i64 %lm, {SLOTC}
  %lss = shl i64 %s, {SHIFT}
  %ln = or i64 %lc, %lss
  store i64 %ln, ptr %lmp
  store i64 %last, ptr @__manticore_cc_ccount
  br label %fin
fin:
  store i64 %clr, ptr %mp
  ret void
}
';
        $ir .= '
define i64 @__cc_cg_hashw(i64 %a) {
entry:
  %x = lshr i64 %a, 4
  %y = mul i64 %x, -7046029254386353131
  %s = lshr i64 %y, 29
  %h = xor i64 %y, %s
  ret i64 %h
}

define void @__cc_cg_hput(i64 %a, i64 %e) {
entry:
  %hc = load i64, ptr @__cc_cg_hcap
  %mask = sub i64 %hc, 1
  %hw = call i64 @__cc_cg_hashw(i64 %a)
  %h0 = and i64 %hw, %mask
  %hb = load ptr, ptr @__cc_cg_hash
  br label %loop
loop:
  %h = phi i64 [ %h0, %entry ], [ %h2, %next ]
  %sp = getelementptr i64, ptr %hb, i64 %h
  %v = load i64, ptr %sp
  %emp = icmp eq i64 %v, 0
  br i1 %emp, label %put, label %next
next:
  %h1 = add i64 %h, 1
  %h2 = and i64 %h1, %mask
  br label %loop
put:
  store i64 %e, ptr %sp
  ret void
}

define void @__cc_cg_rehash() {
entry:
  %hc = load i64, ptr @__cc_cg_hcap
  %dbl = mul i64 %hc, 2
  %small = icmp slt i64 %dbl, 128
  %nh = select i1 %small, i64 128, i64 %dbl
  %old = load ptr, ptr @__cc_cg_hash
  call void @free(ptr %old)
  %nb = call ptr @calloc(i64 %nh, i64 8)
  store ptr %nb, ptr @__cc_cg_hash
  store i64 %nh, ptr @__cc_cg_hcap
  %n = load i64, ptr @__cc_cg_n
  %nodes = load ptr, ptr @__cc_cg_nodes
  br label %loop
loop:
  %i = phi i64 [ 0, %entry ], [ %i1, %body ]
  %go = icmp slt i64 %i, %n
  br i1 %go, label %body, label %done
body:
  %off = mul i64 %i, 32
  %rp = getelementptr i8, ptr %nodes, i64 %off
  %a = load i64, ptr %rp
  %i1 = add i64 %i, 1
  call void @__cc_cg_hput(i64 %a, i64 %i1)
  br label %loop
done:
  ret void
}

define i64 @__cc_cg_find(i64 %a) {
entry:
  %hc = load i64, ptr @__cc_cg_hcap
  %none0 = icmp eq i64 %hc, 0
  br i1 %none0, label %none, label %go
go:
  %mask = sub i64 %hc, 1
  %hw = call i64 @__cc_cg_hashw(i64 %a)
  %h0 = and i64 %hw, %mask
  %hb = load ptr, ptr @__cc_cg_hash
  %nodes = load ptr, ptr @__cc_cg_nodes
  br label %loop
loop:
  %h = phi i64 [ %h0, %go ], [ %h2, %next ]
  %sp = getelementptr i64, ptr %hb, i64 %h
  %e = load i64, ptr %sp
  %emp = icmp eq i64 %e, 0
  br i1 %emp, label %none, label %cmp
cmp:
  %ri = sub i64 %e, 1
  %off = mul i64 %ri, 32
  %rp = getelementptr i8, ptr %nodes, i64 %off
  %ra = load i64, ptr %rp
  %eq = icmp eq i64 %ra, %a
  br i1 %eq, label %found, label %next
found:
  ret i64 %e
next:
  %h1 = add i64 %h, 1
  %h2 = and i64 %h1, %mask
  br label %loop
none:
  ret i64 0
}

; a new node record [addr, kind, in, live]; answers its index
define i64 @__cc_cg_add(i64 %a, i64 %k) {
entry:
  %n = load i64, ptr @__cc_cg_n
  %nc = load i64, ptr @__cc_cg_ncap
  %full = icmp sge i64 %n, %nc
  br i1 %full, label %grow, label %put
grow:
  %dbl = mul i64 %nc, 2
  %small = icmp slt i64 %dbl, 64
  %ncap = select i1 %small, i64 64, i64 %dbl
  %bytes = mul i64 %ncap, 32
  %old = load ptr, ptr @__cc_cg_nodes
  %nb = call ptr @realloc(ptr %old, i64 %bytes)
  store ptr %nb, ptr @__cc_cg_nodes
  store i64 %ncap, ptr @__cc_cg_ncap
  br label %put
put:
  %nodes = load ptr, ptr @__cc_cg_nodes
  %off = mul i64 %n, 32
  %rp = getelementptr i8, ptr %nodes, i64 %off
  store i64 %a, ptr %rp
  %kp = getelementptr i8, ptr %rp, i64 8
  store i64 %k, ptr %kp
  %ip = getelementptr i8, ptr %rp, i64 16
  store i64 0, ptr %ip
  %lp = getelementptr i8, ptr %rp, i64 24
  store i64 0, ptr %lp
  %n1 = add i64 %n, 1
  store i64 %n1, ptr @__cc_cg_n
  %hc = load i64, ptr @__cc_cg_hcap
  %n2 = mul i64 %n1, 2
  %big = icmp sgt i64 %n2, %hc
  br i1 %big, label %rehash, label %ins
rehash:
  call void @__cc_cg_rehash()
  br label %done
ins:
  call void @__cc_cg_hput(i64 %a, i64 %n1)
  br label %done
done:
  ret i64 %n
}

; mode 5: count an edge into node %a (kind %k: 0 env, 2/3/4 box holding a
; closure / array / cell), walking it the first time; mode 6: mark it live.
define void @__cc_cg_node(i64 %a, i64 %k, i64 %mode) {
entry:
  %e = call i64 @__cc_cg_find(i64 %a)
  %isc = icmp eq i64 %mode, 5
  br i1 %isc, label %count, label %live
count:
  %new = icmp eq i64 %e, 0
  br i1 %new, label %add, label %inc
inc:
  %nodes = load ptr, ptr @__cc_cg_nodes
  %ri = sub i64 %e, 1
  %off = mul i64 %ri, 32
  %o16 = add i64 %off, 16
  %ip = getelementptr i8, ptr %nodes, i64 %o16
  %iv = load i64, ptr %ip
  %iv1 = add i64 %iv, 1
  store i64 %iv1, ptr %ip
  ret void
add:
  %idx = call i64 @__cc_cg_add(i64 %a, i64 %k)
  %nodes2 = load ptr, ptr @__cc_cg_nodes
  %aoff = mul i64 %idx, 32
  %ao16 = add i64 %aoff, 16
  %aip = getelementptr i8, ptr %nodes2, i64 %ao16
  store i64 1, ptr %aip
  call void @__cc_cg_kids(i64 %a, i64 %k, i64 5)
  ret void
live:
  %miss = icmp eq i64 %e, 0
  br i1 %miss, label %done, label %lchk
lchk:
  %lnodes = load ptr, ptr @__cc_cg_nodes
  %lri = sub i64 %e, 1
  %loff = mul i64 %lri, 32
  %lo24 = add i64 %loff, 24
  %lp = getelementptr i8, ptr %lnodes, i64 %lo24
  %lv = load i64, ptr %lp
  %seen = icmp ne i64 %lv, 0
  br i1 %seen, label %done, label %mark
mark:
  store i64 1, ptr %lp
  call void @__cc_cg_kids(i64 %a, i64 %k, i64 6)
  br label %done
done:
  ret void
}

define void @__cc_cg_root(i64 %a) {
entry:
  %e = call i64 @__cc_cg_find(i64 %a)
  %have = icmp ne i64 %e, 0
  br i1 %have, label %done, label %add
add:
  %idx = call i64 @__cc_cg_add(i64 %a, i64 0)
  call void @__cc_cg_kids(i64 %a, i64 0, i64 5)
  br label %done
done:
  ret void
}

; the edges out of a node: an env through its drop fn, a box through its value
define void @__cc_cg_kids(i64 %a, i64 %k, i64 %mode) {
entry:
  %p = inttoptr i64 %a to ptr
  %isenv = icmp eq i64 %k, 0
  br i1 %isenv, label %env, label %box
env:
  %dp = getelementptr inbounds i8, ptr %p, i64 {DOFF}
  %dv = load i64, ptr %dp
  %dz = icmp eq i64 %dv, 0
  br i1 %dz, label %done, label %call
call:
  %df = inttoptr i64 %dv to ptr
  call void %df(ptr %p, i64 %mode)
  br label %done
box:
  %v = load i64, ptr %p
  %iscell = icmp eq i64 %k, 4
  br i1 %iscell, label %cell, label %ptr
cell:
  call void @__cc_cg_cell(i64 %v, i64 %mode)
  br label %done
ptr:
  call void @__cc_cg_ptr(i64 %v, i64 %mode)
  br label %done
done:
  ret void
}

; a by-ref capture: a node when the address is a box
define void @__cc_cg_box(i64 %v, i64 %k, i64 %mode) {
entry:
  %lo = icmp ult i64 %v, 65536
  br i1 %lo, label %done, label %chk
chk:
  %p = inttoptr i64 %v to ptr
  %mp = getelementptr inbounds i8, ptr %p, i64 {RMOFF}
  %m = load i64, ptr %mp
  %okm = icmp eq i64 %m, {RMAGIC}
  %rcp = getelementptr inbounds i8, ptr %p, i64 {RRC}
  %rc = load i64, ptr %rcp
  %alive = icmp sgt i64 %rc, 0
  %ok = and i1 %okm, %alive
  br i1 %ok, label %go, label %done
go:
  call void @__cc_cg_node(i64 %v, i64 %k, i64 %mode)
  br label %done
done:
  ret void
}

; a raw pointer word that may be an env (a node), an array (walked while its
; count is 1) or anything else (left alone)
define void @__cc_cg_ptr(i64 %v, i64 %mode) {
entry:
  %lo = icmp ult i64 %v, 65536
  %hi = icmp ugt i64 %v, {PAY}
  %bad = or i1 %lo, %hi
  br i1 %bad, label %done, label %hdr
hdr:
  %p = inttoptr i64 %v to ptr
  %t8p = getelementptr inbounds i8, ptr %p, i64 -8
  %t8 = load i64, ptr %t8p
  %isarr = icmp eq i64 %t8, {AMAGIC}
  br i1 %isarr, label %arr, label %other
arr:
  call void @__cc_cg_arr(ptr %p, i64 %mode)
  br label %done
other:
  %t8h = lshr i64 %t8, 48
  %tagged = icmp eq i64 %t8h, {HI16}
  br i1 %tagged, label %done, label %env
env:
  %mp = getelementptr inbounds i8, ptr %p, i64 {MOFF}
  %m = load i64, ptr %mp
  %mm = and i64 %m, {MASK}
  %ism = icmp eq i64 %mm, {MAGIC}
  br i1 %ism, label %envc, label %done
envc:
  %imm = icmp sle i64 %t8, 0
  br i1 %imm, label %done, label %drop
drop:
  %dp = getelementptr inbounds i8, ptr %p, i64 {DOFF}
  %dv = load i64, ptr %dp
  %dz = icmp eq i64 %dv, 0
  br i1 %dz, label %done, label %go
go:
  call void @__cc_cg_node(i64 %v, i64 0, i64 %mode)
  br label %done
done:
  ret void
}

define void @__cc_cg_cell(i64 %v, i64 %mode) {
entry:
  %tg = icmp ugt i64 %v, {TAGMIN}
  br i1 %tg, label %tagged, label %done
tagged:
  %sh = lshr i64 %v, {TSH}
  %nib = and i64 %sh, {TMASK}
  %pl = and i64 %v, {PAY}
  switch i64 %nib, label %done [ i64 {TREF}, label %ref i64 {TOBJ}, label %ptr i64 {TARR}, label %ptr ]
ref:
  call void @__cc_cg_box(i64 %pl, i64 4, i64 %mode)
  br label %done
ptr:
  call void @__cc_cg_ptr(i64 %pl, i64 %mode)
  br label %done
done:
  ret void
}

; the elements of an array its holder owns alone, read the way its release
; drops them: the hint first, the repr when there is none
define void @__cc_cg_arr(ptr %a, i64 %mode) {
entry:
  %rcp = getelementptr inbounds i8, ptr %a, i64 {ARC}
  %rc = load i64, ptr %rcp
  %one = icmp eq i64 %rc, 1
  br i1 %one, label %go, label %done
go:
  %len = load i64, ptr %a
  %flp = getelementptr inbounds i8, ptr %a, i64 {AFL}
  %flags = load i64, ptr %flp
  %hint = and i64 %flags, {HMASK}
  %repr = and i64 %flags, {RMASK}
  %hz = icmp eq i64 %hint, 0
  br i1 %hz, label %byrepr, label %byhint
byhint:
  %hc = icmp eq i64 %hint, {HCELL}
  %ho = icmp eq i64 %hint, {HOBJ}
  %ha = icmp eq i64 %hint, {HARR}
  %hp = or i1 %ho, %ha
  %hk0 = select i1 %hp, i64 1, i64 0
  %hk = select i1 %hc, i64 2, i64 %hk0
  br label %pick
byrepr:
  %rc2 = icmp eq i64 %repr, {RCELL}
  %ro = icmp eq i64 %repr, {ROBJ}
  %ra = icmp eq i64 %repr, {RARR}
  %rl = icmp eq i64 %repr, {RCLO}
  %rp1 = or i1 %ro, %ra
  %rp = or i1 %rp1, %rl
  %rk0 = select i1 %rp, i64 1, i64 0
  %rk = select i1 %rc2, i64 2, i64 %rk0
  br label %pick
pick:
  %ek = phi i64 [ %hk, %byhint ], [ %rk, %byrepr ]
  %ez = icmp eq i64 %ek, 0
  br i1 %ez, label %done, label %walk
walk:
  %hb = and i64 %flags, {AHASH}
  %ish = icmp ne i64 %hb, 0
  br i1 %ish, label %hloop, label %ploop
ploop:
  %pi = phi i64 [ 0, %walk ], [ %pi1, %pbody ]
  %pc = icmp slt i64 %pi, %len
  br i1 %pc, label %pbody, label %done
pbody:
  %po0 = mul i64 %pi, 8
  %po = add i64 %po0, {AHDR}
  %pp = getelementptr inbounds i8, ptr %a, i64 %po
  %pv = load i64, ptr %pp
  call void @__cc_cg_elem(i64 %pv, i64 %ek, i64 %mode)
  %pi1 = add i64 %pi, 1
  br label %ploop
hloop:
  %hi = phi i64 [ 0, %walk ], [ %hi1, %hnext ]
  %hcnd = icmp slt i64 %hi, %len
  br i1 %hcnd, label %hbody, label %done
hbody:
  %ho0 = mul i64 %hi, {AES}
  %hoff = add i64 %ho0, {AHDR}
  %hep = getelementptr inbounds i8, ptr %a, i64 %hoff
  %hkp = getelementptr inbounds i8, ptr %hep, i64 {AEK}
  %hkind = load i64, ptr %hkp
  %hdel = icmp eq i64 %hkind, {ADEL}
  br i1 %hdel, label %hnext, label %hval
hval:
  %hvp = getelementptr inbounds i8, ptr %hep, i64 {AEV}
  %hv = load i64, ptr %hvp
  call void @__cc_cg_elem(i64 %hv, i64 %ek, i64 %mode)
  br label %hnext
hnext:
  %hi1 = add i64 %hi, 1
  br label %hloop
done:
  ret void
}

define void @__cc_cg_elem(i64 %v, i64 %ek, i64 %mode) {
entry:
  %isc = icmp eq i64 %ek, 2
  br i1 %isc, label %cell, label %ptr
cell:
  call void @__cc_cg_cell(i64 %v, i64 %mode)
  ret void
ptr:
  call void @__cc_cg_ptr(i64 %v, i64 %mode)
  ret void
}

; a node record field: 0 addr, 8 kind, 16 in, 24 live
define i64 @__cc_cg_rec(i64 %j, i64 %f) {
entry:
  %nodes = load ptr, ptr @__cc_cg_nodes
  %off = mul i64 %j, 32
  %o = add i64 %off, %f
  %p = getelementptr i8, ptr %nodes, i64 %o
  %v = load i64, ptr %p
  ret i64 %v
}

; the count of node %j (an env at -8, a box at +8)
define ptr @__cc_cg_rcp(i64 %j) {
entry:
  %a = call i64 @__cc_cg_rec(i64 %j, i64 0)
  %k = call i64 @__cc_cg_rec(i64 %j, i64 8)
  %p = inttoptr i64 %a to ptr
  %isenv = icmp eq i64 %k, 0
  %off = select i1 %isenv, i64 -8, i64 {RRC}
  %rp = getelementptr inbounds i8, ptr %p, i64 %off
  ret ptr %rp
}

define i64 @__cc_cg_collect() {
entry:
  %busy = load i64, ptr @__cc_cg_busy
  %cnt = load i64, ptr @__manticore_cc_ccount
  %b1 = icmp ne i64 %busy, 0
  %b2 = icmp eq i64 %cnt, 0
  %idle = or i1 %b1, %b2
  br i1 %idle, label %none, label %start
none:
  ret i64 0
start:
  store i64 1, ptr @__cc_cg_busy
  store i64 0, ptr @__cc_cg_n
  %hb = load ptr, ptr @__cc_cg_hash
  %hz = icmp eq ptr %hb, null
  br i1 %hz, label %roots, label %clr
clr:
  %hc = load i64, ptr @__cc_cg_hcap
  %hbytes = mul i64 %hc, 8
  call ptr @memset(ptr %hb, i32 0, i64 %hbytes)
  br label %roots
roots:
  %ri = phi i64 [ 0, %start ], [ 0, %clr ], [ %ri1, %rnext ]
  %rgo = icmp slt i64 %ri, %cnt
  br i1 %rgo, label %rbody, label %lv
rbody:
  %buf = load ptr, ptr @__manticore_cc_croots
  %rsp = getelementptr ptr, ptr %buf, i64 %ri
  %r = load ptr, ptr %rsp
  %rmp = getelementptr inbounds i8, ptr %r, i64 {MOFF}
  %rm = load i64, ptr %rmp
  %rmm = and i64 %rm, {MASK}
  %rok1 = icmp eq i64 %rmm, {MAGIC}
  %rsl = and i64 %rm, {SLOTM}
  %rs = lshr i64 %rsl, {SHIFT}
  %ri1 = add i64 %ri, 1
  %rok2 = icmp eq i64 %rs, %ri1
  %rok3 = and i1 %rok1, %rok2
  %rcp = getelementptr inbounds i8, ptr %r, i64 -8
  %rcw = load i64, ptr %rcp
  %ralive = icmp sgt i64 %rcw, 0
  %rok = and i1 %rok3, %ralive
  br i1 %rok, label %rgo2, label %rnext
rgo2:
  %rai = ptrtoint ptr %r to i64
  call void @__cc_cg_root(i64 %rai)
  br label %rnext
rnext:
  br label %roots
lv:
  %n = load i64, ptr @__cc_cg_n
  br label %lloop
lloop:
  %lj = phi i64 [ 0, %lv ], [ %lj1, %lnext ]
  %lgo = icmp slt i64 %lj, %n
  br i1 %lgo, label %lbody, label %ga
lbody:
  %lrp = call ptr @__cc_cg_rcp(i64 %lj)
  %lrc = load i64, ptr %lrp
  %lin = call i64 @__cc_cg_rec(i64 %lj, i64 16)
  %lext = icmp sgt i64 %lrc, %lin
  br i1 %lext, label %lmark, label %lnext
lmark:
  %la = call i64 @__cc_cg_rec(i64 %lj, i64 0)
  %lk = call i64 @__cc_cg_rec(i64 %lj, i64 8)
  call void @__cc_cg_node(i64 %la, i64 %lk, i64 6)
  br label %lnext
lnext:
  %lj1 = add i64 %lj, 1
  br label %lloop
; A: hold every garbage node once more
ga:
  br label %aloop
aloop:
  %aj = phi i64 [ 0, %ga ], [ %aj1, %anext ]
  %ng = phi i64 [ 0, %ga ], [ %ng1, %anext ]
  %ago = icmp slt i64 %aj, %n
  br i1 %ago, label %abody, label %adone
abody:
  %alv = call i64 @__cc_cg_rec(i64 %aj, i64 24)
  %adead = icmp eq i64 %alv, 0
  br i1 %adead, label %ahold, label %anext
ahold:
  %arp = call ptr @__cc_cg_rcp(i64 %aj)
  %arc = load i64, ptr %arp
  %arc1 = add i64 %arc, 1
  store i64 %arc1, ptr %arp
  br label %anext
anext:
  %ainc = zext i1 %adead to i64
  %ng1 = add i64 %ng, %ainc
  %aj1 = add i64 %aj, 1
  br label %aloop
adone:
  %nog = icmp eq i64 %ng, 0
  br i1 %nog, label %fin, label %bstart
; B: every garbage box gives up its value
bstart:
  br label %bloop
bloop:
  %bj = phi i64 [ 0, %bstart ], [ %bj1, %bnext ]
  %bgo = icmp slt i64 %bj, %n
  br i1 %bgo, label %bbody, label %cstart
bbody:
  %blv = call i64 @__cc_cg_rec(i64 %bj, i64 24)
  %bk = call i64 @__cc_cg_rec(i64 %bj, i64 8)
  %bdead = icmp eq i64 %blv, 0
  %bisbox = icmp ne i64 %bk, 0
  %bdo = and i1 %bdead, %bisbox
  br i1 %bdo, label %bclear, label %bnext
bclear:
  %ba = call i64 @__cc_cg_rec(i64 %bj, i64 0)
  %bp = inttoptr i64 %ba to ptr
  %bv = load i64, ptr %bp
  %bcell = icmp eq i64 %bk, 4
  %bneu = select i1 %bcell, i64 {CNULL}, i64 0
  store i64 %bneu, ptr %bp
  %bvp = inttoptr i64 %bv to ptr
  switch i64 %bk, label %bnext [ i64 2, label %bclo i64 3, label %barr i64 4, label %bcd ]
bclo:
  call void @__mir_closure_release(ptr %bvp)
  br label %bnext
barr:
  call void @__mir_array_release(ptr %bvp)
  br label %bnext
bcd:
  call void @__mir_cell_drop(i64 %bv)
  br label %bnext
bnext:
  %bj1 = add i64 %bj, 1
  br label %bloop
; C: the extra counts go, and reference counting frees the garbage
cstart:
  br label %cloop
cloop:
  %cj = phi i64 [ 0, %cstart ], [ %cj1, %cnext ]
  %cgo = icmp slt i64 %cj, %n
  br i1 %cgo, label %cbody, label %fin
cbody:
  %clv = call i64 @__cc_cg_rec(i64 %cj, i64 24)
  %cdead = icmp eq i64 %clv, 0
  br i1 %cdead, label %crel, label %cnext
crel:
  %ca = call i64 @__cc_cg_rec(i64 %cj, i64 0)
  %ck = call i64 @__cc_cg_rec(i64 %cj, i64 8)
  %cp = inttoptr i64 %ca to ptr
  %cenv = icmp eq i64 %ck, 0
  br i1 %cenv, label %cclo, label %cbox
cclo:
  call void @__mir_closure_release(ptr %cp)
  br label %cnext
cbox:
  %clast = call i1 @__mir_ref_unref(ptr %cp)
  br i1 %clast, label %cfree, label %cnext
cfree:
  call void @__mir_ref_free(ptr %cp)
  br label %cnext
cnext:
  %cj1 = add i64 %cj, 1
  br label %cloop
fin:
  %ngf = phi i64 [ 0, %adone ], [ %ng, %cloop ]
  %left = load i64, ptr @__manticore_cc_ccount
  %twice = mul i64 %left, 2
  %low = icmp slt i64 %twice, {THR}
  %thr = select i1 %low, i64 {THR}, i64 %twice
  store i64 %thr, ptr @__cc_cg_thr
  store i64 0, ptr @__cc_cg_busy
  ret i64 %ngf
}
';
        return \strtr($ir, $r);
    }

    private function ccRuntime(): string
    {
        $rcMask   = (string)\Compile\MemoryAbi::RC_MASK;
        $colorMask = (string)\Compile\MemoryAbi::COLOR_MASK;
        $colorClr = (string)\Compile\MemoryAbi::COLOR_CLEAR_MASK;
        $bufMask  = (string)\Compile\MemoryAbi::BUFFERED_MASK;
        $bufClr   = (string)\Compile\MemoryAbi::BUFFERED_CLEAR_MASK;
        $PURPLE = (string)\Compile\MemoryAbi::COLOR_PURPLE;
        $GRAY   = (string)\Compile\MemoryAbi::COLOR_GRAY;
        $WHITE  = (string)\Compile\MemoryAbi::COLOR_WHITE;
        $BLACK  = (string)\Compile\MemoryAbi::COLOR_BLACK;
        $GREEN  = (string)\Compile\MemoryAbi::COLOR_GREEN;

        $out = "\n; ── Bacon-Rajan cycle collector ──\n";
        // linkonce_odr: cycle-collector root buffer is shared mutable state;
        // must coalesce across user.o + stdlib.o (same rationale as arena).
        $out .= "@__manticore_cc_roots = linkonce_odr global ptr null\n";
        $out .= "@__manticore_cc_count = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_cap   = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_active = linkonce_odr global i64 0\n";
        // `gc_disable()`: 1 skips AUTOMATIC collection only; roots are still buffered
        // and an explicit `gc_collect_cycles()` still runs, as in Zend.
        $out .= "@__manticore_cc_gcoff = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_freed = linkonce_odr global i64 0\n";
        // The auto-collection threshold, ADAPTIVE as php's: a run that frees
        // almost nothing raises it, a productive one lowers it back.
        $out .= "@__manticore_cc_threshold = linkonce_odr global i64 " . (string)\Compile\Debug::$autoGcThreshold . "\n";
        // The GARBAGE list: what CollectWhite decided is dead this cycle. Freed
        // only after the whole root loop — a white root freed while another
        // white root still points at it is walked again as that root's child
        // on freed memory (a `Codegen\Llvm\Value` whose `type` was already
        // collected as its own root). Entries carry a kind in bit 0: 0 = a
        // white object (drop its strings, free), 1 = a black rc-0 root (drop
        // its live children through `drop_dispatch`, free).
        $out .= "@__manticore_cc_garbage = linkonce_odr global ptr null\n";
        $out .= "@__manticore_cc_gcount = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_gcap = linkonce_odr global i64 0\n";
        // The OLD generation's root buffer: buffered objects carrying
        // {@see MemoryAbi::CC_OLD_MASK}. A young collection leaves it alone; a
        // full one takes it in with the young roots.
        $out .= "@__manticore_cc_oroots = linkonce_odr global ptr null\n";
        $out .= "@__manticore_cc_ocount = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_ocap = linkonce_odr global i64 0\n";
        // Survivors of the running collection (scan_black calls); objects promoted
        // by young collections since the last full one; survivors of that full
        // one; young collections since it; full collections run.
        $out .= "@__manticore_cc_nblack = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_promoted = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_oldlive = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_ysince = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_nfull = linkonce_odr global i64 0\n";
        $out .= "@__manticore_cc_marked = linkonce_odr global i64 0\n";
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['realloc'] = 'declare ptr @realloc(ptr, i64)';
        $this->libcExtra['free'] = 'declare void @free(ptr)';

        $out .= $this->ccUnrootIr();
        $out .= $this->ccClosureCycleIr();
        $out .= $this->ccAutoGcIr();
        $out .= $this->ccCensusIr();

        // ── header-word accessors (rc word @ ptr+8) ──
        $out .= "define i64 @__cc_color(ptr %s) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %c = lshr i64 %w, " . (string)\Compile\MemoryAbi::COLOR_SHIFT . "\n";
        $out .= "  %m = and i64 %c, " . (string)(\Compile\MemoryAbi::COLOR_MASK >> \Compile\MemoryAbi::COLOR_SHIFT) . "\n";
        $out .= "  ret i64 %m\n}\n";
        $out .= "define void @__cc_setcolor(ptr %s, i64 %c) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %clr = and i64 %w, " . $colorClr . "\n";
        $out .= "  %cs = shl i64 %c, 56\n";
        $out .= "  %csm = and i64 %cs, " . $colorMask . "\n";
        $out .= "  %nw = or i64 %clr, %csm\n";
        $out .= "  store i64 %nw, ptr %wp\n";
        $out .= "  ret void\n}\n";
        $out .= "define i64 @__cc_buffered(ptr %s) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %b = lshr i64 %w, 63\n";
        $out .= "  ret i64 %b\n}\n";
        $out .= "define void @__cc_setbuffered(ptr %s, i64 %b) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %clr = and i64 %w, " . $bufClr . "\n";
        $out .= "  %bs = shl i64 %b, 63\n";
        $out .= "  %nw = or i64 %clr, %bs\n";
        $out .= "  store i64 %nw, ptr %wp\n";
        $out .= "  ret void\n}\n";
        // signed rc value (sign-extend bit 55)
        $out .= "define i64 @__cc_rcval(ptr %s) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %sh = shl i64 %w, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
        $out .= "  %r = ashr i64 %sh, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
        $out .= "  ret i64 %r\n}\n";
        // add %d to signed rc, preserving every bit outside the rc field
        // (color, dtor-called, root slot, buffered)
        $out .= "define void @__cc_rcadd(ptr %s, i64 %d) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %hiboth = and i64 %w, " . (string)~\Compile\MemoryAbi::RC_MASK . "\n";
        $out .= "  %sh = shl i64 %w, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
        $out .= "  %rc = ashr i64 %sh, " . (string)\Compile\MemoryAbi::RC_SIGN_SHIFT . "\n";
        $out .= "  %rc2 = add i64 %rc, %d\n";
        $out .= "  %lo = and i64 %rc2, " . $rcMask . "\n";
        $out .= "  %nw = or i64 %hiboth, %lo\n";
        $out .= "  store i64 %nw, ptr %wp\n";
        $out .= "  ret void\n}\n";
        // record the root-buffer slot (clamped to CC_SLOT_NONE past the field)
        $none = (string)\Compile\MemoryAbi::CC_SLOT_NONE;
        $out .= "define void @__cc_setslot(ptr %s, i64 %i) {\n";
        $out .= "  %big = icmp ugt i64 %i, " . $none . "\n";
        $out .= "  %v = select i1 %big, i64 " . $none . ", i64 %i\n";
        $out .= "  %vs = shl i64 %v, " . (string)\Compile\MemoryAbi::CC_SLOT_SHIFT . "\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %clr = and i64 %w, " . (string)~\Compile\MemoryAbi::CC_SLOT_MASK . "\n";
        $out .= "  %nw = or i64 %clr, %vs\n";
        $out .= "  store i64 %nw, ptr %wp\n";
        $out .= "  ret void\n}\n";
        $oldMask = (string)\Compile\MemoryAbi::CC_OLD_MASK;
        $out .= "define i1 @__cc_isold(ptr %s) {\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %o = and i64 %w, " . $oldMask . "\n";
        $out .= "  %r = icmp ne i64 %o, 0\n";
        $out .= "  ret i1 %r\n}\n";
        // append %s to a root buffer (grow x2, min 8) and record its slot
        $out .= "define void @__cc_bpush(ptr %s, ptr %bufg, ptr %cntg, ptr %capg) {\n";
        $out .= "entry:\n";
        $out .= "  %cnt = load i64, ptr %cntg\n";
        $out .= "  %cap = load i64, ptr %capg\n";
        $out .= "  %full = icmp sge i64 %cnt, %cap\n";
        $out .= "  br i1 %full, label %grow, label %store\n";
        $out .= "grow:\n";
        $out .= "  %dbl = mul i64 %cap, 2\n";
        $out .= "  %small = icmp slt i64 %dbl, 8\n";
        $out .= "  %ncap = select i1 %small, i64 8, i64 %dbl\n";
        $out .= "  %bytes = mul i64 %ncap, 8\n";
        $out .= "  %old = load ptr, ptr %bufg\n";
        $out .= "  %nb = call ptr @realloc(ptr %old, i64 %bytes)\n";
        $out .= "  store ptr %nb, ptr %bufg\n";
        $out .= "  store i64 %ncap, ptr %capg\n";
        $out .= "  br label %store\n";
        $out .= "store:\n";
        $out .= "  %buf = load ptr, ptr %bufg\n";
        $out .= "  %slot = getelementptr ptr, ptr %buf, i64 %cnt\n";
        $out .= "  store ptr %s, ptr %slot\n";
        $out .= "  call void @__cc_setslot(ptr %s, i64 %cnt)\n";
        $out .= "  %cnt1 = add i64 %cnt, 1\n";
        $out .= "  store i64 %cnt1, ptr %cntg\n";
        $out .= "  ret void\n}\n";
        // Take a buffered object out of its generation's root buffer in O(1):
        // the last entry moves into its slot. 0 = not found there (a slot past
        // the field's range); the object stays buffered.
        $out .= "define i1 @__cc_detach(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %old = call i1 @__cc_isold(ptr %p)\n";
        $out .= "  %bufg = select i1 %old, ptr @__manticore_cc_oroots, ptr @__manticore_cc_roots\n";
        $out .= "  %cntg = select i1 %old, ptr @__manticore_cc_ocount, ptr @__manticore_cc_count\n";
        $out .= "  %wp = getelementptr i8, ptr %p, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %ws = lshr i64 %w, " . (string)\Compile\MemoryAbi::CC_SLOT_SHIFT . "\n";
        $out .= "  %i = and i64 %ws, " . (string)\Compile\MemoryAbi::CC_SLOT_NONE . "\n";
        $out .= "  %cnt = load i64, ptr %cntg\n";
        $out .= "  %inr = icmp ult i64 %i, %cnt\n";
        $out .= "  br i1 %inr, label %chk, label %miss\n";
        $out .= "chk:\n";
        $out .= "  %buf = load ptr, ptr %bufg\n";
        $out .= "  %sp = getelementptr ptr, ptr %buf, i64 %i\n";
        $out .= "  %sv = load ptr, ptr %sp\n";
        $out .= "  %mine = icmp eq ptr %sv, %p\n";
        $out .= "  br i1 %mine, label %swap, label %miss\n";
        $out .= "swap:\n";
        $out .= "  %last = sub i64 %cnt, 1\n";
        $out .= "  %lp = getelementptr ptr, ptr %buf, i64 %last\n";
        $out .= "  %lv = load ptr, ptr %lp\n";
        $out .= "  store ptr %lv, ptr %sp\n";
        $out .= "  call void @__cc_setslot(ptr %lv, i64 %i)\n";
        $out .= "  store i64 %last, ptr %cntg\n";
        $out .= "  call void @__cc_setbuffered(ptr %p, i64 0)\n";
        // BLACK, not purple: a destructor that resurrects it must be able to buffer it again.
        $out .= "  call void @__cc_setcolor(ptr %p, i64 " . $BLACK . ")\n";
        $out .= "  ret i1 1\n";
        $out .= "miss:\n";
        $out .= "  ret i1 0\n}\n";
        // A young collection's white node let go of an OLD child, which it does
        // not traverse but whose count it did lower (the edge was counted). At a
        // count of zero after the scan, every reference to the child came from
        // the garbage: it dies with it, as a black rc-0 root does (destructor,
        // children released, freed). GRAY marks it listed; no old object is gray
        // in a young collection otherwise.
        $out .= "define void @__cc_orphan(ptr %o) {\n";
        $out .= "entry:\n";
        $out .= "  %c = call i64 @__cc_color(ptr %o)\n";
        $out .= "  %listed = icmp eq i64 %c, " . $GRAY . "\n";
        $out .= "  br i1 %listed, label %done, label %rc\n";
        $out .= "rc:\n";
        $out .= "  %r = call i64 @__cc_rcval(ptr %o)\n";
        $out .= "  %live = icmp sgt i64 %r, 0\n";
        $out .= "  br i1 %live, label %done, label %buf\n";
        $out .= "buf:\n";
        $out .= "  %b = call i64 @__cc_buffered(ptr %o)\n";
        $out .= "  %isb = icmp ne i64 %b, 0\n";
        $out .= "  br i1 %isb, label %det, label %take\n";
        // Not found in its buffer: it stays an old root, and the next full collection frees it.
        $out .= "det:\n";
        $out .= "  %got = call i1 @__cc_detach(ptr %o)\n";
        $out .= "  br i1 %got, label %take, label %done\n";
        $out .= "take:\n";
        $out .= "  call void @__cc_setcolor(ptr %o, i64 " . $GRAY . ")\n";
        $out .= "  call void @__cc_gpush(ptr %o, i64 1)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // ── candidate-buffer push (grow x2, min 8) ──
        $out .= "define void @__manticore_cc_add_root(ptr %s) {\n";
        $out .= "entry:\n";
        // ⚠ NOT WHILE A COLLECTION IS RUNNING — php's `gc_possible_root()`
        // opens with the same guard. Freeing a white node runs its non-obj
        // drop, and every array / string property released there can leave
        // some OTHER object at rc > 0, which lands here. The push goes in
        // past the `cnt` snapshot this collection is walking, so the entry
        // is thrown away by the `count = 0` at the end — while the object
        // KEEPS its buffered bit. `__mir_rc_release` then refuses to free
        // it at rc 0 forever (the collector "owns" it) and `cc_add_root`
        // will not re-push it either, since it is already purple. A
        // permanent leak, and a `__destruct` that php runs and we never
        // did: two nodes of a dead cycle each holding the same `Leaf` in
        // an array prop lost it for good.
        //
        // Skipping the push costs a cycle root that is rediscovered on the
        // object's next decrement, and it lets an object that reaches rc 0
        // during a collection be freed right there, unbuffered.
        $out .= "  %gcact = load i64, ptr @__manticore_cc_active\n";
        $out .= "  %gcbusy = icmp ne i64 %gcact, 0\n";
        $out .= "  br i1 %gcbusy, label %busyc, label %live\n";
        $out .= "busyc:\n";
        $out .= $this->profBump(62);
        $out .= "  br label %done\n";
        $out .= "live:\n";
        $out .= "  %col = call i64 @__cc_color(ptr %s)\n";
        if (\Compile\Debug::$ccTrace) {
            $out .= "  %act = load i64, ptr @__manticore_cc_active\n";
            $out .= "  %inact = icmp ne i64 %act, 0\n";
            $out .= "  br i1 %inact, label %tract, label %noact\n";
            $out .= "tract:\n";
            $out .= $this->ccTrace('pushact', 'ptr %s, i64 %col');
            $out .= "  br label %noact\n";
            $out .= "noact:\n";
        }
        $out .= "  %isp = icmp eq i64 %col, " . $PURPLE . "\n";
        $out .= "  br i1 %isp, label %purplec, label %notp\n";
        $out .= "purplec:\n";
        $out .= $this->profBump(63);
        $out .= "  br label %done\n";
        $out .= "notp:\n";
        $out .= "  %isgr = icmp eq i64 %col, " . $GREEN . "\n";
        $out .= "  br i1 %isgr, label %done, label %cyc\n";
        // An object of an acyclic class is never a cycle member: green, unbuffered.
        $out .= "cyc:\n";
        $out .= "  %cdesc = load i64, ptr %s\n";
        $out .= "  %cdescp = inttoptr i64 %cdesc to ptr\n";
        $out .= "  %cid = load i64, ptr %cdescp\n";
        $out .= "  %iscyc = call i1 @__manticore_cc_cyclic(i64 %cid)\n";
        $out .= "  br i1 %iscyc, label %mark, label %green\n";
        $out .= "green:\n";
        $out .= "  call void @__cc_setcolor(ptr %s, i64 " . $GREEN . ")\n";
        $out .= "  br label %done\n";
        $out .= "mark:\n";
        $out .= "  call void @__cc_setcolor(ptr %s, i64 " . $PURPLE . ")\n";
        $out .= "  %b = call i64 @__cc_buffered(ptr %s)\n";
        $out .= "  %isb = icmp ne i64 %b, 0\n";
        $out .= "  br i1 %isb, label %bufc, label %push\n";
        $out .= "bufc:\n";
        $out .= $this->profBump(64);
        $out .= "  br label %done\n";
        $out .= "push:\n";
        $out .= $this->profBump(65);
        $out .= "  call void @__cc_setbuffered(ptr %s, i64 1)\n";
        $out .= "  %isold = call i1 @__cc_isold(ptr %s)\n";
        $out .= "  br i1 %isold, label %opush, label %ypush\n";
        $out .= "opush:\n";
        $out .= "  call void @__cc_bpush(ptr %s, ptr @__manticore_cc_oroots, ptr @__manticore_cc_ocount, ptr @__manticore_cc_ocap)\n";
        $out .= "  br label %done\n";
        $out .= "ypush:\n";
        $out .= "  call void @__cc_bpush(ptr %s, ptr @__manticore_cc_roots, ptr @__manticore_cc_count, ptr @__manticore_cc_cap)\n";
        if (\Compile\Debug::$ccTrace) {
            $out .= "  %cnt1 = load i64, ptr @__manticore_cc_count\n";
            $out .= "  %buf = load ptr, ptr @__manticore_cc_roots\n";
        }
        $out .= $this->ccTrace('push', 'ptr %s, i64 %cnt1, ptr %buf');
        // ⚠⚠ THE ROOT BUFFER HAD NO DRAIN. A decrement that leaves rc > 0 buffers
        // the object as a possible cycle root (purple + buffered), and
        // `__mir_rc_release` then REFUSES to free it at rc 0 because "the
        // collector owns it". The collector ran only from an explicit
        // `gc_collect_cycles()`, which nothing in the compiler calls — so every
        // object retained more than once leaked by construction: 0.27% of
        // objects freed against 96% of arrays (arrays are not cycle
        // candidates), and 0 of 9.2M `Lexer\Token`.
        //
        // The drain lives in `__mir_alloc_tagged`, NOT here: collecting from
        // this point runs a full mark/scan from inside `__mir_rc_release`, on a
        // graph that is mid-release. {@see Debug::$autoGc}.
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // ── per-child action dispatch ──
        //
        // A YOUNG collection (`active` = 1) stops at an OLD child: the edge into
        // it is counted (-1 on mark, +1 back on scan_black) so the count stays
        // exact, but the child is neither colored nor walked — its own
        // references are left uncounted, which keeps whatever it reaches alive.
        $out .= "define void @__manticore_cc_child_apply(ptr %child, i64 %a) {\n";
        $out .= "entry:\n";
        $out .= "  %act = load i64, ptr @__manticore_cc_active\n";
        $out .= "  %young = icmp eq i64 %act, 1\n";
        $out .= "  br i1 %young, label %ychk, label %disp\n";
        $out .= "ychk:\n";
        $out .= "  %old = call i1 @__cc_isold(ptr %child)\n";
        $out .= "  br i1 %old, label %oldc, label %disp\n";
        $out .= "oldc:\n";
        $out .= "  switch i64 %a, label %done [ i64 0, label %omg i64 2, label %osb i64 3, label %ocw ]\n";
        $out .= "omg:\n";
        $out .= "  call void @__cc_rcadd(ptr %child, i64 -1)\n";
        $out .= "  br label %done\n";
        $out .= "osb:\n";
        $out .= "  call void @__cc_rcadd(ptr %child, i64 1)\n";
        $out .= "  br label %done\n";
        $out .= "ocw:\n";
        $out .= "  call void @__cc_orphan(ptr %child)\n";
        $out .= "  br label %done\n";
        $out .= "disp:\n";
        $out .= "  switch i64 %a, label %done [ i64 0, label %mg i64 1, label %sc i64 2, label %sb i64 3, label %cw ]\n";
        $out .= "mg:\n";
        $out .= "  call void @__cc_rcadd(ptr %child, i64 -1)\n";
        if (\Compile\Debug::$ccTrace) {
            $out .= "  %mgrc = call i64 @__cc_rcval(ptr %child)\n";
            $out .= $this->ccTrace('mg', 'ptr %child, i64 %mgrc');
        }
        $out .= "  call void @__manticore_cc_mark_gray(ptr %child)\n";
        $out .= "  br label %done\n";
        $out .= "sc:\n";
        $out .= "  call void @__manticore_cc_scan(ptr %child)\n";
        $out .= "  br label %done\n";
        $out .= "sb:\n";
        $out .= "  call void @__cc_rcadd(ptr %child, i64 1)\n";
        if (\Compile\Debug::$ccTrace) {
            $out .= "  %sbrc = call i64 @__cc_rcval(ptr %child)\n";
            $out .= $this->ccTrace('sb', 'ptr %child, i64 %sbrc');
        }
        $out .= "  %col = call i64 @__cc_color(ptr %child)\n";
        $out .= "  %nb = icmp ne i64 %col, " . $BLACK . "\n";
        $out .= "  br i1 %nb, label %sbgo, label %done\n";
        $out .= "sbgo:\n";
        $out .= "  call void @__manticore_cc_scan_black(ptr %child)\n";
        $out .= "  br label %done\n";
        $out .= "cw:\n";
        $out .= "  call void @__manticore_cc_collect_white(ptr %child)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // ── per-class obj-child walker (mirrors drop, obj-only) ──
        //
        // ⚠ A CHILD IS A REF THE DROP RELEASES, not every obj-typed property.
        // The gate used to be `kind === KIND_OBJ && !isStruct`, a WIDER set than
        // the rc system owns. On a probe class carrying `?Box $next`,
        // `?Generator $gen`, `Color $c` and `?Closure $fn`, the drop released
        // `next` (obj) and `gen` (str — a Generator's header is string-style,
        // rc@-8), while the walker followed `next`, `gen` AND `c`:
        //   - a GENERATOR was handed to `__cc_rcadd`, which writes the rc at
        //     ptr+8 — inside the frame's data, not its refcount;
        //   - an ENUM CASE is a bare ORDINAL with no header at all, so
        //     `inttoptr` of `Color::Blue` (1) stores at address 9. Only the
        //     `%v == 0` null guard hid it, and that guard is exactly the first
        //     case of an enum, never the second.
        // `Ffi\Ptr` (a foreign address whose -8 word belongs to the allocator)
        // and a closure (retain/drop fn ptrs at -24/-16) are in the same set.
        //
        // {@see discardReleaseFlavor} owns the question "is this slot an rc obj
        // handle", and the drop body asks it through {@see classDropFlavor}. The
        // walker asks the same one, so the two cannot drift.
        $out .= $this->ccBufWalkers();
        $defs = '';
        $cases = '';
        $dispatch = '';
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $body = '';
            $k = 0;
            foreach ($cls->propertyNames as $pn) {
                $slot = $this->ccChildSlot($cls, $pn);
                if ($slot === '') { continue; }
                if ($slot !== 'obj') {
                    $s = (string)$k;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void ' . $slot . '(i64 %v' . $s . ", i64 %a)\n";
                    $k = $k + 1;
                    continue;
                }
                $s = (string)$k;
                $off = (string)$cls->propertyOffset($pn);
                $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . $off . "\n";
                $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                $body .= '  %z' . $s . ' = icmp eq i64 %v' . $s . ", 0\n";
                $body .= '  br i1 %z' . $s . ', label %n' . $s . ', label %d' . $s . "\n";
                $body .= 'd' . $s . ":\n";
                if (\Compile\Debug::$verify) {
                    // A child the walker is about to rcadd MUST be a bare heap
                    // object: a tagged word, or a pointer with no RC_TAG_MAGIC
                    // at -8, means an obj-typed slot holds something else, and
                    // the ±1 would land 16 bytes before a random address.
                    $body .= '  %vt' . $s . ' = icmp ugt i64 %v' . $s . ", -4503599627370496\n";
                    $body .= '  %vp' . $s . ' = inttoptr i64 %v' . $s . " to ptr\n";
                    $body .= '  %vmp' . $s . ' = getelementptr inbounds i8, ptr %vp' . $s . ", i64 -8\n";
                    $body .= '  %vsm' . $s . ' = icmp ult i64 %v' . $s . ", 65536\n";
                    $body .= '  %vbad0' . $s . ' = or i1 %vt' . $s . ', %vsm' . $s . "\n";
                    $body .= '  br i1 %vbad0' . $s . ', label %vf' . $s . ', label %vm' . $s . "\n";
                    $body .= 'vm' . $s . ":\n";
                    $body .= '  %vmg' . $s . ' = load i64, ptr %vmp' . $s . "\n";
                    $body .= '  %vok' . $s . ' = icmp eq i64 %vmg' . $s . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
                    $body .= '  br i1 %vok' . $s . ', label %vg' . $s . ', label %vf' . $s . "\n";
                    $body .= 'vf' . $s . ":\n";
                    $body .= '  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.vfy.ccchild, i64 ' . (string)$cls->classId . ', i64 ' . $off . ', i64 %v' . $s . ', ptr %s)' . "\n";
                    $body .= "  call void @abort()\n  unreachable\n";
                    $body .= 'vg' . $s . ":\n";
                }
                $body .= '  %c' . $s . ' = inttoptr i64 %v' . $s . " to ptr\n";
                $body .= '  call void @__manticore_cc_child_apply(ptr %c' . $s . ', i64 %a)' . "\n";
                $body .= '  br label %n' . $s . "\n";
                $body .= 'n' . $s . ":\n";
                $k = $k + 1;
            }
            if ($k === 0) { continue; }
            $id = (string)$cls->classId;
            $defs .= 'define void @__cc_children_' . $id . "(ptr %s, i64 %a) {\nentry:\n"
                . $body . "  ret void\n}\n";
            $cases .= '    i64 ' . $id . ', label %k' . $id . "\n";
            $dispatch .= 'k' . $id . ":\n  call void @__cc_children_" . $id
                . "(ptr %s, i64 %a)\n  br label %end\n";
        }
        if (\Compile\Debug::$verify) {
            $raw2 = '[VERIFY] cc_children: obj-typed slot of class %lld at +%lld holds a non-object word 0x%llx (parent %p)';
            $out .= '@.vfy.ccchild = private unnamed_addr constant ['
                  . (string)(\strlen($raw2) + 2) . ' x i8] c"' . $raw2 . '\0A\00", align 1' . "\n";
        }
        $out .= $defs;
        $out .= $this->ccClosureIr();
        $out .= "define void @__manticore_cc_children(ptr %s, i64 %a) {\nentry:\n";
        if ($cases === '') {
            $out .= "  ret void\n}\n";
        } else {
            $out .= "  %cdesc = load i64, ptr %s\n";
        $out .= "  %cdescp = inttoptr i64 %cdesc to ptr\n";
        $out .= "  %cid = load i64, ptr %cdescp\n";
            $out .= "  switch i64 %cid, label %end [\n" . $cases . "  ]\n";
            $out .= $dispatch;
            $out .= "end:\n  ret void\n}\n";
        }
        // 1 = objects of the class can be cycle members ({@see ccCyclicClassIds}).
        $cyc = '';
        foreach ($this->ccCyclicClassIds() as $cid => $_) {
            $cyc .= '    i64 ' . (string)$cid . ", label %yes\n";
        }
        $out .= "define i1 @__manticore_cc_cyclic(i64 %cid) {\nentry:\n";
        if ($cyc === '') {
            $out .= "  ret i1 0\n}\n";
        } else {
            $out .= "  switch i64 %cid, label %no [\n" . $cyc . "  ]\n";
            $out .= "yes:\n  ret i1 1\nno:\n  ret i1 0\n}\n";
        }

        // ── per-class NON-OBJ (string/vec/assoc) prop drop (white free path) ──
        // A collected cycle node's obj props are reclaimed by collect_white
        // recursion; its non-obj rc props (string / vec / assoc + their string
        // or obj elements) would otherwise leak — and the free path can't call
        // drop_dispatch (that re-releases the obj children being collected). So
        // drop the non-obj props here via the same flavor mapping dropRuntime
        // uses. Helpers exist (scanDropFlags pre-set the flags). Obj elements of
        // a vec[obj]/assoc[obj] are NOT cycle-walker children (the walker only
        // follows DIRECT obj props), so releasing them here is sound rc, not a
        // double-free of a collected node.
        $sDefs = '';
        $sCases = '';
        $sDispatch = '';
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            $body = '';
            $k = 0;
            // A collected node never runs its drop, so it would stay in the
            // shutdown destructor registry as a dangling entry.
            if ($this->resolveMethodClass($cls->name, '__destruct') !== '') {
                $body .= "  call i1 @__mir_dtor_unreg(ptr %s)\n";
                $k = 1;
            }
            foreach ($cls->propertyNames as $pn) {
                $bw = $this->ccBufWalker($cls, $pn);
                if ($bw !== '') {
                    $s = (string)$k;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void ' . $bw . '(i64 %v' . $s . ", i64 -1)\n";
                    $k = $k + 1;
                    continue;
                }
                $pt = $cls->propertyTypes[$pn] ?? null;
                if ($pt === null) { continue; }
                $flavor = $this->classDropFlavor($cls, $pn, $pt);
                if ($flavor === 'cell') {
                    $s = (string)$k;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void @__cc_cellclo_free(i64 %v' . $s . ")\n";
                    $k = $k + 1;
                    continue;
                }
                if ($flavor === '' || $flavor === 'obj') { continue; }
                if ($flavor === 'closure') {
                    $s = (string)$k;
                    $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . (string)$cls->propertyOffset($pn) . "\n";
                    $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                    $body .= '  call void @__cc_closure_free(i64 %v' . $s . ")\n";
                    $k = $k + 1;
                    continue;
                }
                $rel = $this->dropHelperFor($flavor);
                if ($rel === '') { continue; }
                $s = (string)$k;
                $off = (string)$cls->propertyOffset($pn);
                $body .= '  %g' . $s . ' = getelementptr i8, ptr %s, i64 ' . $off . "\n";
                $body .= '  %v' . $s . ' = load i64, ptr %g' . $s . "\n";
                $body .= '  %p' . $s . ' = inttoptr i64 %v' . $s . " to ptr\n";
                $body .= '  call void ' . $rel . '(ptr %p' . $s . ")\n";
                $k = $k + 1;
            }
            if ($k === 0) { continue; }
            $id = (string)$cls->classId;
            $sDefs .= 'define void @__cc_dropscalar_' . $id . "(ptr %s) {\nentry:\n"
                . $body . "  ret void\n}\n";
            $sCases .= '    i64 ' . $id . ', label %s' . $id . "\n";
            $sDispatch .= 's' . $id . ":\n  call void @__cc_dropscalar_" . $id
                . "(ptr %s)\n  br label %end\n";
        }
        $out .= $sDefs;
        $out .= "define void @__manticore_cc_drop_strings(ptr %s) {\nentry:\n";
        if ($sCases === '') {
            $out .= "  ret void\n}\n";
        } else {
            $out .= "  %cdesc = load i64, ptr %s\n";
        $out .= "  %cdescp = inttoptr i64 %cdesc to ptr\n";
        $out .= "  %cid = load i64, ptr %cdescp\n";
            $out .= "  switch i64 %cid, label %end [\n" . $sCases . "  ]\n";
            $out .= $sDispatch;
            $out .= "end:\n  ret void\n}\n";
        }

        // ⚠ THE CENSUS CANNOT SEE A COLLECTOR FREE. Its `free` counter is
        // bumped inside `__mir_drop_<id>`, and `collect_white` does not call
        // the drop — it recurses over obj children and drops the non-obj
        // props itself. So every object the collector reclaims counted as
        // ALLOCATED AND NEVER FREED: a build read 5.4%% freed while
        // `cc_reclaim` alone said 2 227 854 objects. One id→index switch,
        // emitted only under the census, closes the blind spot.
        if (\Compile\Debug::$profile || \Compile\Debug::$allocTrace) {
            $cf = "define void @__mir_cc_census_free(ptr %s) {\nentry:\n";
            $cf .= "  %cdesc = load i64, ptr %s\n";
            $cf .= "  %cdescp = inttoptr i64 %cdesc to ptr\n";
            $cf .= "  %cid = load i64, ptr %cdescp\n";
            $cases = ''; $arms = '';
            $ix = $this->classCensusIndex();
            foreach ($this->classes as $cn => $cd) {
                if (!isset($ix[$cn])) { continue; }
                $lbl = 'cf' . (string)$cd->classId;
                $cases .= '    i64 ' . (string)$cd->classId . ', label %' . $lbl . "\n";
                $arms .= $lbl . ":\n  call void @__prof_class_free(i64 " . (string)$ix[$cn] . ")\n  br label %cfend\n";
            }
            if ($cases === '') { $cf .= "  ret void\n}\n"; }
            else {
                $cf .= "  switch i64 %cid, label %cfend [\n" . $cases . "  ]\n" . $arms . "cfend:\n  ret void\n}\n";
            }
            $out .= $cf;
        }

        // ── walkers ──
        $out .= "define void @__manticore_cc_mark_gray(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %c = call i64 @__cc_color(ptr %s)\n";
        $out .= "  %isg = icmp eq i64 %c, " . $GRAY . "\n";
        $out .= "  br i1 %isg, label %done, label %go\n";
        $out .= "go:\n";
        $out .= "  call void @__cc_setcolor(ptr %s, i64 " . $GRAY . ")\n";
        $out .= "  %mk0 = load i64, ptr @__manticore_cc_marked\n";
        $out .= "  %mk1 = add i64 %mk0, 1\n";
        $out .= "  store i64 %mk1, ptr @__manticore_cc_marked\n";
        $out .= "  call void @__manticore_cc_children(ptr %s, i64 0)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        $out .= "define void @__manticore_cc_scan(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %c = call i64 @__cc_color(ptr %s)\n";
        if (\Compile\Debug::$ccTrace) {
            $out .= "  %scrc = call i64 @__cc_rcval(ptr %s)\n";
            $out .= $this->ccTrace('scan', 'ptr %s, i64 %c, i64 %scrc');
        }
        $out .= "  %isg = icmp eq i64 %c, " . $GRAY . "\n";
        $out .= "  br i1 %isg, label %go, label %done\n";
        $out .= "go:\n";
        $out .= "  %rc = call i64 @__cc_rcval(ptr %s)\n";
        $out .= "  %pos = icmp sgt i64 %rc, 0\n";
        $out .= "  br i1 %pos, label %ext, label %white\n";
        $out .= "ext:\n";
        $out .= "  call void @__manticore_cc_scan_black(ptr %s)\n";
        $out .= "  br label %done\n";
        $out .= "white:\n";
        $out .= $this->ccTrace('white', 'ptr %s');
        $out .= "  call void @__cc_setcolor(ptr %s, i64 " . $WHITE . ")\n";
        $out .= "  call void @__manticore_cc_children(ptr %s, i64 1)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // A survivor: BLACK, and promoted to the old generation.
        $out .= "define void @__manticore_cc_scan_black(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %wp = getelementptr i8, ptr %s, i64 8\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %wc = and i64 %w, " . $colorClr . "\n";
        $out .= "  %wo = or i64 %wc, " . (string)(\Compile\MemoryAbi::CC_OLD_MASK | (\Compile\MemoryAbi::COLOR_BLACK << \Compile\MemoryAbi::COLOR_SHIFT)) . "\n";
        $out .= "  store i64 %wo, ptr %wp\n";
        $out .= "  %nb0 = load i64, ptr @__manticore_cc_nblack\n";
        $out .= "  %nb1 = add i64 %nb0, 1\n";
        $out .= "  store i64 %nb1, ptr @__manticore_cc_nblack\n";
        $out .= "  call void @__manticore_cc_children(ptr %s, i64 2)\n";
        $out .= "  ret void\n}\n";

        $out .= "define void @__manticore_cc_collect_white(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %c = call i64 @__cc_color(ptr %s)\n";
        $out .= "  %isw = icmp eq i64 %c, " . $WHITE . "\n";
        $out .= "  %b = call i64 @__cc_buffered(ptr %s)\n";
        $out .= "  %nb = icmp eq i64 %b, 0\n";
        $out .= "  %ok = and i1 %isw, %nb\n";
        $out .= "  br i1 %ok, label %go, label %skip\n";
        $out .= "skip:\n";
        $out .= $this->ccTrace('cwskip', 'ptr %s, i64 %c, i64 %b');
        $out .= "  br label %done\n";
        $out .= "go:\n";
        $out .= $this->ccTrace('cwfree', 'ptr %s');
        if (\Compile\Debug::$profile || \Compile\Debug::$allocTrace) {
            $out .= "  call void @__mir_cc_census_free(ptr %s)\n";
        }
        // GRAY, not black: a collected object may itself be a later ROOT of
        // this same loop, and the root arm must recognise it as already on the
        // garbage list rather than as a black rc-0 root to free a second time.
        $out .= "  call void @__cc_setcolor(ptr %s, i64 " . $GRAY . ")\n";
        // Pre-order: php runs the destructors of a collected cycle in discovery order.
        $out .= "  call void @__cc_gpush(ptr %s, i64 0)\n";
        $out .= "  call void @__manticore_cc_children(ptr %s, i64 3)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        // ── the destructor of one garbage entry, run BEFORE any entry is freed ──
        // php runs every destructor of a collected cycle first and frees after,
        // so a destructor may still read its siblings. One-shot "destructor only"
        // mode, exactly as the shutdown sweep: rc held across the call, members
        // untouched, the called-bit set so the later drop skips it. An object
        // whose class has no destructor is not in the registry and is skipped.
        $out .= "define void @__cc_gdtor(ptr %o) {\n";
        $out .= "entry:\n";
        $out .= "  %found = call i1 @__mir_dtor_unreg(ptr %o)\n";
        $out .= "  br i1 %found, label %rdo, label %rdone\n";
        $out .= "rdo:\n";
        $out .= "  %rwp = getelementptr i8, ptr %o, i64 8\n";
        $out .= "  %rw = load i64, ptr %rwp\n";
        $out .= "  %rwh = add i64 %rw, 1\n";
        $out .= "  store i64 %rwh, ptr %rwp\n";
        $out .= "  %di = load i64, ptr %o\n";
        $out .= "  %dp = inttoptr i64 %di to ptr\n";
        $out .= "  %dfp = getelementptr i8, ptr %dp, i64 8\n";
        $out .= "  %df = load ptr, ptr %dfp\n";
        $out .= "  store i64 2, ptr @__mir_dtor_only\n";
        $out .= "  call void %df(ptr %o)\n";
        $out .= "  store i64 0, ptr @__mir_dtor_only\n";
        $out .= "  %rw2 = load i64, ptr %rwp\n";
        $out .= "  %rwd = sub i64 %rw2, 1\n";
        $out .= "  store i64 %rwd, ptr %rwp\n";
        $out .= "  br label %rdone\n";
        $out .= "rdone:\n  ret void\n}\n";
        // ── the deferred release of one garbage entry's members ──
        // ⚠ EVERY ENTRY IS RELEASED BEFORE ANY IS FREED. A white node's cell
        // slot (`public $other`) holds a sibling garbage node, and its release
        // tells object from closure env by the target's header word — a read of
        // the sibling's memory. Freed in one interleaved pass, `$a`'s free came
        // first and `$b`'s `__cc_cellclo_free` read `$a`'s -8 off a freed block
        // (a pool free-list link there), and a closure env / Ds buffer holding a
        // sibling reads it the same way.
        $out .= "define void @__cc_grelease(ptr %s, i64 %kind) {\n";
        $out .= "entry:\n";
        $out .= "  %isroot = icmp ne i64 %kind, 0\n";
        $out .= "  br i1 %isroot, label %rootk, label %whitek\n";
        $out .= "rootk:\n";
        $out .= "  call void @__mir_drop_dispatch(ptr %s)\n";
        $out .= "  ret void\n";
        $out .= "whitek:\n";
        // Drop this node's string props (obj props handled by the recursion
        // above) so collected cycles don't leak their strings.
        $out .= "  call void @__manticore_cc_drop_strings(ptr %s)\n";
        $out .= "  ret void\n}\n";
        // ── the deferred free of one garbage entry ──
        $out .= "define void @__cc_gfree(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %fr = load i64, ptr @__manticore_cc_freed\n";
        $out .= "  %fr1 = add i64 %fr, 1\n";
        $out .= "  store i64 %fr1, ptr @__manticore_cc_freed\n";
        $out .= "  call void @__mir_obj_handle_free(ptr %s)\n";
        $out .= "  %base = getelementptr i8, ptr %s, i64 -8\n";
        $out .= $this->profBump(30);
        $out .= $this->poolFreeCall('%base');
        $out .= "  ret void\n}\n";
        // ── push one garbage entry (pointer | kind bit) ──
        $out .= "define void @__cc_gpush(ptr %s, i64 %kind) {\n";
        $out .= "entry:\n";
        $out .= "  %cnt = load i64, ptr @__manticore_cc_gcount\n";
        $out .= "  %cap = load i64, ptr @__manticore_cc_gcap\n";
        $out .= "  %full = icmp sge i64 %cnt, %cap\n";
        $out .= "  br i1 %full, label %grow, label %store\n";
        $out .= "grow:\n";
        $out .= "  %dbl = mul i64 %cap, 2\n";
        $out .= "  %small = icmp slt i64 %dbl, 64\n";
        $out .= "  %ncap = select i1 %small, i64 64, i64 %dbl\n";
        $out .= "  %bytes = mul i64 %ncap, 8\n";
        $out .= "  %old = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %nb = call ptr @realloc(ptr %old, i64 %bytes)\n";
        $out .= "  store ptr %nb, ptr @__manticore_cc_garbage\n";
        $out .= "  store i64 %ncap, ptr @__manticore_cc_gcap\n";
        $out .= "  br label %store\n";
        $out .= "store:\n";
        $out .= "  %buf = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %slot = getelementptr i64, ptr %buf, i64 %cnt\n";
        $out .= "  %pi = ptrtoint ptr %s to i64\n";
        $out .= "  %tagged = or i64 %pi, %kind\n";
        $out .= "  store i64 %tagged, ptr %slot\n";
        $out .= "  %cnt1 = add i64 %cnt, 1\n";
        $out .= "  store i64 %cnt1, ptr @__manticore_cc_gcount\n";
        $out .= "  ret void\n}\n";

        // ── gc_collect_cycles(): MarkRoots → ScanRoots → CollectRoots ──
        // An explicit `gc_collect_cycles()` collects everything collectable: full.
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        $this->libcExtra['memmove'] = 'declare ptr @memmove(ptr, ptr, i64)';
        $out .= "define i64 @__manticore_cc_collect_cycles() {\n";
        $out .= "entry:\n  %c = call i64 @__cc_cg_collect()\n  %n = call i64 @__manticore_cc_collect(i64 1)\n"
            . "  %t = add i64 %c, %n\n  ret i64 %t\n}\n";
        // %full = 0: YOUNG — the young roots only, old objects not traversed;
        // 1: FULL — the old roots join the young ones and nothing is skipped.
        $out .= "define i64 @__manticore_cc_collect(i64 %full) {\n";
        $out .= "entry:\n";
        // ⚠ THE COLLECTION OWNS THIS FLAG, not its callers. It used to be
        // set around the AUTO trigger in `__mir_alloc_tagged` only, so a
        // plain `gc_collect_cycles()` — the builtin, which calls straight
        // in — ran with the flag CLEAR and `cc_add_root` happily buffered
        // objects mid-phase. One guard at the one entry point, and every
        // caller is covered. 1 = young, 2 = full.
        $out .= "  %isfull = icmp ne i64 %full, 0\n";
        $out .= "  %mode = select i1 %isfull, i64 2, i64 1\n";
        $out .= "  %young0 = xor i1 %isfull, true\n";
        $out .= "  store i64 %mode, ptr @__manticore_cc_active\n";
        $out .= "  store i64 0, ptr @__manticore_cc_freed\n";
        $out .= "  store i64 0, ptr @__manticore_cc_nblack\n";
        $out .= "  br i1 %isfull, label %fmerge, label %start\n";
        // The old roots go in FRONT of the young ones (they were buffered
        // earlier). Their slots go stale; nothing reads a slot while a
        // collection runs, and every root is unbuffered by its end.
        $out .= "fmerge:\n";
        $out .= "  %nf0 = load i64, ptr @__manticore_cc_nfull\n";
        $out .= "  %nf1 = add i64 %nf0, 1\n";
        $out .= "  store i64 %nf1, ptr @__manticore_cc_nfull\n";
        $out .= "  %ocnt = load i64, ptr @__manticore_cc_ocount\n";
        $out .= "  %hasold = icmp sgt i64 %ocnt, 0\n";
        $out .= "  br i1 %hasold, label %fneed, label %start\n";
        $out .= "fneed:\n";
        $out .= "  %ycnt = load i64, ptr @__manticore_cc_count\n";
        $out .= "  %need = add i64 %ycnt, %ocnt\n";
        $out .= "  %ycap = load i64, ptr @__manticore_cc_cap\n";
        $out .= "  %short = icmp sgt i64 %need, %ycap\n";
        $out .= "  br i1 %short, label %fgrow, label %fcopy\n";
        $out .= "fgrow:\n";
        $out .= "  %fob = load ptr, ptr @__manticore_cc_roots\n";
        $out .= "  %fbytes = mul i64 %need, 8\n";
        $out .= "  %fnb = call ptr @realloc(ptr %fob, i64 %fbytes)\n";
        $out .= "  store ptr %fnb, ptr @__manticore_cc_roots\n";
        $out .= "  store i64 %need, ptr @__manticore_cc_cap\n";
        $out .= "  br label %fcopy\n";
        $out .= "fcopy:\n";
        $out .= "  %fmb = load ptr, ptr @__manticore_cc_roots\n";
        $out .= "  %fdst = getelementptr ptr, ptr %fmb, i64 %ocnt\n";
        $out .= "  %fyb = mul i64 %ycnt, 8\n";
        $out .= "  call ptr @memmove(ptr %fdst, ptr %fmb, i64 %fyb)\n";
        $out .= "  %fos = load ptr, ptr @__manticore_cc_oroots\n";
        $out .= "  %fobytes = mul i64 %ocnt, 8\n";
        $out .= "  call ptr @memcpy(ptr %fmb, ptr %fos, i64 %fobytes)\n";
        $out .= "  store i64 %need, ptr @__manticore_cc_count\n";
        $out .= "  store i64 0, ptr @__manticore_cc_ocount\n";
        $out .= "  br label %start\n";
        $out .= "start:\n";
        $out .= "  %cnt = load i64, ptr @__manticore_cc_count\n";
        $out .= "  %buf = load ptr, ptr @__manticore_cc_roots\n";
        $out .= $this->ccTrace('begin', 'i64 %cnt, ptr %buf');
        $out .= "  call void @__cc_census_begin(i64 %cnt)\n";
        $out .= "  %ip = alloca i64\n";
        $out .= "  %wp = alloca i64\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  store i64 0, ptr %wp\n";
        // MarkRoots (compact purple→front as gray; drop others)
        $out .= "  br label %mr\n";
        $out .= "mr:\n";
        $out .= "  %i = load i64, ptr %ip\n";
        $out .= "  %go = icmp slt i64 %i, %cnt\n";
        $out .= "  br i1 %go, label %mrb, label %mrd\n";
        $out .= "mrb:\n";
        $out .= "  %sp = getelementptr ptr, ptr %buf, i64 %i\n";
        $out .= "  %s = load ptr, ptr %sp\n";
        $out .= "  %col = call i64 @__cc_color(ptr %s)\n";
        $out .= $this->ccTrace('root', 'ptr %s, i64 %col');
        $out .= "  %isp = icmp eq i64 %col, " . $PURPLE . "\n";
        $out .= "  br i1 %isp, label %mrkeep, label %mrdrop\n";
        $out .= "mrkeep:\n";
        $out .= "  call void @__manticore_cc_mark_gray(ptr %s)\n";
        $out .= "  %w = load i64, ptr %wp\n";
        $out .= "  %dst = getelementptr ptr, ptr %buf, i64 %w\n";
        $out .= "  store ptr %s, ptr %dst\n";
        $out .= "  %w1 = add i64 %w, 1\n";
        $out .= "  store i64 %w1, ptr %wp\n";
        $out .= "  br label %mrn\n";
        $out .= "mrdrop:\n";
        $out .= "  call void @__cc_setbuffered(ptr %s, i64 0)\n";
        // A DEAD root was dropped when it died; its shell is all that is left.
        $out .= "  %isdd = icmp eq i64 %col, " . (string)\Compile\MemoryAbi::COLOR_DEAD . "\n";
        $out .= "  br i1 %isdd, label %mrshell, label %mrlive\n";
        $out .= "mrshell:\n";
        // A freed shell is a freed object: counting it keeps the adaptive threshold at its default.
        $out .= "  %shfr = load i64, ptr @__manticore_cc_freed\n";
        $out .= "  %shfr1 = add i64 %shfr, 1\n";
        $out .= "  store i64 %shfr1, ptr @__manticore_cc_freed\n";
        $out .= "  call void @__mir_obj_handle_free(ptr %s)\n";
        $out .= "  %shbase = getelementptr i8, ptr %s, i64 -8\n";
        $out .= $this->poolFreeCall('%shbase');
        $out .= "  br label %mrn\n";
        $out .= "mrlive:\n";
        $out .= "  %isbk = icmp eq i64 %col, " . $BLACK . "\n";
        $out .= "  %rcv = call i64 @__cc_rcval(ptr %s)\n";
        $out .= "  %rc0 = icmp eq i64 %rcv, 0\n";
        $out .= "  %deadf = and i1 %isbk, %rc0\n";
        $out .= "  br i1 %deadf, label %mrfree, label %mrn\n";
        $out .= "mrfree:\n";
        $out .= $this->ccTrace('mrfree', 'ptr %s');
        $out .= "  call void @__mir_drop_dispatch(ptr %s)\n";
        $out .= "  %mrv2 = call i64 @__cc_rcval(ptr %s)\n";
        $out .= "  %mralive = icmp sgt i64 %mrv2, 0\n";
        $out .= "  br i1 %mralive, label %mrn, label %mrfree2\n";
        $out .= "mrfree2:\n";
        $out .= "  %mf0 = load i64, ptr @__manticore_cc_freed\n";
        $out .= "  %mf1 = add i64 %mf0, 1\n";
        $out .= "  store i64 %mf1, ptr @__manticore_cc_freed\n";
        $out .= "  call void @__mir_obj_handle_free(ptr %s)\n";
        $out .= "  %fbase = getelementptr i8, ptr %s, i64 -8\n";
        $out .= $this->profBump(30);
        $out .= $this->poolFreeCall('%fbase');
        $out .= "  br label %mrn\n";
        $out .= "mrn:\n";
        $out .= "  %inext = add i64 %i, 1\n";
        $out .= "  store i64 %inext, ptr %ip\n";
        $out .= "  br label %mr\n";
        $out .= "mrd:\n";
        $out .= "  %kept = load i64, ptr %wp\n";
        // ScanRoots
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %sr\n";
        $out .= "sr:\n";
        $out .= "  %si = load i64, ptr %ip\n";
        $out .= "  %sgo = icmp slt i64 %si, %kept\n";
        $out .= "  br i1 %sgo, label %srb, label %srd\n";
        $out .= "srb:\n";
        $out .= "  %ssp = getelementptr ptr, ptr %buf, i64 %si\n";
        $out .= "  %ss = load ptr, ptr %ssp\n";
        $out .= "  call void @__manticore_cc_scan(ptr %ss)\n";
        $out .= "  %sin = add i64 %si, 1\n";
        $out .= "  store i64 %sin, ptr %ip\n";
        $out .= "  br label %sr\n";
        $out .= "srd:\n";
        // CollectRoots
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %cr\n";
        $out .= "cr:\n";
        $out .= "  %ci = load i64, ptr %ip\n";
        $out .= "  %cgo = icmp slt i64 %ci, %kept\n";
        $out .= "  br i1 %cgo, label %crb, label %crd\n";
        $out .= "crb:\n";
        $out .= "  %csp = getelementptr ptr, ptr %buf, i64 %ci\n";
        $out .= "  %cs = load ptr, ptr %csp\n";
        $out .= "  call void @__cc_setbuffered(ptr %cs, i64 0)\n";
        // ⚠ A ROOT CAN DIE WHILE THIS COLLECTION IS RUNNING, and until its
        // buffered bit came off just above, NOTHING could free it: an
        // earlier root's `collect_white` drops its array / string props,
        // and any object those release takes the `free` path in
        // `__mir_rc_release`, which refuses on a buffered object. Such a
        // node was SCANNED ALIVE (black), so `collect_white` skips it too,
        // and it is leaked with its `__destruct` never run — php runs it.
        // MarkRoots already frees `black && rc == 0` in `mrfree`; this is
        // the same test at the other end of the same collection.
        $out .= "  %ccol = call i64 @__cc_color(ptr %cs)\n";
        // Already collected through an earlier root's walk — on the garbage
        // list, freed after this loop; touching it here would free it twice.
        $out .= "  %cgray = icmp eq i64 %ccol, " . $GRAY . "\n";
        $out .= "  br i1 %cgray, label %crn, label %crlive\n";
        $out .= "crlive:\n";
        $out .= "  %cisbk = icmp eq i64 %ccol, " . $BLACK . "\n";
        $out .= "  %crcv = call i64 @__cc_rcval(ptr %cs)\n";
        $out .= "  %crc0 = icmp sle i64 %crcv, 0\n";
        $out .= "  %cdead = and i1 %cisbk, %crc0\n";
        $out .= "  br i1 %cdead, label %crfree, label %crwhite\n";
        $out .= "crfree:\n";
        $out .= $this->ccTrace('mrfree', 'ptr %cs');
        $out .= "  call void @__cc_gpush(ptr %cs, i64 1)\n";
        $out .= "  br label %crn\n";
        $out .= "crwhite:\n";
        $out .= "  %ckeep = and i1 %cisbk, %young0\n";
        $out .= "  br i1 %ckeep, label %crold, label %crcw\n";
        // A root a YOUNG collection kept may be alive only through an old object
        // that is itself garbage (a cycle through the old generation): it stays
        // a candidate, now in the old buffer, for the next full collection.
        $out .= "crold:\n";
        $out .= "  call void @__cc_setcolor(ptr %cs, i64 " . $PURPLE . ")\n";
        $out .= "  call void @__cc_setbuffered(ptr %cs, i64 1)\n";
        $out .= "  call void @__cc_bpush(ptr %cs, ptr @__manticore_cc_oroots, ptr @__manticore_cc_ocount, ptr @__manticore_cc_ocap)\n";
        $out .= "  br label %crn\n";
        $out .= "crcw:\n";
        $out .= "  call void @__manticore_cc_collect_white(ptr %cs)\n";
        $out .= "  br label %crn\n";
        $out .= "crn:\n";
        $out .= "  %cin = add i64 %ci, 1\n";
        $out .= "  store i64 %cin, ptr %ip\n";
        $out .= "  br label %cr\n";
        $out .= "crd:\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %dq\n";
        $out .= "dq:\n";
        $out .= "  %dqi = load i64, ptr %ip\n";
        $out .= "  %dqc = load i64, ptr @__manticore_cc_gcount\n";
        $out .= "  %dqgo = icmp slt i64 %dqi, %dqc\n";
        $out .= "  br i1 %dqgo, label %dqb, label %dqd\n";
        $out .= "dqb:\n";
        $out .= "  %dqbuf = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %dqsp = getelementptr i64, ptr %dqbuf, i64 %dqi\n";
        $out .= "  %dqw = load i64, ptr %dqsp\n";
        $out .= "  %dqpi = and i64 %dqw, -2\n";
        $out .= "  %dqp = inttoptr i64 %dqpi to ptr\n";
        $out .= "  call void @__cc_gdtor(ptr %dqp)\n";
        $out .= "  %dqn = add i64 %dqi, 1\n";
        $out .= "  store i64 %dqn, ptr %ip\n";
        $out .= "  br label %dq\n";
        $out .= "dqd:\n";
        $out .= "  %cson = load i64, ptr @__cc_census_on\n";
        $out .= "  %csyes = icmp ne i64 %cson, 0\n";
        $out .= "  br i1 %csyes, label %csrun, label %csgo\n";
        $out .= "csrun:\n";
        $out .= "  call void @__cc_census_garbage()\n";
        $out .= "  br label %csgo\n";
        $out .= "csgo:\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %gr\n";
        $out .= "gr:\n";
        $out .= "  %gi = load i64, ptr %ip\n";
        $out .= "  %gcnt = load i64, ptr @__manticore_cc_gcount\n";
        $out .= "  %ggo = icmp slt i64 %gi, %gcnt\n";
        $out .= "  br i1 %ggo, label %grb, label %grd\n";
        $out .= "grb:\n";
        $out .= "  %gbuf = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %gsp = getelementptr i64, ptr %gbuf, i64 %gi\n";
        $out .= "  %gw = load i64, ptr %gsp\n";
        $out .= "  %gkind = and i64 %gw, 1\n";
        $out .= "  %gpi = and i64 %gw, -2\n";
        $out .= "  %gp = inttoptr i64 %gpi to ptr\n";
        $out .= "  call void @__cc_grelease(ptr %gp, i64 %gkind)\n";
        $out .= "  %gin = add i64 %gi, 1\n";
        $out .= "  store i64 %gin, ptr %ip\n";
        $out .= "  br label %gr\n";
        $out .= "grd:\n";
        $out .= "  store i64 0, ptr %ip\n";
        $out .= "  br label %fq\n";
        $out .= "fq:\n";
        $out .= "  %fqi = load i64, ptr %ip\n";
        $out .= "  %fqc = load i64, ptr @__manticore_cc_gcount\n";
        $out .= "  %fqgo = icmp slt i64 %fqi, %fqc\n";
        $out .= "  br i1 %fqgo, label %fqb, label %fqd\n";
        $out .= "fqb:\n";
        $out .= "  %fqbuf = load ptr, ptr @__manticore_cc_garbage\n";
        $out .= "  %fqsp = getelementptr i64, ptr %fqbuf, i64 %fqi\n";
        $out .= "  %fqw = load i64, ptr %fqsp\n";
        $out .= "  %fqpi = and i64 %fqw, -2\n";
        $out .= "  %fqp = inttoptr i64 %fqpi to ptr\n";
        $out .= "  call void @__cc_gfree(ptr %fqp)\n";
        $out .= "  %fqn = add i64 %fqi, 1\n";
        $out .= "  store i64 %fqn, ptr %ip\n";
        $out .= "  br label %fq\n";
        $out .= "fqd:\n";
        $out .= "  store i64 0, ptr @__manticore_cc_gcount\n";
        $out .= "  %endcnt = load i64, ptr @__manticore_cc_count\n";
        $out .= "  %endbuf = load ptr, ptr @__manticore_cc_roots\n";
        $out .= $this->ccTrace('end', 'i64 %endcnt, ptr %endbuf');
        $out .= "  store i64 0, ptr @__manticore_cc_count\n";
        $out .= "  store i64 0, ptr @__manticore_cc_active\n";
        // A young collection's survivors were all young: promoted. A full one's are
        // the old generation the next full collection is measured against.
        $out .= "  %nbk = load i64, ptr @__manticore_cc_nblack\n";
        $out .= "  br i1 %isfull, label %bkfull, label %bkyoung\n";
        $out .= "bkfull:\n";
        $out .= "  store i64 %nbk, ptr @__manticore_cc_oldlive\n";
        $out .= "  store i64 0, ptr @__manticore_cc_promoted\n";
        $out .= "  store i64 0, ptr @__manticore_cc_ysince\n";
        $out .= "  br label %bkdone\n";
        $out .= "bkyoung:\n";
        $out .= "  %pr0 = load i64, ptr @__manticore_cc_promoted\n";
        $out .= "  %pr1 = add i64 %pr0, %nbk\n";
        $out .= "  store i64 %pr1, ptr @__manticore_cc_promoted\n";
        $out .= "  %ys0 = load i64, ptr @__manticore_cc_ysince\n";
        $out .= "  %ys1 = add i64 %ys0, 1\n";
        $out .= "  store i64 %ys1, ptr @__manticore_cc_ysince\n";
        $out .= "  br label %bkdone\n";
        $out .= "bkdone:\n";
        $out .= "  %freed = load i64, ptr @__manticore_cc_freed\n";
        $out .= "  call void @__cc_census_end(i64 %freed)\n";
        $out .= "  ret i64 %freed\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * The output funnel: THE single place a byte destined for stdout passes
     * through, plus the `ob_start()` buffer state it consults.
     *
     * Before this existed, bytes reached fd 1 from twelve emit sites under two
     * incompatible disciplines — a string `echo` did `fflush(NULL)` + an
     * unbuffered `write(1, …)` (one syscall per echo), everything else did a
     * stdio `printf`, and the per-echo `fflush(NULL)` existed only to order the
     * two against each other. Both are gone: everything renders bytes first and
     * calls `@__mir_out_write`, which either hands them to stdout's ONE stdio
     * stream or appends them to the innermost open buffer.
     *
     * ⚠ Every body here must be renderable from nothing but this file — no
     * module-local information, no conditional reference to a PHP-level symbol.
     * These are `linkonce_odr` ({@see EmitLlvm::linkonceRuntime}) and the linker
     * keeps exactly one across the user `.o` and the prebuilt stdlib `.o`; two
     * bodies that disagree is the shape of the `__mir_rc_release` bug that freed
     * objects at refcount 5. The state globals carry the linkage explicitly, for
     * the same reason `@__mir_strpool0` does.
     */
    private function outBufRuntime(): string
    {
        $n     = (string)\Compile\MemoryAbi::OB_MAX_LEVELS;
        $arrP  = '[' . $n . ' x ptr]';
        $arrI  = '[' . $n . ' x i64]';

        $out  = "\n@__mir_ob_depth = linkonce_odr global i64 0\n";
        $out .= '@__mir_ob_stack = linkonce_odr global ' . $arrP . " zeroinitializer\n";
        // Per-level "a flush is draining me right now" flag. ob_flush() keeps its
        // level open while it hands the bytes downstream, so a handler that
        // echoes must NOT land back in the buffer it is handling — the target
        // walk below skips any level marked in use. That closes the one
        // reentrancy hazard structurally, with no guard the caller can forget.
        $out .= '@__mir_ob_inuse = linkonce_odr global ' . $arrI . " zeroinitializer\n";
        $out .= "@__mir_ob_implicit = linkonce_odr global i64 1\n";
        // Non-zero once a write to stdout has failed. php's CLI ends the script
        // there ({@see outRuntime}); the flag is what stops the atexit handlers
        // — a shutdown function that echoes — from re-entering that ending.
        $out .= "@__mir_out_dead = linkonce_odr global i64 0\n";
        // stdout stays stdio-buffered (an echo is a memcpy, not a syscall) and is
        // drained where it could otherwise be observed LATE: before every
        // blocking or process-spawning primitive and every fd-2 write
        // ({@see EmitLlvmCalls::ffiOutSyncKind}), at exit, and — bounding a
        // CPU-bound stretch — by an echo that finds 100 ms gone since the last
        // drain. DIRTY = "bytes may sit in the stdio buffer".
        $out .= "@__mir_out_dirty = linkonce_odr global i64 0\n";
        $out .= "@__mir_out_last = linkonce_odr global i64 0\n";
        $out .= "\ndefine void @__mir_out_sync() {\nentry:\n";
        $out .= "  %d = load i64, ptr @__mir_out_dirty\n";
        $out .= "  %nz = icmp ne i64 %d, 0\n";
        $out .= "  br i1 %nz, label %go, label %done\n";
        $out .= "go:\n";
        $out .= "  store i64 0, ptr @__mir_out_dirty\n";
        $out .= "  %f = call ptr @manticore_stdout()\n";
        $out .= "  call i32 @fflush(ptr %f)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        $out .= "\ndefine void @__mir_out_note() {\nentry:\n";
        $out .= "  store i64 1, ptr @__mir_out_dirty\n";
        $out .= "  %imp = load i64, ptr @__mir_ob_implicit\n";
        $out .= "  %doimp = icmp ne i64 %imp, 0\n";
        $out .= "  br i1 %doimp, label %tick, label %done\n";
        $out .= "tick:\n";
        $out .= "  %now = call i64 @manticore_clock_ns(i64 1)\n";
        $out .= "  %last = load i64, ptr @__mir_out_last\n";
        $out .= "  %age = sub i64 %now, %last\n";
        $out .= "  %old = icmp sge i64 %age, 100000000\n";
        $out .= "  br i1 %old, label %go, label %done\n";
        $out .= "go:\n";
        $out .= "  store i64 %now, ptr @__mir_out_last\n";
        $out .= "  call void @__mir_out_sync()\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        // A libc stream-write wrapper hands its FILE* here: fd 2 drains stdout
        // first (order), stdout itself marks the buffer dirty and takes the timer.
        $out .= "\ndefine void @__mir_out_stream(ptr %s) {\nentry:\n";
        $out .= "  %e = call ptr @manticore_stderr()\n";
        $out .= "  %ise = icmp eq ptr %s, %e\n";
        $out .= "  br i1 %ise, label %err, label %chk\n";
        $out .= "err:\n";
        $out .= "  call void @__mir_out_sync()\n";
        $out .= "  br label %done\n";
        $out .= "chk:\n";
        $out .= "  %o = call ptr @manticore_stdout()\n";
        $out .= "  %iso = icmp eq ptr %s, %o\n";
        $out .= "  br i1 %iso, label %out, label %done\n";
        $out .= "out:\n";
        $out .= "  call void @__mir_out_note()\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        // Non-zero while an ob_start() handler is running. php DISCARDS whatever
        // a handler echoes — it does not forward it downstream, and it does not
        // fold it back into the buffer being handled (verified against the
        // oracle: a handler echoing "[side]" contributes nothing, at any nesting
        // depth). So this is a hard drop at the funnel's door, not a routing
        // decision like @__mir_ob_inuse below it.
        $out .= "@__mir_ob_incb = linkonce_odr global i64 0\n";

        // Innermost buffer accepting bytes, or 0 for "write to stdout".
        $out .= "\ndefine i64 @__mir_ob_target() {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %any = icmp sgt i64 %d, 0\n";
        $out .= "  br i1 %any, label %loop, label %none\n";
        $out .= "none:\n  ret i64 0\n";
        $out .= "loop:\n";
        $out .= "  %i = phi i64 [ %d, %entry ], [ %i1, %next ]\n";
        $out .= "  %idx = sub i64 %i, 1\n";
        $out .= '  %up = getelementptr inbounds ' . $arrI
              . ", ptr @__mir_ob_inuse, i64 0, i64 %idx\n";
        $out .= "  %u = load i64, ptr %up\n";
        $out .= "  %busy = icmp ne i64 %u, 0\n";
        $out .= "  br i1 %busy, label %next, label %found\n";
        $out .= "found:\n  ret i64 %i\n";
        $out .= "next:\n";
        $out .= "  %i1 = sub i64 %i, 1\n";
        $out .= "  %more = icmp sgt i64 %i1, 0\n";
        $out .= "  br i1 %more, label %loop, label %none\n";
        $out .= "}\n";

        // Append %n bytes at %d onto the level accumulator %s, returning the
        // (possibly new) accumulator. Same amortized in-place/grow shape as
        // {@see RuntimeLibrary::strAppend}, but it takes a (data, len) pair
        // rather than a headered chunk — so it is binary-safe by construction,
        // never reading a NUL as an end — and tolerates a null accumulator,
        // which is what an untouched level holds.
        $out .= "\ndefine ptr @__mir_ob_append(ptr %s, ptr %d, i64 %n) {\n";
        $out .= "entry:\n";
        $out .= "  %fresh = icmp eq ptr %s, null\n";
        $out .= "  br i1 %fresh, label %new, label %have\n";
        $out .= "new:\n";
        $out .= "  %fdbl = shl i64 %n, 1\n";
        $out .= "  %fcap = add i64 %fdbl, 1\n";
        $out .= "  %fbuf = call ptr @__mir_str_alloc(i64 %fcap)\n";
        $out .= "  call ptr @memcpy(ptr %fbuf, ptr %d, i64 %n)\n";
        $out .= "  %fnul = getelementptr inbounds i8, ptr %fbuf, i64 %n\n";
        $out .= "  store i8 0, ptr %fnul\n";
        $out .= "  call void @__mir_str_set_len(ptr %fbuf, i64 %n)\n";
        $out .= "  ret ptr %fbuf\n";
        $out .= "have:\n";
        // Sole ownership? rc@-8 == 1. A live ob_get_contents() borrow makes this
        // 2, which forces the copy path — that is what keeps the returned string
        // from mutating under the caller.
        $out .= "  %rcp = getelementptr i8, ptr %s, i64 -8\n";
        $out .= "  %rc = load i64, ptr %rcp\n";
        $out .= "  %sole = icmp eq i64 %rc, 1\n";
        $out .= "  br i1 %sole, label %chkcap, label %grow\n";
        $out .= "chkcap:\n";
        $out .= "  %la = call i64 @__mir_strlen(ptr %s)\n";
        $out .= "  %need = add i64 %la, %n\n";
        $out .= "  %capp = getelementptr i8, ptr %s, i64 -24\n";
        $out .= "  %cap = load i64, ptr %capp\n";
        $out .= "  %fits = icmp slt i64 %need, %cap\n";  // need + NUL <= cap
        $out .= "  br i1 %fits, label %inplace, label %grow\n";
        $out .= "inplace:\n";
        $out .= "  %dst = getelementptr inbounds i8, ptr %s, i64 %la\n";
        $out .= "  call ptr @memcpy(ptr %dst, ptr %d, i64 %n)\n";
        $out .= "  %inul = getelementptr inbounds i8, ptr %s, i64 %need\n";
        $out .= "  store i8 0, ptr %inul\n";
        $out .= "  call void @__mir_str_set_len(ptr %s, i64 %need)\n";
        $out .= "  ret ptr %s\n";
        $out .= "grow:\n";
        $out .= "  %la2 = call i64 @__mir_strlen(ptr %s)\n";
        $out .= "  %sum = add i64 %la2, %n\n";
        $out .= "  %dbl = shl i64 %sum, 1\n";           // over-allocate ~2×
        $out .= "  %ncap = add i64 %dbl, 1\n";
        $out .= "  %buf = call ptr @__mir_str_alloc(i64 %ncap)\n";
        $out .= "  call ptr @memcpy(ptr %buf, ptr %s, i64 %la2)\n";
        $out .= "  %dst2 = getelementptr inbounds i8, ptr %buf, i64 %la2\n";
        $out .= "  call ptr @memcpy(ptr %dst2, ptr %d, i64 %n)\n";
        $out .= "  %gnul = getelementptr inbounds i8, ptr %buf, i64 %sum\n";
        $out .= "  store i8 0, ptr %gnul\n";
        $out .= "  call void @__mir_str_set_len(ptr %buf, i64 %sum)\n";
        $out .= "  call void @__mir_rc_release_s(ptr %s)\n";
        $out .= "  ret ptr %buf\n";
        $out .= "}\n";

        // THE choke point.
        $out .= "\ndefine void @__mir_out_write(ptr %d, i64 %n) {\n";
        $out .= "entry:\n";
        $out .= "  %empty = icmp sle i64 %n, 0\n";
        $out .= "  br i1 %empty, label %done, label %live\n";
        $out .= "live:\n";
        $out .= "  %cb = load i64, ptr @__mir_ob_incb\n";
        $out .= "  %incb = icmp ne i64 %cb, 0\n";
        $out .= "  br i1 %incb, label %done, label %go\n";
        $out .= "go:\n";
        $out .= "  %lvl = call i64 @__mir_ob_target()\n";
        $out .= "  %buffered = icmp sgt i64 %lvl, 0\n";
        $out .= "  br i1 %buffered, label %buf, label %std\n";
        $out .= "std:\n";
        // Once stdout is gone there is nothing to write to and nothing to
        // report: the ending below has already been decided, and the atexit
        // handlers running into this arm must fall straight through.
        $out .= "  %deadw = load i64, ptr @__mir_out_dead\n";
        $out .= "  %isdead = icmp ne i64 %deadw, 0\n";
        $out .= "  br i1 %isdead, label %done, label %stdgo\n";
        $out .= "stdgo:\n";
        // One stdio stream for every producer, so ordering between echo, printf
        // and a user fwrite(STDOUT, …) is the stream's problem, not ours.
        $out .= "  %f = call ptr @manticore_stdout()\n";
        $out .= "  call i64 @fwrite(ptr %d, i64 1, i64 %n, ptr %f)\n";
        $out .= "  call void @__mir_out_note()\n";
        $out .= "  br label %chkerr\n";
        // A reader that walked away — `prog | head` — is a FAILED WRITE here
        // and not a signal: SIGPIPE is ignored for the whole program, as php's
        // CLI ignores it ({@see EmitLlvmModule}), so nothing else would ever
        // notice. php's `sapi_cli_ub_write` treats it as an aborted connection
        // and bails out of the script with status 255, which is `exit(255)`
        // down to the detail that the shutdown functions still run and a
        // `finally` does not. The error flag is STICKY, so checking it after
        // the write (and after the implicit flush, which is where a buffered
        // stream actually meets the pipe) catches it wherever it surfaced.
        $out .= "chkerr:\n";
        $out .= "  %ferr = call i32 @ferror(ptr %f)\n";
        $out .= "  %broke = icmp ne i32 %ferr, 0\n";
        $out .= "  br i1 %broke, label %died, label %done\n";
        $out .= "died:\n";
        $out .= "  store i64 1, ptr @__mir_out_dead\n";
        $out .= "  call void @exit(i32 255)\n";
        $out .= "  unreachable\n";
        $out .= "buf:\n";
        $out .= "  %bidx = sub i64 %lvl, 1\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %bidx\n";
        $out .= "  %cur = load ptr, ptr %sp\n";
        $out .= "  %new = call ptr @__mir_ob_append(ptr %cur, ptr %d, i64 %n)\n";
        $out .= "  store ptr %new, ptr %sp\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // A headered string, whole. Binary-safe: len@-16, never a NUL scan —
        // `printf("%s")` truncated a string holding an image or a protocol frame
        // at its first zero byte, and the tagged echo helper did exactly that.
        $out .= "\ndefine void @__mir_out_str(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %z = icmp eq ptr %s, null\n";
        $out .= "  br i1 %z, label %done, label %go\n";
        $out .= "go:\n";
        $out .= "  %n = call i64 @__mir_strlen(ptr %s)\n";
        $out .= "  call void @__mir_out_write(ptr %s, i64 %n)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // Decimal, via the same digit loop a concat uses: no printf format
        // parse, no allocation, and an entry-block alloca that costs nothing.
        $out .= "\ndefine void @__mir_out_int(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %buf = alloca [24 x i8], align 8\n";
        $out .= "  %n = call i64 @__mir_int_len(i64 %v)\n";
        $out .= "  call void @__mir_int_fmt(ptr %buf, i64 0, i64 %v)\n";
        $out .= "  call void @__mir_out_write(ptr %buf, i64 %n)\n";
        $out .= "  ret void\n}\n";

        // PHP `echo` of a bool prints "1" for true and nothing for false.
        $out .= "\ndefine void @__mir_out_bool(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %nz = icmp ne i64 %v, 0\n";
        $out .= "  br i1 %nz, label %yes, label %done\n";
        $out .= "yes:\n";
        $out .= "  call void @__mir_out_write(ptr @.str.one, i64 1)\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        // Via __mir_float_to_str, not "%.14g": PHP's echo scientific form is
        // "1.0E+20", which C's %g does not produce.
        $out .= "\ndefine void @__mir_out_float(double %d) {\n";
        $out .= "entry:\n";
        $out .= "  %s = call ptr @__mir_float_to_str(double %d)\n";
        $out .= "  call void @__mir_out_str(ptr %s)\n";
        $out .= "  call void @__mir_rc_release_s(ptr %s)\n";
        $out .= "  ret void\n}\n";

        // fflush(stdout), NOT fflush(NULL): draining every stream would also
        // push a user's half-written file buffers, which `flush()` does not mean.
        $out .= "\ndefine void @__mir_out_flush() {\n";
        $out .= "entry:\n";
        $out .= "  store i64 0, ptr @__mir_out_dirty\n";
        $out .= "  %f = call ptr @manticore_stdout()\n";
        $out .= "  call i32 @fflush(ptr %f)\n";
        $out .= "  ret void\n}\n";

        return $out . $this->obApiRuntime();
    }

    /**
     * The `ob_*` accessors — the seam between the C-level byte stack above and
     * `prelude/ob.php`, which owns the handler callables (a callable cannot
     * cross the stdlib.o boundary, so the split is forced: bytes here, handlers
     * there, and nothing but an integer depth shared between them).
     *
     * Emitted with the funnel rather than on their own demand: they are a few
     * dozen instructions, and a separate gate would be one more way for a
     * module to carry the state without the accessors that maintain it.
     */
    private function obApiRuntime(): string
    {
        $n    = (string)\Compile\MemoryAbi::OB_MAX_LEVELS;
        $arrP = '[' . $n . ' x ptr]';
        $arrI = '[' . $n . ' x i64]';

        $out  = "\ndefine i64 @__mir_ob_level() {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  ret i64 %d\n}\n";

        // 0 answers "refused" — ob_start() reports false rather than smashing
        // past the end of a linkonce_odr array whose extent is an ABI fact.
        $out .= "\ndefine i64 @__mir_ob_push() {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= '  %full = icmp sge i64 %d, ' . $n . "\n";
        $out .= "  br i1 %full, label %no, label %ok\n";
        $out .= "no:\n  ret i64 0\n";
        $out .= "ok:\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %d\n";
        $out .= "  store ptr null, ptr %sp\n";
        $out .= '  %up = getelementptr inbounds ' . $arrI
              . ", ptr @__mir_ob_inuse, i64 0, i64 %d\n";
        $out .= "  store i64 0, ptr %up\n";
        $out .= "  %d1 = add i64 %d, 1\n";
        $out .= "  store i64 %d1, ptr @__mir_ob_depth\n";
        $out .= "  ret i64 %d1\n}\n";

        // Releases whatever the level still holds, so a pop without a take
        // cannot leak. ob_get_clean()'s take has already nulled the slot.
        $out .= "\ndefine i64 @__mir_ob_pop() {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %none = icmp sle i64 %d, 0\n";
        $out .= "  br i1 %none, label %no, label %ok\n";
        $out .= "no:\n  ret i64 0\n";
        $out .= "ok:\n";
        $out .= "  %idx = sub i64 %d, 1\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %idx\n";
        $out .= "  %cur = load ptr, ptr %sp\n";
        $out .= "  %held = icmp ne ptr %cur, null\n";
        $out .= "  br i1 %held, label %drop, label %fin\n";
        $out .= "drop:\n";
        $out .= "  call void @__mir_rc_release_s(ptr %cur)\n";
        $out .= "  br label %fin\n";
        $out .= "fin:\n";
        $out .= "  store ptr null, ptr %sp\n";
        $out .= '  %up = getelementptr inbounds ' . $arrI
              . ", ptr @__mir_ob_inuse, i64 0, i64 %idx\n";
        $out .= "  store i64 0, ptr %up\n";
        $out .= "  store i64 %idx, ptr @__mir_ob_depth\n";
        $out .= "  ret i64 %idx\n}\n";

        // Levels are 1-based on the PHP side, matching ob_get_level().
        $out .= "\ndefine i64 @__mir_ob_len(i64 %l) {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %lo = icmp slt i64 %l, 1\n";
        $out .= "  %hi = icmp sgt i64 %l, %d\n";
        $out .= "  %bad = or i1 %lo, %hi\n";
        $out .= "  br i1 %bad, label %no, label %ok\n";
        $out .= "no:\n  ret i64 0\n";
        $out .= "ok:\n";
        $out .= "  %idx = sub i64 %l, 1\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %idx\n";
        $out .= "  %cur = load ptr, ptr %sp\n";
        $out .= "  %z = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %z, label %no, label %have\n";
        $out .= "have:\n";
        $out .= "  %n = call i64 @__mir_strlen(ptr %cur)\n";
        $out .= "  ret i64 %n\n}\n";

        // A BORROW: the caller gets a +1, which also forces the next append off
        // the in-place path (rc != 1), so the string it is holding cannot change
        // under it. That is ob_get_contents(), and it is why peek retains.
        $out .= "\ndefine ptr @__mir_ob_peek(i64 %l) {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %lo = icmp slt i64 %l, 1\n";
        $out .= "  %hi = icmp sgt i64 %l, %d\n";
        $out .= "  %bad = or i1 %lo, %hi\n";
        $out .= "  br i1 %bad, label %empty, label %ok\n";
        $out .= "empty:\n";
        $out .= '  ret ptr ' . $this->strSymBytes('@.cstr.empty') . "\n";
        $out .= "ok:\n";
        $out .= "  %idx = sub i64 %l, 1\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %idx\n";
        $out .= "  %cur = load ptr, ptr %sp\n";
        $out .= "  %z = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %z, label %empty, label %have\n";
        $out .= "have:\n";
        $out .= "  call void @__mir_rc_retain_str(ptr %cur)\n";
        $out .= "  ret ptr %cur\n}\n";

        // A MOVE: the level is emptied and the caller owns the string outright,
        // so ob_get_clean() costs no copy at all.
        $out .= "\ndefine ptr @__mir_ob_take(i64 %l) {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %lo = icmp slt i64 %l, 1\n";
        $out .= "  %hi = icmp sgt i64 %l, %d\n";
        $out .= "  %bad = or i1 %lo, %hi\n";
        $out .= "  br i1 %bad, label %empty, label %ok\n";
        $out .= "empty:\n";
        $out .= '  ret ptr ' . $this->strSymBytes('@.cstr.empty') . "\n";
        $out .= "ok:\n";
        $out .= "  %idx = sub i64 %l, 1\n";
        $out .= '  %sp = getelementptr inbounds ' . $arrP
              . ", ptr @__mir_ob_stack, i64 0, i64 %idx\n";
        $out .= "  %cur = load ptr, ptr %sp\n";
        $out .= "  store ptr null, ptr %sp\n";
        $out .= "  %z = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %z, label %empty, label %have\n";
        $out .= "have:\n";
        $out .= "  ret ptr %cur\n}\n";

        $out .= "\ndefine void @__mir_ob_clean(i64 %l) {\n";
        $out .= "entry:\n";
        $out .= "  %s = call ptr @__mir_ob_take(i64 %l)\n";
        // take() answers the immortal empty sentinel for an empty level; its rc
        // is -1, and release skips an immortal, so this needs no extra guard.
        $out .= "  call void @__mir_rc_release_s(ptr %s)\n";
        $out .= "  ret void\n}\n";

        // `_set_` in the name, not just `@__mir_ob_inuse`: LLVM has ONE global
        // namespace for values, so a function may not share a symbol with the
        // global it writes. Same for the implicit-flush flag below.
        $out .= "\ndefine void @__mir_ob_set_inuse(i64 %l, i64 %f) {\n";
        $out .= "entry:\n";
        $out .= "  %d = load i64, ptr @__mir_ob_depth\n";
        $out .= "  %lo = icmp slt i64 %l, 1\n";
        $out .= "  %hi = icmp sgt i64 %l, %d\n";
        $out .= "  %bad = or i1 %lo, %hi\n";
        $out .= "  br i1 %bad, label %done, label %ok\n";
        $out .= "ok:\n";
        $out .= "  %idx = sub i64 %l, 1\n";
        $out .= '  %up = getelementptr inbounds ' . $arrI
              . ", ptr @__mir_ob_inuse, i64 0, i64 %idx\n";
        $out .= "  store i64 %f, ptr %up\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";

        $out .= "\ndefine void @__mir_ob_set_implicit(i64 %f) {\n";
        $out .= "entry:\n";
        $out .= "  store i64 %f, ptr @__mir_ob_implicit\n";
        $out .= "  ret void\n}\n";

        $out .= "\ndefine void @__mir_ob_set_incb(i64 %f) {\n";
        $out .= "entry:\n";
        $out .= "  store i64 %f, ptr @__mir_ob_incb\n";
        $out .= "  ret void\n}\n";

        return $out;
    }

    private function concatRuntime(): string
    {
        $out = $this->concatImpl('@__mir_concat', '@__mir_str_alloc');
        if ($this->rt->needsArena) {
            $out .= $this->concatImpl('@__mir_concat_arena', '@__mir_str_alloc_arena');
        }
        if ($this->rt->needsStrAppend) {
            $out .= $this->lib->strAppend();
        }
        return $out;
    }

    private function concatImpl(string $name, string $alloc): string
    {
        $out  = "\ndefine ptr " . $name . "(ptr %ina, ptr %inb) {\n";
        $out .= "entry:\n";
        // A null `?string` operand (ptr 0) concatenates as "" (PHP), not a
        // strlen/memcpy of null → map 0 to the empty C-string.
        $out .= "  %anull = icmp eq ptr %ina, null\n";
        $out .= "  %a = select i1 %anull, ptr " . $this->strSymBytes('@.cstr.empty') . ", ptr %ina\n";
        $out .= "  %bnull = icmp eq ptr %inb, null\n";
        $out .= "  %b = select i1 %bnull, ptr " . $this->strSymBytes('@.cstr.empty') . ", ptr %inb\n";
        // Operand lengths via __mir_strlen: O(1) len@-16 for a headered string
        // (binary-safe — an embedded NUL keeps its true length), with a libc
        // strlen fallback for a not-yet-headered raw operand. The result buffer
        // gets a correct len from str_alloc; the +1 memcpy copies the trailing
        // NUL the headered string already carries at content[len].
        $out .= "  %la = call i64 @__mir_strlen(ptr %a)\n";
        $out .= "  %lb = call i64 @__mir_strlen(ptr %b)\n";
        $out .= "  %sum = add i64 %la, %lb\n";
        $out .= "  %sz = add i64 %sum, 1\n";
        $out .= "  %buf = call ptr " . $alloc . "(i64 %sz)\n";
        $out .= "  call ptr @memcpy(ptr %buf, ptr %a, i64 %la)\n";
        $out .= "  %dst2 = getelementptr inbounds i8, ptr %buf, i64 %la\n";
        $out .= "  %lb1 = add i64 %lb, 1\n";
        $out .= "  call ptr @memcpy(ptr %dst2, ptr %b, i64 %lb1)\n";
        $out .= "  ret ptr %buf\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * Hand-emitted string builtins (substr / str_repeat / strtolower /
     * strtoupper / strpos), each gated by its flag. Loops use phi
     * nodes (no allocas). The libc deps (strlen / memcpy / malloc /
     * strstr) are registered into $libcExtra at the call site.
     */
    private function stringBuiltinRuntime(): string
    {
        $out = '';
        if ($this->rt->needsSubstr) {
            // PHP/Zend substr() normalization, branchless (all `select`):
            //   n = strlen(s)
            //   start = start<0 ? max(0, n+start) : min(start, n)
            //   end = !haveLen ? n
            //       : len<0 ? max(start, n+len) : min(n, start+len)
            //   rlen = end - start  (always >= 0)
            $out .= "\ndefine ptr @__mir_substr(ptr %s, i64 %start, i64 %len, i64 %haveLen) {\n";
            $out .= "entry:\n";
            $out .= "  %n = call i64 @__mir_strlen(ptr %s)\n";
            $out .= "  %sneg = icmp slt i64 %start, 0\n";
            $out .= "  %splusn = add i64 %start, %n\n";
            $out .= "  %s0 = select i1 %sneg, i64 %splusn, i64 %start\n";
            $out .= "  %slo = icmp slt i64 %s0, 0\n";
            $out .= "  %s1 = select i1 %slo, i64 0, i64 %s0\n";
            $out .= "  %shi = icmp sgt i64 %s1, %n\n";
            $out .= "  %start2 = select i1 %shi, i64 %n, i64 %s1\n";
            $out .= "  %lneg = icmp slt i64 %len, 0\n";
            $out .= "  %endNeg = add i64 %n, %len\n";
            $out .= "  %enLo = icmp slt i64 %endNeg, %start2\n";
            $out .= "  %endNeg2 = select i1 %enLo, i64 %start2, i64 %endNeg\n";
            // against the room left, not `start + len > n`: a PHP_INT_MAX length overflows the sum
            $out .= "  %room = sub i64 %n, %start2\n";
            $out .= "  %endPos = add i64 %start2, %len\n";
            $out .= "  %epHi = icmp sgt i64 %len, %room\n";
            $out .= "  %endPos2 = select i1 %epHi, i64 %n, i64 %endPos\n";
            $out .= "  %endHave = select i1 %lneg, i64 %endNeg2, i64 %endPos2\n";
            $out .= "  %have = icmp ne i64 %haveLen, 0\n";
            $out .= "  %end = select i1 %have, i64 %endHave, i64 %n\n";
            $out .= "  %rlen = sub i64 %end, %start2\n";
            $out .= "  %src = getelementptr inbounds i8, ptr %s, i64 %start2\n";
            $out .= "  %sz = add i64 %rlen, 1\n";
            $out .= "  %buf = call ptr @__mir_str_alloc(i64 %sz)\n";
            $out .= "  call ptr @memcpy(ptr %buf, ptr %src, i64 %rlen)\n";
            $out .= "  %nul = getelementptr inbounds i8, ptr %buf, i64 %rlen\n";
            $out .= "  store i8 0, ptr %nul\n";
            $out .= "  ret ptr %buf\n";
            $out .= "}\n";
        }
        if ($this->rt->needsStrRepeat) {
            $out .= "\ndefine ptr @__mir_str_repeat(ptr %s, i64 %n) {\n";
            $out .= "entry:\n";
            $out .= "  %slen = call i64 @__mir_strlen(ptr %s)\n";
            $out .= "  %total = mul i64 %slen, %n\n";
            $out .= "  %sz = add i64 %total, 1\n";
            $out .= "  %buf = call ptr @__mir_str_alloc(i64 %sz)\n";
            $out .= "  %empty = icmp eq i64 %total, 0\n";
            $out .= "  br i1 %empty, label %fin, label %first\n";
            $out .= "first:\n";
            $out .= "  call ptr @memcpy(ptr %buf, ptr %s, i64 %slen)\n";
            $out .= "  br label %loop\n";
            // Doubling: the filled prefix is copied onto its own end, so n
            // repetitions cost log2(n) memcpy calls instead of n.
            $out .= "loop:\n";
            $out .= "  %f = phi i64 [%slen, %first], [%f2, %body]\n";
            $out .= "  %done = icmp uge i64 %f, %total\n";
            $out .= "  br i1 %done, label %fin, label %body\n";
            $out .= "body:\n";
            $out .= "  %rem = sub i64 %total, %f\n";
            $out .= "  %lt = icmp ult i64 %f, %rem\n";
            $out .= "  %chunk = select i1 %lt, i64 %f, i64 %rem\n";
            $out .= "  %dst = getelementptr inbounds i8, ptr %buf, i64 %f\n";
            $out .= "  call ptr @memcpy(ptr %dst, ptr %buf, i64 %chunk)\n";
            $out .= "  %f2 = add i64 %f, %chunk\n";
            $out .= "  br label %loop\n";
            $out .= "fin:\n";
            $out .= "  %np = getelementptr inbounds i8, ptr %buf, i64 %total\n";
            $out .= "  store i8 0, ptr %np\n";
            $out .= "  ret ptr %buf\n";
            $out .= "}\n";
        }
        if ($this->rt->needsStrBitop) { $out .= $this->lib->strBitop(); }
        if ($this->rt->needsCellBitop) { $out .= $this->lib->cellBitop(); }
        if ($this->rt->needsIpow) { $out .= $this->lib->ipow(); }
        if ($this->rt->needsBuf) { $out .= $this->lib->nbuf(); }
        if ($this->rt->needsHmap) { $out .= $this->lib->hmap(); }
        if ($this->rt->needsStrtolower) { $out .= $this->lib->caseConv('__mir_strtolower', 65, 90, 32); }
        if ($this->rt->needsStrtoupper) { $out .= $this->lib->caseConv('__mir_strtoupper', 97, 122, -32); }
        if ($this->rt->needsStrrev) { $out .= $this->lib->strrev(); }
        if ($this->rt->needsAddslashes) { $out .= $this->lib->addslashes(); }
        if ($this->rt->needsCodec) { $out .= $this->lib->codec(); }
        if ($this->rt->needsUrlCodec) { $out .= $this->lib->urlCodec(); }
        if ($this->rt->needsJsonEscape) { $out .= $this->lib->jsonEscape(); }
        if ($this->rt->needsRyu) { $out .= $this->lib->ryuMsp(); }
        if ($this->rt->needsJsonEnc) { $out .= $this->lib->jsonEnc(); }
        if ($this->rt->needsSerEnc) { $out .= $this->lib->serEnc(); }
        if ($this->rt->needsUnserDec) { $out .= $this->lib->unserDec(); }
        if ($this->rt->needsJsonEnc || $this->rt->needsJsonDec) { $out .= $this->lib->jsonUtf8(); }
        if ($this->rt->needsJsonEnc || $this->rt->needsJsonSer) { $out .= $this->lib->jsonSer(); }
        if ($this->rt->needsJsonDec) {
            // stdClass's layout is a constant of the compiler (it declares no
            // properties), so the emitted text is identical in every module and
            // the linkonce_odr coalescing stays sound. Absent — a library `.o`
            // carries no classes — the decoder keeps answering assoc arrays.
            $std = $this->classes['stdClass'] ?? null;
            $out .= $this->lib->jsonDec(
                $std === null ? 0 : $std->instanceSize(),
                $std === null ? 16 : $std->bagOffset(),
                $this->lib->descSlotValue($std),
            );
        }
        if ($this->rt->needsStrReplaceOne) { $out .= $this->lib->strReplaceOne(); }
        if ($this->rt->needsStrFind || $this->rt->needsStrReplaceOne) { $out .= $this->lib->strFind(); }
        if ($this->rt->needsStrCase) { $out .= $this->lib->strCaseFind(); $out .= $this->lib->strReplaceOne(true); }
        if ($this->rt->needsStrpos) {
            // Zend-faithful `int|false`: hit → NaN-boxed int(offset),
            // miss → NaN-boxed bool(false). Callers read the tag.
            // strpos($h, $n, $off): search from byte offset $off (PHP-faithful —
            // a negative offset counts from the end; an offset past the end
            // misses). The returned position is relative to the ORIGINAL $h.
            // Result is NaN-boxed: hit → int cell, miss → `false` cell.
            // BINARY-SAFE, like __mir_strcspn: both lengths come from the string
            // header (len@-16 via __mir_strlen), and the scan is memchr+memcmp.
            // strlen+strstr made a NUL-bearing argument unfindable — a haystack
            // truncated at its first NUL, and a needle CONTAINING one read as
            // empty. serialize's mangled property keys ("\0*\0prop") are exactly
            // that, and demangling them silently found nothing — and so is
            // `substr_count($cell, "\0")`, which symfony's Table uses to correct
            // multi-byte padding: it answered strlen($cell)+1, every cell's pad
            // width collapsed, and the table rendered unpadded.
            $out .= "\ndefine i64 @__mir_strpos(ptr %h, ptr %n, i64 %off) {\n";
            $out .= "entry:\n";
            $out .= "  %hlen = call i64 @__mir_strlen(ptr %h)\n";
            $out .= "  %nlen = call i64 @__mir_strlen(ptr %n)\n";
            $out .= "  %isneg = icmp slt i64 %off, 0\n";
            $out .= "  %fromend = add i64 %hlen, %off\n";
            $out .= "  %off1 = select i1 %isneg, i64 %fromend, i64 %off\n";
            $out .= "  %neg2 = icmp slt i64 %off1, 0\n";
            $out .= "  %off2 = select i1 %neg2, i64 0, i64 %off1\n";
            $out .= "  %toobig = icmp sgt i64 %off2, %hlen\n";
            $out .= "  br i1 %toobig, label %miss, label %chk0\n";
            // php 8: an EMPTY needle matches at the offset itself.
            $out .= "chk0:\n";
            $out .= "  %isempty = icmp eq i64 %nlen, 0\n";
            $out .= "  br i1 %isempty, label %hitoff, label %setup\n";
            $out .= "setup:\n";
            $out .= "  %last = sub i64 %hlen, %nlen\n";
            $out .= "  %fits = icmp sle i64 %off2, %last\n";
            $out .= "  %n0 = load i8, ptr %n\n";
            $out .= "  %n0i = zext i8 %n0 to i32\n";
            $out .= "  br i1 %fits, label %loop, label %miss\n";
            $out .= "loop:\n";
            $out .= "  %cur = phi i64 [ %off2, %setup ], [ %next, %again ]\n";
            $out .= "  %win = sub i64 %last, %cur\n";
            $out .= "  %win1 = add i64 %win, 1\n";
            $out .= "  %hc = getelementptr i8, ptr %h, i64 %cur\n";
            $out .= "  %p = call ptr @memchr(ptr %hc, i32 %n0i, i64 %win1)\n";
            $out .= "  %isnull = icmp eq ptr %p, null\n";
            $out .= "  br i1 %isnull, label %miss, label %cand\n";
            $out .= "cand:\n";
            $out .= "  %hi = ptrtoint ptr %h to i64\n";
            $out .= "  %pi = ptrtoint ptr %p to i64\n";
            $out .= "  %idx = sub i64 %pi, %hi\n";
            $out .= "  %c = call i32 @memcmp(ptr %p, ptr %n, i64 %nlen)\n";
            $out .= "  %eq = icmp eq i32 %c, 0\n";
            $out .= "  br i1 %eq, label %hit, label %again\n";
            $out .= "again:\n";
            $out .= "  %next = add i64 %idx, 1\n";
            $out .= "  %more = icmp sle i64 %next, %last\n";
            $out .= "  br i1 %more, label %loop, label %miss\n";
            $out .= "hit:\n";
            $out .= "  %dm = and i64 %idx, 281474976710655\n";
            $out .= "  %db = or i64 %dm, -4222124650659840\n";
            $out .= "  ret i64 %db\n";
            $out .= "hitoff:\n";
            $out .= "  %om = and i64 %off2, 281474976710655\n";
            $out .= "  %ob = or i64 %om, -4222124650659840\n";
            $out .= "  ret i64 %ob\n";
            $out .= "miss:\n";
            $out .= "  ret i64 -3940649673949184\n";
            $out .= "}\n";
        }
        if ($this->rt->needsStrtrBytes) { $out .= $this->lib->strtrBytes(); }
        if ($this->rt->needsStrcspn) {
            // strcspn($s, $chars, $off, $len): bytes from $off before the first
            // byte that IS in $chars (the whole span if none is). Binary-safe —
            // the scan is bounded by len@-16, never by a NUL, so it cannot
            // overshoot into the rest of the buffer (a `strstr`-style chain of
            // per-char searches can, and that is quadratic on a big document).
            //
            // A 256-bit membership bitmap (4 × i64 on the stack) makes the scan
            // O(span) for ANY charlist size, so the cost never depends on which
            // charlist byte happens to occur first. A single-byte charlist takes
            // the memchr fast path (SIMD in libc).
            $out .= "\ndefine i64 @__mir_strcspn(ptr %s, ptr %cs, i64 %off, i64 %len, i64 %haveLen) {\n";
            $out .= "entry:\n";
            $out .= "  %n = call i64 @__mir_strlen(ptr %s)\n";
            // PHP offset normalization: negative counts from the end, then clamp.
            $out .= "  %oneg = icmp slt i64 %off, 0\n";
            $out .= "  %ofe = add i64 %n, %off\n";
            $out .= "  %ofelt = icmp slt i64 %ofe, 0\n";
            $out .= "  %ofe0 = select i1 %ofelt, i64 0, i64 %ofe\n";
            $out .= "  %ogt = icmp sgt i64 %off, %n\n";
            $out .= "  %ocl = select i1 %ogt, i64 %n, i64 %off\n";
            $out .= "  %o = select i1 %oneg, i64 %ofe0, i64 %ocl\n";
            $out .= "  %avail = sub i64 %n, %o\n";
            // Optional length: negative stops that many bytes from the end.
            $out .= "  %lneg = icmp slt i64 %len, 0\n";
            $out .= "  %lfe = add i64 %avail, %len\n";
            $out .= "  %lfelt = icmp slt i64 %lfe, 0\n";
            $out .= "  %lfe0 = select i1 %lfelt, i64 0, i64 %lfe\n";
            $out .= "  %lgt = icmp sgt i64 %len, %avail\n";
            $out .= "  %lcl = select i1 %lgt, i64 %avail, i64 %len\n";
            $out .= "  %lsel = select i1 %lneg, i64 %lfe0, i64 %lcl\n";
            $out .= "  %hl = icmp ne i64 %haveLen, 0\n";
            $out .= "  %lim = select i1 %hl, i64 %lsel, i64 %avail\n";
            $out .= "  %p = getelementptr inbounds i8, ptr %s, i64 %o\n";
            $out .= "  %cl = call i64 @__mir_strlen(ptr %cs)\n";
            $out .= "  %empty = icmp eq i64 %cl, 0\n";
            $out .= "  br i1 %empty, label %none, label %chk1\n";
            $out .= "chk1:\n";
            $out .= "  %one = icmp eq i64 %cl, 1\n";
            $out .= "  br i1 %one, label %single, label %bitmap\n";
            $out .= "single:\n";
            $out .= "  %c0 = load i8, ptr %cs\n";
            $out .= "  %c0i = zext i8 %c0 to i32\n";
            $out .= "  %hit = call ptr @memchr(ptr %p, i32 %c0i, i64 %lim)\n";
            $out .= "  %miss = icmp eq ptr %hit, null\n";
            $out .= "  br i1 %miss, label %none, label %found\n";
            $out .= "found:\n";
            $out .= "  %hi = ptrtoint ptr %hit to i64\n";
            $out .= "  %pi = ptrtoint ptr %p to i64\n";
            $out .= "  %d = sub i64 %hi, %pi\n";
            $out .= "  ret i64 %d\n";
            // Build the bitmap: 4 i64 words, bit (b & 63) of word (b >> 6).
            $out .= "bitmap:\n";
            $out .= "  %bm = alloca [4 x i64]\n";
            // Four explicit stores, not a memset call — the bitmap is rebuilt on
            // every call and a libc memset of 32 bytes showed up in the profile.
            $out .= "  %bm0 = getelementptr inbounds i64, ptr %bm, i64 0\n";
            $out .= "  store i64 0, ptr %bm0\n";
            $out .= "  %bm1 = getelementptr inbounds i64, ptr %bm, i64 1\n";
            $out .= "  store i64 0, ptr %bm1\n";
            $out .= "  %bm2 = getelementptr inbounds i64, ptr %bm, i64 2\n";
            $out .= "  store i64 0, ptr %bm2\n";
            $out .= "  %bm3 = getelementptr inbounds i64, ptr %bm, i64 3\n";
            $out .= "  store i64 0, ptr %bm3\n";
            $out .= "  br label %bloop\n";
            $out .= "bloop:\n";
            $out .= "  %bi = phi i64 [ 0, %bitmap ], [ %bi1, %bbody ]\n";
            $out .= "  %bmore = icmp slt i64 %bi, %cl\n";
            $out .= "  br i1 %bmore, label %bbody, label %scan\n";
            $out .= "bbody:\n";
            $out .= "  %bcp = getelementptr inbounds i8, ptr %cs, i64 %bi\n";
            $out .= "  %bc = load i8, ptr %bcp\n";
            $out .= "  %bv = zext i8 %bc to i64\n";
            $out .= "  %bw = lshr i64 %bv, 6\n";
            $out .= "  %bb = and i64 %bv, 63\n";
            $out .= "  %bit = shl i64 1, %bb\n";
            $out .= "  %bwp = getelementptr inbounds i64, ptr %bm, i64 %bw\n";
            $out .= "  %bold = load i64, ptr %bwp\n";
            $out .= "  %bnew = or i64 %bold, %bit\n";
            $out .= "  store i64 %bnew, ptr %bwp\n";
            $out .= "  %bi1 = add i64 %bi, 1\n";
            $out .= "  br label %bloop\n";
            $out .= "scan:\n";
            $out .= "  %si = phi i64 [ 0, %bloop ], [ %si1, %snext ]\n";
            $out .= "  %smore = icmp slt i64 %si, %lim\n";
            $out .= "  br i1 %smore, label %sbody, label %none\n";
            $out .= "sbody:\n";
            $out .= "  %scp = getelementptr inbounds i8, ptr %p, i64 %si\n";
            $out .= "  %sc = load i8, ptr %scp\n";
            $out .= "  %sv = zext i8 %sc to i64\n";
            $out .= "  %sw = lshr i64 %sv, 6\n";
            $out .= "  %sb = and i64 %sv, 63\n";
            $out .= "  %sbit = shl i64 1, %sb\n";
            $out .= "  %swp = getelementptr inbounds i64, ptr %bm, i64 %sw\n";
            $out .= "  %sword = load i64, ptr %swp\n";
            $out .= "  %stest = and i64 %sword, %sbit\n";
            $out .= "  %sin = icmp ne i64 %stest, 0\n";
            $out .= "  br i1 %sin, label %sstop, label %snext\n";
            $out .= "snext:\n";
            $out .= "  %si1 = add i64 %si, 1\n";
            $out .= "  br label %scan\n";
            $out .= "sstop:\n";
            $out .= "  ret i64 %si\n";
            $out .= "none:\n";
            $out .= "  ret i64 %lim\n";
            $out .= "}\n";
        }
        if ($this->rt->needsCrc32) {
            // Reflected CRC-32 (zlib's polynomial 0xEDB88320). Backs `__mc_crc32b` ({@see EmitLlvmBuiltins::biCrc32b}).
            // arm64: the ARMv8 CRC32 instructions, 8 bytes per `crc32x`, the tail per `crc32b`; x86_64: zlib's
            // crc32() (the builtin asks for -lz), in chunks under its 32-bit length.
            if (\Manticore\host_arch() === 'arm64') {
                $out .= "\ndeclare i32 @llvm.aarch64.crc32x(i32, i64)\n";
                $out .= "declare i32 @llvm.aarch64.crc32b(i32, i32)\n";
                $out .= "define i64 @__mir_crc32b(ptr %s) \"target-features\"=\"+crc\" {\n";
                $out .= "entry:\n";
                $out .= "  %n = call i64 @__mir_strlen(ptr %s)\n";
                $out .= "  %n8 = and i64 %n, -8\n";
                $out .= "  br label %loop8\n";
                $out .= "loop8:\n";
                $out .= "  %i = phi i64 [ 0, %entry ], [ %i8, %body8 ]\n";
                $out .= "  %crc = phi i32 [ -1, %entry ], [ %crc8, %body8 ]\n";
                $out .= "  %more8 = icmp slt i64 %i, %n8\n";
                $out .= "  br i1 %more8, label %body8, label %loop1\n";
                $out .= "body8:\n";
                $out .= "  %p0 = getelementptr inbounds i8, ptr %s, i64 %i\n";
                $out .= "  %w = load i64, ptr %p0, align 1\n";
                $out .= "  %crc8 = call i32 @llvm.aarch64.crc32x(i32 %crc, i64 %w)\n";
                $out .= "  %i8 = add i64 %i, 8\n";
                $out .= "  br label %loop8\n";
                $out .= "loop1:\n";
                $out .= "  %j = phi i64 [ %i, %loop8 ], [ %j1, %body1 ]\n";
                $out .= "  %c1 = phi i32 [ %crc, %loop8 ], [ %c2, %body1 ]\n";
                $out .= "  %more1 = icmp slt i64 %j, %n\n";
                $out .= "  br i1 %more1, label %body1, label %done\n";
                $out .= "body1:\n";
                $out .= "  %bp = getelementptr inbounds i8, ptr %s, i64 %j\n";
                $out .= "  %b = load i8, ptr %bp\n";
                $out .= "  %bz = zext i8 %b to i32\n";
                $out .= "  %c2 = call i32 @llvm.aarch64.crc32b(i32 %c1, i32 %bz)\n";
                $out .= "  %j1 = add i64 %j, 1\n";
                $out .= "  br label %loop1\n";
                $out .= "done:\n";
                $out .= "  %f = xor i32 %c1, -1\n";
                $out .= "  %r = zext i32 %f to i64\n";
                $out .= "  ret i64 %r\n";
                $out .= "}\n";
            } else {
                $out .= "\ndeclare i64 @crc32(i64, ptr, i32)\n";
                $out .= "define i64 @__mir_crc32b(ptr %s) {\n";
                $out .= "entry:\n";
                $out .= "  %n = call i64 @__mir_strlen(ptr %s)\n";
                $out .= "  br label %loop\n";
                $out .= "loop:\n";
                $out .= "  %p = phi ptr [ %s, %entry ], [ %p1, %body ]\n";
                $out .= "  %k = phi i64 [ %n, %entry ], [ %k1, %body ]\n";
                $out .= "  %crc = phi i64 [ 0, %entry ], [ %crc1, %body ]\n";
                $out .= "  %more = icmp sgt i64 %k, 0\n";
                $out .= "  br i1 %more, label %body, label %done\n";
                $out .= "body:\n";
                $out .= "  %small = icmp slt i64 %k, 1073741824\n";
                $out .= "  %m = select i1 %small, i64 %k, i64 1073741824\n";
                $out .= "  %m32 = trunc i64 %m to i32\n";
                $out .= "  %crc1 = call i64 @crc32(i64 %crc, ptr %p, i32 %m32)\n";
                $out .= "  %p1 = getelementptr inbounds i8, ptr %p, i64 %m\n";
                $out .= "  %k1 = sub i64 %k, %m\n";
                $out .= "  br label %loop\n";
                $out .= "done:\n";
                $out .= "  %r = and i64 %crc, 4294967295\n";
                $out .= "  ret i64 %r\n";
                $out .= "}\n";
            }
        }
        if ($this->rt->needsElemUntag) {
            // `__mir_elem_untag(arr, v) -> i64` — the element `v`, read out of
            // `arr` at a site whose STATIC element type is pointer-shaped
            // (string / object), normalised to a raw pointer.
            //
            // The static type is a claim; the array's ELEMENT-HINT nibble is the
            // fact. They part company whenever a cell-element array reaches a
            // concrete-element consumer: symfony's `$this->headers[0]` is a
            // declared `string[]` whose rows arrive as boxed cells, and the raw
            // read handed the NaN tag to a string slot.
            //
            // This is the SOUND half of the withdrawn element decode: it only
            // ever turns a cell INTO its raw payload, which is what the static
            // type already promised the consumer. The unsound direction — a raw
            // element handed on as a tagged cell — is not done here, and an
            // UNKNOWN-typed result never reaches this helper.
            $out .= "\ndefine i64 @__mir_elem_untag(ptr %arr, i64 %v) {\n";
            $out .= "entry:\n";
            // An auto-vivifying base is genuinely null (`$x['a']['b'] = 1`), so
            // the flags load needs the guard.
            $out .= "  %isnull = icmp eq ptr %arr, null\n";
            $out .= "  br i1 %isnull, label %asis, label %chk\n";
            $out .= "asis:\n  ret i64 %v\n";
            $out .= "chk:\n";
            $out .= "  %fp = getelementptr inbounds i8, ptr %arr, i64 "
                  . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
            $out .= "  %fl = load i64, ptr %fp\n";
            $out .= "  %hn = and i64 %fl, "
                  . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK . "\n";
            $out .= "  %isc = icmp eq i64 %hn, "
                  . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL . "\n";
            $out .= "  %pay = and i64 %v, 281474976710655\n";
            $out .= "  %r = select i1 %isc, i64 %pay, i64 %v\n";
            $out .= "  ret i64 %r\n";
            $out .= "}\n";
        }
        if ($this->rt->needsStrExplode) {
            // `__mir_str_explode(delim, subj, limit) -> ptr` — single-scan split
            // into a fresh vec[string]. Each segment is a POOLED `__mir_str_alloc`
            // (size-class free-list, sets len=n-1 & rc=1) + memcpy — NOT raw-malloc
            // str_new: the pool reuse is what makes N-segment splitting cheap.
            // limit>1 keeps splitting; the tail block appends the remainder. An
            // empty delim yields [subj] (matches the prelude explode). Replaces the
            // PHP-level prelude explode's 8×(strpos-cell + substr-malloc + append)
            // per call with one C loop.
            //
            // A NEGATIVE limit is a different operation: php returns every
            // component EXCEPT the last -limit, and those are whole components,
            // not the "rest of the string" the positive form's final element
            // carries. `sgt %lim, 1` was false for one, so it fell straight to
            // the tail and answered [subj] — symfony's
            // `explode(':', $name, -1)` in Application::extractNamespace put
            // every command in a namespace of its own, so `list` printed a
            // header per command instead of grouping under `config` / `list`.
            // Handle it with a counting pre-pass: the segment total is
            // occurrences+1, so `keep = total - (-limit)` is known before the
            // split, and the same loop then emits exactly that many components
            // with the tail append suppressed.
            $out .= "\ndefine ptr @__mir_str_explode(ptr %delim, ptr %subj, i64 %limit) {\n";
            $out .= "entry:\n";
            $out .= "  %dlen = call i64 @__mir_strlen(ptr %delim)\n";
            $out .= "  %slen = call i64 @__mir_strlen(ptr %subj)\n";
            $out .= "  %arr0 = call ptr @__mir_array_alloc(i64 0)\n";
            $out .= "  %arrp = alloca ptr\n";
            $out .= "  store ptr %arr0, ptr %arrp\n";
            $out .= "  %posp = alloca i64\n";
            $out .= "  store i64 0, ptr %posp\n";
            $out .= "  %limp = alloca i64\n";
            $out .= "  %cntp = alloca i64\n";
            $out .= "  store i64 0, ptr %cntp\n";
            $out .= "  %isneg = icmp slt i64 %limit, 0\n";
            $out .= "  %de0 = icmp eq i64 %dlen, 0\n";
            // An empty delimiter answers [subj] whatever the limit says (php
            // raises there, so any answer is outside the oracle) — go straight
            // to the tail append, never the negative early-out.
            $out .= "  br i1 %de0, label %dotail, label %setup\n";
            $out .= "setup:\n";
            $out .= "  br i1 %isneg, label %cloop, label %setpos\n";
            // php treats limit 0 as 1.
            $out .= "setpos:\n";
            $out .= "  %z0 = icmp eq i64 %limit, 0\n";
            $out .= "  %l1 = select i1 %z0, i64 1, i64 %limit\n";
            $out .= "  store i64 %l1, ptr %limp\n";
            $out .= "  br label %loop\n";
            // Counting pre-pass — delimiter occurrences, no allocation.
            $out .= "cloop:\n";
            $out .= "  %cpos = load i64, ptr %posp\n";
            $out .= "  %chs = getelementptr inbounds i8, ptr %subj, i64 %cpos\n";
            // Binary-safe: a NUL-bearing subject or delimiter (explode("\\0", …)) must be found by
            // length, not by C-string scan — strstr read an "\\0" delimiter as empty and the loop never ended.
            $out .= "  %crem0 = sub i64 %slen, %cpos\n";
            $out .= "  %cremn = icmp slt i64 %crem0, 0\n";
            $out .= "  %crem = select i1 %cremn, i64 0, i64 %crem0\n";
            $out .= "  %chit = call ptr @memmem(ptr %chs, i64 %crem, ptr %delim, i64 %dlen)\n";
            $out .= "  %cmiss = icmp eq ptr %chit, null\n";
            $out .= "  br i1 %cmiss, label %cdone, label %cnext\n";
            $out .= "cnext:\n";
            $out .= "  %chiti = ptrtoint ptr %chit to i64\n";
            $out .= "  %csubji = ptrtoint ptr %subj to i64\n";
            $out .= "  %coff = sub i64 %chiti, %csubji\n";
            $out .= "  %cnewpos = add i64 %coff, %dlen\n";
            $out .= "  store i64 %cnewpos, ptr %posp\n";
            $out .= "  %cn = load i64, ptr %cntp\n";
            $out .= "  %cn1 = add i64 %cn, 1\n";
            $out .= "  store i64 %cn1, ptr %cntp\n";
            $out .= "  br label %cloop\n";
            $out .= "cdone:\n";
            $out .= "  %occ = load i64, ptr %cntp\n";
            $out .= "  %segtotal = add i64 %occ, 1\n";
            $out .= "  %drop = sub i64 0, %limit\n";
            $out .= "  %keep = sub i64 %segtotal, %drop\n";
            $out .= "  %kle = icmp sle i64 %keep, 0\n";
            $out .= "  br i1 %kle, label %kempty, label %kok\n";
            $out .= "kempty:\n";
            $out .= "  %earr = load ptr, ptr %arrp\n";
            $out .= "  ret ptr %earr\n";
            // keep+1 makes the shared loop stop after `keep` components; the
            // tail append is then skipped, which is what drops the remainder.
            $out .= "kok:\n";
            $out .= "  %kp1 = add i64 %keep, 1\n";
            $out .= "  store i64 %kp1, ptr %limp\n";
            $out .= "  store i64 0, ptr %posp\n";
            $out .= "  br label %loop\n";
            $out .= "loop:\n";
            $out .= "  %lim = load i64, ptr %limp\n";
            $out .= "  %limok = icmp sgt i64 %lim, 1\n";
            $out .= "  br i1 %limok, label %search, label %tail\n";
            $out .= "search:\n";
            $out .= "  %pos = load i64, ptr %posp\n";
            $out .= "  %hstart = getelementptr inbounds i8, ptr %subj, i64 %pos\n";
            $out .= "  %rem0 = sub i64 %slen, %pos\n";
            $out .= "  %remn = icmp slt i64 %rem0, 0\n";
            $out .= "  %rem = select i1 %remn, i64 0, i64 %rem0\n";
            $out .= "  %hit = call ptr @memmem(ptr %hstart, i64 %rem, ptr %delim, i64 %dlen)\n";
            $out .= "  %miss = icmp eq ptr %hit, null\n";
            $out .= "  br i1 %miss, label %tail, label %emit\n";
            $out .= "emit:\n";
            $out .= "  %hstarti = ptrtoint ptr %hstart to i64\n";
            $out .= "  %hiti = ptrtoint ptr %hit to i64\n";
            $out .= "  %seglen = sub i64 %hiti, %hstarti\n";
            $out .= "  %segsz = add i64 %seglen, 1\n";
            $out .= "  %seg = call ptr @__mir_str_alloc(i64 %segsz)\n";
            $out .= "  call ptr @memcpy(ptr %seg, ptr %hstart, i64 %seglen)\n";
            $out .= "  %segnul = getelementptr inbounds i8, ptr %seg, i64 %seglen\n";
            $out .= "  store i8 0, ptr %segnul\n";
            $out .= "  %segi = ptrtoint ptr %seg to i64\n";
            $out .= "  %arrc = load ptr, ptr %arrp\n";
            $out .= "  %arrn = call ptr @__mir_array_append(ptr %arrc, i64 %segi)\n";
            $out .= "  store ptr %arrn, ptr %arrp\n";
            $out .= "  %subji = ptrtoint ptr %subj to i64\n";
            $out .= "  %hitoff = sub i64 %hiti, %subji\n";
            $out .= "  %newpos = add i64 %hitoff, %dlen\n";
            $out .= "  store i64 %newpos, ptr %posp\n";
            $out .= "  %lim2 = load i64, ptr %limp\n";
            $out .= "  %lim3 = sub i64 %lim2, 1\n";
            $out .= "  store i64 %lim3, ptr %limp\n";
            $out .= "  br label %loop\n";
            $out .= "tail:\n";
            $out .= "  br i1 %isneg, label %notail, label %dotail\n";
            $out .= "notail:\n";
            $out .= "  %narr = load ptr, ptr %arrp\n";
            $out .= $this->explodeHintStampIr('%narr', 'n');
            $out .= "  ret ptr %narr\n";
            $out .= "dotail:\n";
            $out .= "  %fpos = load i64, ptr %posp\n";
            $out .= "  %tstart = getelementptr inbounds i8, ptr %subj, i64 %fpos\n";
            $out .= "  %tlen = sub i64 %slen, %fpos\n";
            $out .= "  %tsegsz = add i64 %tlen, 1\n";
            $out .= "  %tseg = call ptr @__mir_str_alloc(i64 %tsegsz)\n";
            $out .= "  call ptr @memcpy(ptr %tseg, ptr %tstart, i64 %tlen)\n";
            $out .= "  %tsegnul = getelementptr inbounds i8, ptr %tseg, i64 %tlen\n";
            $out .= "  store i8 0, ptr %tsegnul\n";
            $out .= "  %tsegi = ptrtoint ptr %tseg to i64\n";
            $out .= "  %arrc2 = load ptr, ptr %arrp\n";
            $out .= "  %arrn2 = call ptr @__mir_array_append(ptr %arrc2, i64 %tsegi)\n";
            $out .= $this->explodeHintStampIr('%arrn2', 't');
            $out .= "  ret ptr %arrn2\n";
            $out .= "}\n";
        }
        return $out;
    }

    /**
     * Stamp `ARRAY_ELEM_HINT_STR` on an explode result — its segments are raw
     * string pointers, and a reader that meets the array through an erased
     * carrier has no other way to know that ({@see
     * EmitLlvmArrays::elementHintCodeForType}). Named registers, so each return
     * path needs its own `$sfx`.
     */
    private function explodeHintStampIr(string $arr, string $sfx): string
    {
        $out  = "  %hf$sfx = getelementptr inbounds i8, ptr $arr, i64 "
              . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
        $out .= "  %hv$sfx = load i64, ptr %hf$sfx\n";
        $out .= "  %hc$sfx = and i64 %hv$sfx, "
              . (string)(~\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK) . "\n";
        $out .= "  %hs$sfx = or i64 %hc$sfx, "
              . (string)\Compile\MemoryAbi::ARRAY_ELEM_HINT_STR . "\n";
        $out .= "  store i64 %hs$sfx, ptr %hf$sfx\n";
        return $out;
    }

}
