<?php

namespace Compile\Native;

/**
 * Linear scan over exact {@see Ranges} (lifetime holes honoured, so a value dead
 * across a call does not need a callee-saved register), one register file per class.
 * The register files are per target: the arm64 sets below, or {@see X64\Isel} (POOL / CALLEE / ARGS; no
 * callee-saved xmm under SysV, so a float live across a call is spilled). arm64:
 * X: live across a call → x19–x27 (x28 is the pending-exception register); others → x9–x15, then x7…x0, then x19–x27.
 * Float: across a call → d8–d15 (callee-saved low 64 bits); others → d16–d31, then d8–d15.
 * d0–d7 stay out of the pool: they carry float args / results and are Isel's float scratch.
 * x8, x16, x17 stay out too (Isel scratch). Hints (X only): parameters → x_i, call
 * arguments → x_k, call results / return values → x0; `mov` partners → each other's
 * register. Isel resolves argument and parameter shuffles as parallel moves.
 * No register free: evict the single conflicting interval ending last if it outlives
 * this one, else spill this one. ponytail: whole-interval spills, no splitting; spill slots shared by
 * non-overlapping intervals ({@see shareSlots}).
 */
final class RangeScan
{
    public const CALLEE = [19, 20, 21, 22, 23, 24, 25, 26, 27];
    public const CALLEE_F = [8, 9, 10, 11, 12, 13, 14, 15];
    private const ARGS = [0, 1, 2, 3, 4, 5, 6, 7];
    /** Vregs past which a function allocates over whole intervals ({@see run}) */
    private const COARSE_VREGS = 20000;
    /** NBE_TIME: nanoseconds the last {@see run} spent in {@see Ranges::compute} */
    public static int $rangesNs = 0;
    /** x9–x15, then x7…x0, then CALLEE. A literal, not array_merge() under a ternary: compilers before the #753 fix
     *  (BOOTSTRAP_VERSION ≤ v0.18) read that join as int[] and spill every value. Two-step rule: fold back after the pin rises. */
    private const POOL = [9, 10, 11, 12, 13, 14, 15, 7, 6, 5, 4, 3, 2, 1, 0, 19, 20, 21, 22, 23, 24, 25, 26, 27];
    /** d16–d31, then CALLEE_F */
    private const POOL_F = [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 8, 9, 10, 11, 12, 13, 14, 15];

