<?php

namespace Compile\Native;

/**
 * Fibers (docs/design/native/fibers.md): the stack switch and the fiber stack's base frame as machine code, the
 * per-fiber runtime state (arena, shadow stack) and the stacks as LIR helpers. `\Fiber` itself is
 * prelude/native/fiber.php over the {@see LowerFibers::FIB_NAT} builtins.
 *
 * A context is the stack pointer of a suspended stack whose top holds the callee-saved registers
 * (arm64: x19–x30 at +0..0x58, d8–d15 at +0x60..0x98; x86_64: r15 r14 r13 r12 rbx rbp, then the return address).
 * {@see JUMP} saves the running stack's registers there, switches to the target context, restores its registers and
 * returns its own context in x0 / rax, so the resumed side learns where to jump back. The pending-exception register
 * (x28 / r15) is zero at every switch (a switch happens inside a call, and code runs only while it is clear,
 * exceptions.md §1); the switch zeroes it instead of restoring the saved word.
 */
final class FiberRuntime
{
    /** `nrt_fiber_jump(to) → from`: the switch (machine code). */
    public const JUMP = 'nrt_fiber_jump';
    /** The base frame of every fiber stack (machine code): calls `__nat_fib_run(fiber, from)`; its return address is undefined, its frame pointer 0. */
    public const START = 'nrt_fiber_start';
    /** The PHP entry the base frame calls (prelude/native/fiber.php). */
    public const ENTRY = '__nat_fib_run';
    public const MAKE = '__nrt_fib_make';
    public const STACK = '__nrt_fib_stack';
    public const UNSTACK = '__nrt_fib_unstack';
    public const CUR = '__nrt_fib_cur';
    public const SAVE = '__nrt_fib_save';
    public const LOAD = '__nrt_fib_load';
    public const BT_SAVE = '__nrt_fib_btsave';
    public const BT_LOAD = '__nrt_fib_btload';
    public const UNCTX = '__nrt_fib_unctx';
    /** MANTICORE_FIBER_STACK as an integer (strtol), 0 when unset */
    public const ENV = '__nrt_fib_env';
    /** The running \Fiber (raw, borrowed; 0 = main). */
    public const CUR_W = 'nrt_fib_cur';
    /** Main's state area. */
    public const MAIN = 'nrt_fib_main';
    /**
     * Bytes of a state area: arena [0] cur, [8] head, [16] mark depth, [24] marks buffer, [32] its capacity (bytes);
     * shadow stack [40] base index, [48] entered, [56] saved depth, [64] parked entries, [72] park buffer, [80] its
     * capacity (bytes), [88] the resumer's state area (0 = main), [96] the shadow entry below the base (the fiber's
     * entry hop names it: php's `{closure}` frame; 64 bytes, the widest entry), kept across switches.
     */
    public const CTX = 160;
    public const RESUMER = 88;
    public const BASE_ENT = 96;
    /** The state area {@see SAVE} parked last: the context a load switches away from. */
    private const BT_SAVED = 'nrt_bt_saved';
    /** PROT_NONE pages below every stack: 16 KB, the largest page of any target (Apple silicon), at least the 4 KB the frame probes step by. */
    public const GUARD = 16384;
    /** Freed stacks kept for reuse (mmap + mprotect + munmap is most of a short fiber's cost): the LLVM path's 128 */
    private const POOL_N = 128;
    private const POOL = 'nrt_fib_pool';
    private const POOL_COUNT = 'nrt_fib_pool_n';
    /** Bytes of the saved register area at a context (arm64). */
    private const A64_FRAME = 0xa0;
    /** x86_64: six pushed registers, then the return address. */
    private const X64_FRAME = 0x38;

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_fib_');
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::MAKE) {
            $this->make($b);
        } elseif ($name === self::STACK) {
            $this->stack($b);
        } elseif ($name === self::UNSTACK) {
            $this->unstack($b);
        } elseif ($name === self::CUR) {
            $this->rt->bss[self::CUR_W] = 8;
            $f = $b->ld($b->adr(self::CUR_W), 0);
            $has = $b->block();
            $done = $b->block();
            $b->cbr('ne', $f, 0, true, $has, $done);
            $b->at($has);
            $b->call(ObjectRuntime::RETAIN, [$f], false);
            $b->at($done);
            $b->ret($f);
        } elseif ($name === self::SAVE || $name === self::LOAD) {
            $this->arena($b, $name === self::SAVE);
        } elseif ($name === self::BT_SAVE || $name === self::BT_LOAD) {
            $this->shadow($b, $name === self::BT_SAVE);
        } elseif ($name === self::UNCTX) {
            $this->unctx($b);
        } elseif ($name === self::ENV) {
            $this->rt->data['nrt_fib_env_s'] = "MANTICORE_FIBER_STACK\0";
            $p = $b->call('getenv', [$b->adr('nrt_fib_env_s')]);
            $set = $b->block();
            $none = $b->block();
            $b->cbr('eq', $p, 0, true, $none, $set);
            $b->at($none);
            $b->ret($b->k(0));
            $b->at($set);
            $b->ret($b->call('strtol', [$p, $b->k(0), $b->k(10)]));
        } else {
            throw new \LogicException('native runtime: no fiber helper ' . $name);
        }
    }

    /** `make(top, fiber)` → a context on a fresh stack whose first switch lands in {@see START} with the fiber and the switcher's context. */
    private function make(LirBuilder $b): void
    {
        $top = $b->param();
        $obj = $b->param();
        $x64 = Target::$x64;
        $c = $b->addi($b->op('and', $top, $b->k(-16)), $x64 ? -self::X64_FRAME : -self::A64_FRAME);
        $entry = $b->adr(Lower::symbol(self::ENTRY));
        $start = $b->adr(self::START);
        $zero = $b->k(0);
        if ($x64) {
            // r12 = entry, r13 = fiber, rbp = 0 (the frame chain ends), return address = the base frame
            $b->st($entry, $c, 0x18);
            $b->st($obj, $c, 0x10);
            $b->st($zero, $c, 0x28);
            $b->st($start, $c, 0x30);
        } else {
            // x19 = entry, x20 = fiber, x29 = 0, x30 = the base frame
            $b->st($entry, $c, 0);
            $b->st($obj, $c, 8);
            $b->st($zero, $c, 0x50);
            $b->st($start, $c, 0x58);
        }
        $b->ret($c);
    }

    /** `stack(len)` → the base of `len` usable bytes above a PROT_NONE guard, or 0 when the mapping fails. */
    private function stack(LirBuilder $b): void
    {
        $len = $b->param();
        [$pool, $nA, $n] = $this->pool($b);
        $top = $b->block();
        $map = $b->block();
        $b->cbr('gt', $n, 0, true, $top, $map);
        $b->at($top);
        $e = $b->op('add', $pool, $this->shl($b, $b->addi($n, -1), 4));
        $hit = $b->block();
        $b->cbr('eq', $b->ld($e, 8), $len, false, $hit, $map);
        $b->at($hit);
        $b->st($b->addi($n, -1), $nA, 0);
        $b->ret($b->ld($e, 0));
        $b->at($map);
        $total = $b->addi($len, self::GUARD);
        $flags = Target::$linux ? 0x22 : 0x1002;   // MAP_PRIVATE | MAP_ANON(YMOUS)
        $p = $b->call('mmap', [$b->k(0), $total, $b->k(3), $b->k($flags), $b->k(-1), $b->k(0)]);
        $bad = $b->block();
        $ok = $b->block();
        $b->cbr('eq', $p, $b->k(-1), false, $bad, $ok);
        $b->at($bad);
        $b->ret($b->k(0));
        $b->at($ok);
        // MANTICORE_FIBER_GUARD=0 (read once: 1 guard, 2 none) skips the PROT_NONE page: one mapping per stack, not
        // two (Linux vm.max_map_count), at the price of the overflow fault landing below the stack
        $this->rt->bss['nrt_fib_guard'] = 8;
        $this->rt->data['nrt_fib_guard_s'] = "MANTICORE_FIBER_GUARD\0";
        $gA = $b->adr('nrt_fib_guard');
        $g = $b->f->newVreg();
        $b->mov($g, $b->ld($gA, 0));
        $probe = $b->block();
        $decided = $b->block();
        $b->cbr('ne', $g, 0, true, $decided, $probe);
        $b->at($probe);
        $b->mov($g, $b->k(1));
        $env = $b->call('getenv', [$b->adr('nrt_fib_guard_s')]);
        $set = $b->block();
        $store = $b->block();
        $b->cbr('eq', $env, 0, true, $store, $set);
        $b->at($set);
        $zero = $b->block();
        $b->cbr('eq', $b->ldb($env), 0x30, true, $zero, $store);
        $b->at($zero);
        $b->mov($g, $b->k(2));
        $b->at($store);
        $b->st($g, $gA, 0);
        $b->at($decided);
        $prot = $b->block();
        $done = $b->block();
        $b->cbr('eq', $g, 1, true, $prot, $done);
        $b->at($prot);
        $b->call('mprotect', [$p, $b->k(self::GUARD), $b->k(0)], false);
        $b->at($done);
        $b->ret($b->addi($p, self::GUARD));
    }

    /** A freed stack goes to the pool (guard page kept) unless it is full; then it is unmapped. */
    private function unstack(LirBuilder $b): void
    {
        $base = $b->param();
        $len = $b->param();
        [$pool, $nA, $n] = $this->pool($b);
        $keep = $b->block();
        $unmap = $b->block();
        $b->cbr('lt', $n, self::POOL_N, true, $keep, $unmap);
        $b->at($keep);
        $e = $b->op('add', $pool, $this->shl($b, $n, 4));
        $b->st($base, $e, 0);
        $b->st($len, $e, 8);
        $b->st($b->addi($n, 1), $nA, 0);
        $b->ret();
        $b->at($unmap);
        $b->call('munmap', [$b->addi($base, -self::GUARD), $b->addi($len, self::GUARD)], false);
        $b->ret();
    }

    /**
     * The stack pool: [base, usable length] pairs, a stack; its count. Single-threaded (parallelism is processes).
     * ponytail: only the top entry is reused, and only for the same length (Fiber::setStackSize mixes sizes rarely).
     * @return int[] [pool address, count address, count]
     */
    private function pool(LirBuilder $b): array
    {
        $this->rt->bss[self::POOL] = 16 * self::POOL_N;
        $this->rt->bss[self::POOL_COUNT] = 8;
        $nA = $b->adr(self::POOL_COUNT);
        return [$b->adr(self::POOL), $nA, $b->ld($nA, 0)];
    }

    /**
     * Arena state (Runtime: current chunk, chunk chain, mark stack) out of the running context into `ctx` (save) or
     * from `ctx` back (load). Each fiber runs on its own arena: a mark pushed by a suspended fiber must not be popped
     * by its resumer. The mark stack is a fixed bss array, so its live part is copied.
     */
    private function arena(LirBuilder $b, bool $save): void
    {
        $this->rt->bss[Runtime::AR_CUR] = 8;
        $this->rt->bss[Runtime::AR_HEAD] = 8;
        $this->rt->bss[Runtime::AR_MARKS] = 16 * Runtime::MARKS;
        $this->rt->bss[Runtime::AR_SP] = 8;
        $c = $b->param();
        $cur = $b->adr(Runtime::AR_CUR);
        $head = $b->adr(Runtime::AR_HEAD);
        $sp = $b->adr(Runtime::AR_SP);
        $marks = $b->adr(Runtime::AR_MARKS);
        if (!$save) {
            $b->st($b->ld($c, 0), $cur, 0);
            $b->st($b->ld($c, 8), $head, 0);
            $n = $b->ld($c, 16);
            $b->st($n, $sp, 0);
            $copy = $b->block();
            $done = $b->block();
            $b->cbr('gt', $n, 0, true, $copy, $done);
            $b->at($copy);
            self::copyWords($b, $marks, $b->ld($c, 24), $this->shl($b, $n, 4));
            $b->at($done);
            $b->ret();
            return;
        }
        $b->st($b->ld($cur, 0), $c, 0);
        $b->st($b->ld($head, 0), $c, 8);
        $n = $b->ld($sp, 0);
        $b->st($n, $c, 16);
        $this->park($b, $c, 24, $marks, $this->shl($b, $n, 4));
        $b->ret();
    }

    /**
     * Shadow stack (programs that build traces, LowerExceptions::useTrace): each context owns the ring entries from
     * the depth it was first entered at (its base) up to its depth when it switches out; save parks them in `ctx`,
     * load puts them back at the same indices (the frames keep their entry addresses) and restores the depth word.
     * A context entered for the first time takes the current depth as its base: the fiber's frames go on top of the
     * resumer's. ponytail: no wrap past NBE_BT_CAP (a deeper segment parks the entries below the cap only).
     */
    private function shadow(LirBuilder $b, bool $save): void
    {
        $sh = ObjectRuntime::$btShift;
        $this->rt->bss[ObjectRuntime::BT] = (1 << $sh) * ObjectRuntime::BT_CAP;
        $this->rt->bss[ObjectRuntime::BT_DEPTH] = 8;
        $this->rt->bss[ObjectRuntime::BT_CTX] = 8;
        $this->rt->bss[self::BT_SAVED] = 8;
        $c = $b->param();
        $dA = $b->adr(ObjectRuntime::BT_DEPTH);
        $ring = $b->adr(ObjectRuntime::BT);
        $base = $b->ld($c, 40);
        if ($save) {
            $b->st($c, $b->adr(self::BT_SAVED), 0);
            $d = $b->ld($dA, 0);
            $b->st($d, $c, 56);
            // main's area is saved before it is ever loaded: its base stays 0
            $b->st($b->k(1), $c, 48);
            // a fiber's entry below its base, named by its entry hop: parked with the state (a resumer overwrites it)
            $fib = $b->block();
            $seg = $b->block();
            $b->cbr('eq', $b->ld($c, self::RESUMER), 0, true, $seg, $fib);
            $b->at($fib);
            self::copyWords($b, $b->addi($c, self::BASE_ENT), $this->entry($b, $ring, $b->addi($base, -1)), $b->k(1 << $sh));
            $b->br($seg);
            $b->at($seg);
            // entries base .. d (the frame at d may already hold its current call), below the cap
            $top = $b->addi($d, 1);
            $capped = $b->block();
            $go = $b->block();
            $b->cbr('gt', $top, ObjectRuntime::BT_CAP, true, $capped, $go);
            $b->at($capped);
            $b->mov($top, $b->k(ObjectRuntime::BT_CAP));
            $b->at($go);
            $n = $b->op('sub', $top, $base);
            $none = $b->block();
            $some = $b->block();
            $b->cbr('le', $n, 0, true, $none, $some);
            $b->at($none);
            $b->st($b->k(0), $c, 64);
            $b->ret();
            $b->at($some);
            $b->st($n, $c, 64);
            $this->park($b, $c, 72, $b->op('add', $ring, $this->shl($b, $base, $sh)), $this->shl($b, $n, $sh));
            $b->ret();
            return;
        }
        // the context switched away from: a suspend when `c` is its resumer, else `c` resumes it (php's frames of the
        // resumed fiber sit on top of its resumer's, whatever depth the resume came from)
        $from = $b->ld($b->adr(self::BT_SAVED), 0);
        $b->st($c, $b->adr(ObjectRuntime::BT_CTX), 0);
        $check = $b->block();
        $rec = $b->block();
        $entered = $b->block();
        $b->cbr('eq', $from, 0, true, $entered, $check);
        $b->at($check);
        $b->cbr('eq', $b->ld($from, self::RESUMER), $c, false, $entered, $rec);
        $b->at($rec);
        $b->st($from, $c, self::RESUMER);
        $b->br($entered);
        $b->at($entered);
        $fresh = $b->block();
        $back = $b->block();
        $b->cbr('eq', $b->ld($c, 48), 0, true, $fresh, $back);
        $b->at($fresh);
        $b->st($b->k(1), $c, 48);
        $b->st($b->ld($dA, 0), $c, 40);
        $b->ret();
        $b->at($back);
        $b->st($b->ld($c, 56), $dA, 0);
        $n = $b->ld($c, 64);
        $copy = $b->block();
        $done = $b->block();
        $b->cbr('gt', $n, 0, true, $copy, $done);
        $b->at($copy);
        $b->call('memcpy', [$b->op('add', $ring, $this->shl($b, $base, $sh)), $b->ld($c, 72), $this->shl($b, $n, $sh)], false);
        $b->at($done);
        $fib = $b->block();
        $out = $b->block();
        $b->cbr('eq', $b->ld($c, self::RESUMER), 0, true, $out, $fib);
        $b->at($fib);
        self::copyWords($b, $this->entry($b, $ring, $b->addi($base, -1)), $b->addi($c, self::BASE_ENT), $b->k(1 << $sh));
        $b->br($out);
        $b->at($out);
        $b->ret();
    }

    /** The address of ring entry `i` (modulo the cap). */
    private function entry(LirBuilder $b, int $ring, int $i): int
    {
        $m = $b->f->newVreg();
        $b->emit(new LirOp('andi', $m, [$i], ObjectRuntime::BT_CAP - 1));
        return $b->op('add', $ring, $this->shl($b, $m, ObjectRuntime::$btShift));
    }

    /** Copy `bytes` from `src` into the buffer at ctx[`at`] (capacity at ctx[`at` + 8]), growing it first. */
    private function park(LirBuilder $b, int $c, int $at, int $src, int $bytes): void
    {
        $none = $b->block();
        $some = $b->block();
        $b->cbr('le', $bytes, 0, true, $none, $some);
        $b->at($some);
        $grow = $b->block();
        $copy = $b->block();
        $b->cbr('gt', $bytes, $b->ld($c, $at + 8), false, $grow, $copy);
        $b->at($grow);
        $nb = $b->call('realloc', [$b->ld($c, $at), $bytes]);
        $b->st($nb, $c, $at);
        $b->st($bytes, $c, $at + 8);
        $b->at($copy);
        self::copyWords($b, $b->ld($c, $at), $src, $bytes);
        $b->at($none);
    }

    /** `bytes` (> 0, a multiple of 8: mark / ring entries) from `src` to `dst`, a word a step: a switch parks a few, where the memcpy call cost more. */
    private static function copyWords(LirBuilder $b, int $dst, int $src, int $bytes): void
    {
        $i = $b->k(0);
        $l = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->br($l);
        $b->at($l);
        $b->cbr('ge', $i, $bytes, false, $done, $body);
        $b->at($body);
        $b->st($b->ld($b->op('add', $src, $i), 0), $b->op('add', $dst, $i), 0);
        $b->addi($i, 8, $i);
        $b->br($l);
        $b->at($done);
    }

    /** Free a state area: the fiber's arena chunks (nothing outlives the frames that made them), its buffers, the area. */
    private function unctx(LirBuilder $b): void
    {
        $c = $b->param();
        $go = $b->block();
        $out = $b->block();
        $b->cbr('eq', $c, 0, true, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $p = $b->ld($c, 8);
        $loop = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($loop);
        $b->cbr('eq', $p, 0, true, $done, $body);
        $b->at($body);
        $nx = $b->ld($p, 0);
        $b->call('free', [$p], false);
        $b->mov($p, $nx);
        $b->br($loop);
        $b->at($done);
        $b->call('free', [$b->ld($c, 24)], false);
        $b->call('free', [$b->ld($c, 72)], false);
        $b->call('free', [$c], false);
        $b->ret();
    }

    private function shl(LirBuilder $b, int $v, int $by): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$v], $by));
        return $d;
    }

    /**
     * The switch and the base frame as machine code, for the target. CFI: the switch is described as a frameless
     * function whose CFA is sp + the saved area with x29 / x30 (rbp / return address) in it, which holds on both
     * stacks (the target's saved registers sit at the same offsets); the base frame's return address is undefined,
     * so debuggers and profilers stop there (the crash walker stops at its zero frame pointer).
     * @return array<string, Inst[]>
     */
    public static function code(): array
    {
        return Target::$x64 ? self::x64() : self::arm64();
    }

    /** @return array<string, Inst[]> */
    private static function arm64(): array
    {
        $f = self::A64_FRAME;
        $j = [new Inst('cfi', [], 0x02000000 | (($f >> 4) << 12), 'compact'),
            new Inst('stp_pre', [19, 20, 31], -$f),
            new Inst('cfi', [31], $f, 'cfa'),
            new Inst('stp', [21, 22, 31], 0x10),
            new Inst('stp', [23, 24, 31], 0x20),
            new Inst('stp', [25, 26, 31], 0x30),
            new Inst('stp', [27, 28, 31], 0x40),
            new Inst('stp', [29, 30, 31], 0x50),
            new Inst('cfi', [29], 0x50 - $f, 'off'),
            new Inst('cfi', [30], 0x58 - $f, 'off'),
            new Inst('stpd', [8, 9, 31], 0x60),
            new Inst('stpd', [10, 11, 31], 0x70),
            new Inst('stpd', [12, 13, 31], 0x80),
            new Inst('stpd', [14, 15, 31], 0x90),
            new Inst('movsp', [9, 31]),
            new Inst('movsp', [31, 0]),
            new Inst('ldp', [19, 20, 31], 0),
            new Inst('ldp', [21, 22, 31], 0x10),
            new Inst('ldp', [23, 24, 31], 0x20),
            new Inst('ldp', [25, 26, 31], 0x30),
            new Inst('ldr', [27, 31], 0x40),
            new Inst('ldp', [29, 30, 31], 0x50),
            new Inst('ldpd', [8, 9, 31], 0x60),
            new Inst('ldpd', [10, 11, 31], 0x70),
            new Inst('ldpd', [12, 13, 31], 0x80),
            new Inst('ldpd', [14, 15, 31], 0x90),
            new Inst('addi', [31, 31], $f),
            new Inst('cfi', [31], 0, 'cfa'),
            new Inst('cfi', [29, 30], 0, 'same'),
            new Inst('mov', [0, 9]),
            new Inst('mov', [Arm64\Isel::XEXC, 31]),
            new Inst('ret'),
        ];
        // entered by the switch's `ret` with x19 = entry, x20 = fiber, x0 = the switcher's context, x29 = 0
        $s = [new Inst('cfi', [], 0, 'compact'),
            new Inst('cfi', [30], 0, 'undef'),
            new Inst('mov', [1, 0]),
            new Inst('mov', [0, 20]),
            new Inst('blr', [19]),
            // the entry never returns but for an exception it let through (exit's marker): uncaught, on this stack
            new Inst('mov', [0, Arm64\Isel::XEXC]),
            new Inst('bl', [], 0, Runtime::UNCAUGHT),
            new Inst('brk', [], 1),
        ];
        return [self::JUMP => $j, self::START => $s];
    }

    /** @return array<string, Inst[]> */
    private static function x64(): array
    {
        $rsp = X64\Isel::RSP;
        $j = [new Inst('cfi', [], 0, 'compact'),
            new Inst('push', [X64\Isel::RBP]),
            new Inst('cfi', [$rsp], 16, 'cfa'),
            new Inst('cfi', [X64\Isel::RBP], -16, 'off'),
            new Inst('push', [3]),
            new Inst('push', [12]),
            new Inst('push', [13]),
            new Inst('push', [14]),
            new Inst('push', [15]),
            new Inst('cfi', [$rsp], self::X64_FRAME, 'cfa'),
            new Inst('mov', [X64\Isel::RAX, $rsp]),
            new Inst('mov', [$rsp, 7]),
            new Inst('pop', [15]),
            new Inst('pop', [14]),
            new Inst('pop', [13]),
            new Inst('pop', [12]),
            new Inst('pop', [3]),
            new Inst('pop', [X64\Isel::RBP]),
            new Inst('cfi', [$rsp], 8, 'cfa'),
            new Inst('cfi', [X64\Isel::RBP], 0, 'same'),
            new Inst('zero', [X64\Isel::XEXC]),
            new Inst('ret'),
        ];
        // entered by the switch's `ret` with r12 = entry, r13 = fiber, rax = the switcher's context, rbp = 0
        $s = [new Inst('cfi', [], 0, 'compact'),
            new Inst('cfi', [16], 0, 'undef'),
            new Inst('mov', [7, 13]),
            new Inst('mov', [6, X64\Isel::RAX]),
            new Inst('calli', [12]),
            new Inst('mov', [7, X64\Isel::XEXC]),
            new Inst('call', [], 0, Runtime::UNCAUGHT),
            new Inst('ud2'),
        ];
        return [self::JUMP => $j, self::START => $s];
    }
}