    public static function run(LirFunc $f): Alloc
    {
        $x64 = Target::$x64;
        /** @var int[] $argRegs */
        $argRegs = $x64 ? X64\Isel::ARGS : self::ARGS;
        $nArgRegs = \count($argRegs);
        $retReg = $x64 ? X64\Isel::RAX : 0;
        /** @var int[] $calleeX */
        $calleeX = $x64 ? X64\Isel::CALLEE : self::CALLEE;
        /** @var int[] $calleeF */
        $calleeF = $x64 ? X64\Isel::CALLEE_F : self::CALLEE_F;
        if ($f->nextVreg > self::COARSE_VREGS) {
            self::rematConsts($f);
        }
        self::paramsFirst($f);
        $tr = \hrtime(true);
        $rg = Ranges::compute($f, self::COARSE_VREGS);
        self::$rangesNs = \hrtime(true) - $tr;
        $fpr = $f->fpr;
        $ra = new Alloc();
        $nv = $f->nextVreg;
        // (vreg-indexed lists, not maps: a map lookup per operand was most of the scan)
        /** @var list<int> $phys vreg → hinted register, -1 none */
        $phys = [];
        for ($v = 0; $v < $nv; $v++) {
            $phys[] = -1;
            $ra->reg[] = -1;
            $ra->slot[] = -1;
        }
        /** @var array<int, int[]> $partner */
        $partner = [];
        // (measurement switches, NBE_OFF: `spillw` evicts by end alone, as before the weights; `split` spills a
        // value live across calls that finds no callee-saved register)
        $byEnd = isset(Optimize::$off['spillw']);
        $noSplit = isset(Optimize::$off['split']);
        $mult = self::loopWeights($f);
        /** @var list<int> $wt vreg → spill cost: its uses and defs, each 8^(loop depth of its block) */
        $wt = [];
        for ($v = 0; $v < $nv; $v++) {
            $wt[] = 0;
        }
        /** @var array<int, int> $callMult call use position → its block's loop weight */
        $callMult = [];
        $pos = 0;
        foreach ($f->blocks as $bi => $b) {
            $m = $mult[$bi];
            foreach ($b->ops as $op) {
                if ($op->isCall()) {
                    $callMult[2 * $pos] = $m;
                }
                $pos++;
                foreach ($op->srcs as $s) {
                    $wt[$s] += $m;
                }
                if ($op->dst >= 0) {
                    $wt[$op->dst] += $m;
                }
                if ($op->op === 'param' && $op->imm < $nArgRegs && !isset($fpr[$op->dst])) {
                    if ($phys[$op->dst] < 0) {
                        $phys[$op->dst] = $argRegs[$op->imm];
                    }
                } elseif ($op->op === 'call') {
                    $fixed = $op->hasImm ? $op->imm : \count($op->srcs);
                    $ng = 0;
                    foreach ($op->srcs as $k => $v) {
                        if ($k < $fixed && !isset($fpr[$v])) {
                            if ($ng < $nArgRegs && $phys[$v] < 0) {
                                $phys[$v] = $argRegs[$ng];
                            }
                            $ng++;
                        }
                    }
                    if ($op->dst >= 0 && !isset($fpr[$op->dst]) && $phys[$op->dst] < 0) {
                        $phys[$op->dst] = $retReg;
                    }
                } elseif ($op->op === 'ret' && \count($op->srcs) > 0 && !isset($fpr[$op->srcs[0]])) {
                    if ($phys[$op->srcs[0]] < 0) {
                        $phys[$op->srcs[0]] = $retReg;
                    }
                } elseif ($op->op === 'mov') {
                    $partner[$op->dst][] = $op->srcs[0];
                    $partner[$op->srcs[0]][] = $op->dst;
                }
            }
        }
        // in start order (ties: vreg), by a counting sort over the start positions: usort with a closure was a
        // PHP-level merge sort calling back per comparison, and `sort` itself takes cells in this program
        $start = $rg->start;
        $vs = $rg->vregs();
        $top = 0;
        foreach ($vs as $v) {
            $top = $start[$v] > $top ? $start[$v] : $top;
        }
        /** @var list<int> $slot start → its first index in `$order` */
        $slot = [];
        for ($i = 0; $i <= $top + 1; $i++) {
            $slot[] = 0;
        }
        foreach ($vs as $v) {
            $slot[$start[$v] + 1]++;
        }
        for ($i = 1; $i <= $top + 1; $i++) {
            $slot[$i] += $slot[$i - 1];
        }
        /** @var list<int> $order */
        $order = [];
        foreach ($vs as $_) {
            $order[] = 0;
        }
        foreach ($vs as $v) {
            $order[$slot[$start[$v]]++] = $v;
        }
        unset($slot);
        // ponytail: a huge function allocates over whole intervals (an active vreg occupies its register up to its end):
        // the hole-aware test is a scan of every active vreg's segments per candidate, minutes on the self-compile's
        // biggest bodies. Precision there costs spills only; a smarter occupancy structure would keep the holes.
        $coarse = $rg->coarse;
        $end = $rg->end;
        /** @var list<list<int>> $active register key (X: r, d: 32 + r) → vregs still possibly live */
        $active = [];
        /** @var list<bool> $isCallee register key → callee-saved */
        $isCallee = [];
        /** @var list<bool> $callee register key → handed out */
        $callee = [];
        for ($k = 0; $k < 64; $k++) {
            $active[] = [];
            $isCallee[] = false;
            $callee[] = false;
        }
        foreach ($calleeX as $r) {
            $isCallee[$r] = true;
        }
        foreach ($calleeF as $r) {
            $isCallee[32 + $r] = true;
        }
        // per register: the turn it was last probed in, and that probe's answer (-1 free, else its sole conflicting
        // vreg, -2 several)
        /** @var list<int> $probedAt */
        $probedAt = [];
        /** @var list<int> $vict */
        $vict = [];
        for ($r = 0; $r < 32; $r++) {
            $probedAt[] = -1;
            $vict[] = 0;
        }
        $poolX = $x64 ? X64\Isel::POOL : self::POOL;
        $poolF = $x64 ? X64\Isel::POOL_F : self::POOL_F;
        // register → in that pool
        $inPoolX = self::members($poolX);
        $inPoolF = self::members($poolF);
        $inCalleeX = self::members($calleeX);
        $inCalleeF = self::members($calleeF);
        // the caller-saved part of each pool ({@see split})
        /** @var list<int> $splitX */
        $splitX = [];
        foreach ($poolX as $r) {
            if (!$inCalleeX[$r]) {
                $splitX[] = $r;
            }
        }
        /** @var list<int> $splitF */
        $splitF = [];
        foreach ($poolF as $r) {
            if (!$inCalleeF[$r]) {
                $splitF[] = $r;
            }
        }
        $it = -1;
        foreach ($order as $v) {
            $it++;
            $s = $start[$v];
            $isF = isset($fpr[$v]);
            $base = $isF ? 32 : 0;
            $crosses = $rg->crosses($v);
            if ($isF) {
                $pool = $crosses ? $calleeF : $poolF;
                $in = $crosses ? $inCalleeF : $inPoolF;
            } else {
                $pool = $crosses ? $calleeX : $poolX;
                $in = $crosses ? $inCalleeX : $inPoolX;
            }
            // registers are probed lazily, in the order of preference: the hint, each `mov` partner's register, the
            // pool in order; the first free one is taken. When none is, every register of the pool has been probed and
            // one is evicted. (A probe prunes the vregs whose range ended from its register's list first, which the
            // next probe of that register would do as well: the answer does not depend on which registers were asked.)
            /** @var list<int> $cand the hint and the partners' registers that are in the pool */
            $cand = [];
            $pv = $phys[$v];
            if ($pv >= 0 && $in[$pv]) {
                $cand[] = $pv;
            }
            foreach ($partner[$v] ?? [] as $u) {
                $ru = $ra->reg[$u];
                if ($ru >= 0 && $in[$ru]) {
                    $cand[] = $ru;
                }
            }
            $nc = \count($cand);
            $np = \count($pool);
            $got = -1;
            for ($ci = 0; $ci < $nc + $np; $ci++) {
                $r = $ci < $nc ? $cand[$ci] : $pool[$ci - $nc];
                if ($probedAt[$r] !== $it) {
                    $probedAt[$r] = $it;
                    $k = $base + $r;
                    $act = $active[$k];
                    $m = \count($act);
                    if ($m > 0) {
                        $gone = false;
                        for ($i = 0; $i < $m; $i++) {
                            if ($end[$act[$i]] < $s) {
                                $gone = true;
                                break;
                            }
                        }
                        if ($gone) {
                            /** @var list<int> $keep */
                            $keep = [];
                            for ($i = 0; $i < $m; $i++) {
                                if ($end[$act[$i]] >= $s) {
                                    $keep[] = $act[$i];
                                }
                            }
                            $active[$k] = $keep;
                            $act = $keep;
                            $m = \count($keep);
                        }
                    }
                    $hit = -1;
                    $n = 0;
                    for ($i = 0; $i < $m; $i++) {
                        $u = $act[$i];
                        if ($coarse || $rg->overlaps($v, $u)) {
                            $hit = $u;
                            $n++;
                        }
                    }
                    $vict[$r] = $n === 0 ? -1 : ($n === 1 ? $hit : -2);
                }
                if ($vict[$r] === -1) {
                    $got = $r;
                    break;
                }
            }
            if ($got < 0) {
                // evict the cheapest sole holder when it costs less than this vreg (ties: the one ending last, when
                // it outlives this one), else spill this one: a loop-carried value keeps its register over a value
                // live across the loop but not used in it
                $best = -1;
                $bw = $wt[$v];
                $be = $end[$v];
                foreach ($pool as $r) {
                    $u = $vict[$r];
                    if ($u >= 0 && ($byEnd ? $end[$u] > $be : ($wt[$u] < $bw || ($wt[$u] === $bw && $end[$u] > $be)))) {
                        $best = $r;
                        $bw = $wt[$u];
                        $be = $end[$u];
                    }
                }
                if ($best < 0) {
                    $ra->slot[$v] = $ra->nSlots++;
                    if ($crosses && !$coarse && !$noSplit) {
                        self::split($v, $rg, $wt[$v], $callMult, $isF ? $splitF : $splitX, $pv, $active, $base, $end, $s, $ra);
                    }
                    continue;
                }
                $u = $vict[$best];
                $got = $best;
                $ra->reg[$u] = -1;
                if ($ra->slot[$u] < 0) {
                    $ra->slot[$u] = $ra->nSlots++;
                }
                /** @var list<int> $rest */
                $rest = [];
                foreach ($active[$base + $best] as $w) {
                    if ($w !== $u) {
                        $rest[] = $w;
                    }
                }
                $active[$base + $best] = $rest;
            }
            // (no other holder of the register's list left, so the append below does not copy it)
            $act = [];
            $keep = [];
            $rest = [];
            $ra->reg[$v] = $got;
            $active[$base + $got][] = $v;
            if ($isCallee[$base + $got]) {
                $callee[$base + $got] = true;
            }
        }
        if ($ra->nSlots > 1 && !isset(Optimize::$off['slots'])) {
            self::shareSlots($order, $start, $end, $ra);
        }
        foreach ($calleeX as $r) {
            if ($callee[$r]) {
                $ra->usedCallee[] = $r;
            }
        }
        foreach ($calleeF as $r) {
            if ($callee[32 + $r]) {
                $ra->usedCalleeF[] = $r;
            }
        }
        return $ra;
    }

    /**
     * Spilled vregs whose whole intervals do not overlap share a slot (interval colouring in start order, a slot freed
     * once its holder's interval ended before the next one starts): a frame of thousands of spills shrinks to the most
     * live at once, and its slots stay inside the reach of a one-instruction `ldr`/`str [sp, #off]` far more often.
     * @param list<int> $order vregs in start order
     * @param list<int> $start
     * @param list<int> $end
     */
    private static function shareSlots(array $order, array $start, array $end, Alloc $ra): void
    {
        /** @var list<int> $prio vreg → minus its end: the heap answers the holder ending first */
        $prio = [];
        foreach ($end as $e) {
            $prio[] = -$e;
        }
        $busy = new ReadyHeap($prio);
        /** @var list<int> $free */
        $free = [];
        $n = 0;
        foreach ($order as $v) {
            if ($ra->slot[$v] < 0) {
                continue;
            }
            $s = $start[$v];
            while (!$busy->empty() && $end[$busy->top()] < $s) {
                $free[] = $ra->slot[$busy->pop()];
            }
            $ra->slot[$v] = $free !== [] ? (int)\array_pop($free) : $n++;
            $busy->push($v);
        }
        $ra->nSlots = $n;
    }

    /**
     * `$v` (live across calls, its slot already given) found no callee-saved register: a caller-saved one is free
     * over its whole range (the hint first), and the calls it crosses cost less than a reload per use (a store before
     * and a reload after each, weighted like the uses) → it takes that register, and {@see Alloc::$save} lists it at
     * each of those calls (Isel stores it to its slot before the call and reloads it after). Typical: a value live
     * across a slow-path or error-path call only.
     * @param array<int, int> $callMult
     * @param list<int> $regs
     * @param list<list<int>> $active
     * @param list<int> $end
     */
    private static function split(int $v, Ranges $rg, int $weight, array $callMult, array $regs, int $hint, array &$active, int $base, array $end, int $s, Alloc $ra): void
    {
        $calls = $rg->crossedCalls($v);
        $cost = 0;
        foreach ($calls as $c) {
            $cost += 2 * $callMult[$c];
        }
        if ($cost >= $weight) {
            return;
        }
        /** @var list<int> $cand */
        $cand = [];
        foreach ($regs as $r) {
            if ($r === $hint) {
                $cand[] = $r;
            }
        }
        foreach ($regs as $r) {
            if ($r !== $hint) {
                $cand[] = $r;
            }
        }
        foreach ($cand as $r) {
            $free = true;
            foreach ($active[$base + $r] as $u) {
                if ($end[$u] >= $s && $rg->overlaps($v, $u)) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                $ra->reg[$v] = $r;
                $active[$base + $r][] = $v;
                foreach ($calls as $c) {
                    $ra->save[$c >> 1][] = $v;
                }
                return;
            }
        }
    }

    /**
     * Block index → 8^(number of layout loops around it, at most 4): a back edge j → s (s laid out at or before j)
     * spans the blocks s..j (Lower and CfgClean keep a loop's blocks contiguous, as {@see Licm} reads them).
     * @return list<int>
     */
    private static function loopWeights(LirFunc $f): array
    {
        $nb = \count($f->blocks);
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var list<int> $d depth deltas, then depths */
        $d = [];
        for ($i = 0; $i <= $nb; $i++) {
            $d[] = 0;
        }
        foreach ($f->blocks as $j => $b) {
            foreach ($b->successors() as $sid) {
                $s = $index[$sid];
                if ($s <= $j) {
                    $d[$s]++;
                    $d[$j + 1]--;
                }
            }
        }
        /** @var list<int> $m */
        $m = [];
        $depth = 0;
        for ($i = 0; $i < $nb; $i++) {
            $depth += $d[$i];
            $m[] = 1 << (3 * ($depth > 4 ? 4 : $depth));
        }
        return $m;
    }

    /**
     * @param int[] $regs
     * @return list<bool> register (0..31) → one of `$regs`
     */
    private static function members(array $regs): array
    {
        /** @var list<bool> $in */
        $in = [];
        for ($r = 0; $r < 32; $r++) {
            $in[] = false;
        }
        foreach ($regs as $r) {
            $in[$r] = true;
        }
        return $in;
    }

    /**
     * Entry `param` ops first, as one run: Isel reads every incoming argument
     * register in one parallel move, before any allocated value can land in x0–x7.
     */
    /**
     * A huge body (over {@see COARSE_VREGS}): every single-def integer constant is rematerialized right before each op
     * that reads it, and its one def dropped. Such a body defines tens of thousands of constants far from their uses
     * (the self-compile's `Sig::classMetaFromJson`: 36 k of them live over half its 135 k blocks): each was a whole-body
     * live range, which the coarse scan spilled (10 k slots) and whose exact liveness took minutes. A `movz` beside
     * the use costs one instruction, the reload it replaces one too.
     */
    public static function rematConsts(LirFunc $f): void
    {
        /** @var array<int, int> $defs */
        $defs = [];
        /** @var array<int, LirOp> $k single-def constant vreg → its def */
        $k = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst] = ($defs[$op->dst] ?? 0) + 1;
                    if ($op->op === 'const') {
                        $k[$op->dst] = $op;
                    }
                }
            }
        }
        foreach ($k as $v => $_) {
            if ($defs[$v] !== 1 || isset($f->fpr[$v])) {
                unset($k[$v]);
            }
        }
        if ($k === []) {
            return;
        }
        foreach ($f->blocks as $b) {
            /** @var list<LirOp> $out */
            $out = [];
            foreach ($b->ops as $op) {
                if ($op->op === 'const' && isset($k[$op->dst])) {
                    continue;
                }
                $any = false;
                /** @var list<int> $srcs */
                $srcs = [];
                foreach ($op->srcs as $s) {
                    if (isset($k[$s])) {
                        $c = $k[$s];
                        $n = $f->newVreg();
                        if (isset($f->cellVregs[$s])) {
                            $f->cellVregs[$n] = true;
                        }
                        $out[] = (new LirOp('const', $n, [], $c->imm, $c->hasImm, $c->sym, $c->cond))->at($op);
                        $srcs[] = $n;
                        $any = true;
                    } else {
                        $srcs[] = $s;
                    }
                }
                $out[] = $any ? (new LirOp($op->op, $op->dst, $srcs, $op->imm, $op->hasImm, $op->sym, $op->cond, $op->t1, $op->t2))->at($op) : $op;
            }
            $b->ops = $out;
        }
    }

    private static function paramsFirst(LirFunc $f): void
    {
        $entry = $f->blocks[0];
        /** @var LirOp[] $params */
        $params = [];
        /** @var LirOp[] $rest */
        $rest = [];
        foreach ($entry->ops as $op) {
            if ($op->op === 'param') {
                $params[] = $op;
            } else {
                $rest[] = $op;
            }
        }
        foreach ($rest as $op) {
            $params[] = $op;
        }
        $entry->ops = $params;
    }
}
