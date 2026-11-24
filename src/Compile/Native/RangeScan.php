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
 * this one, else spill this one. ponytail: whole-interval spills, no splitting, no slot reuse.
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
        /** @var array<int, int> $phys */
        $phys = [];
        /** @var array<int, int[]> $partner */
        $partner = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'param' && $op->imm < $nArgRegs && !isset($fpr[$op->dst])) {
                    $phys[$op->dst] ??= $argRegs[$op->imm];
                } elseif ($op->op === 'call') {
                    $fixed = $op->hasImm ? $op->imm : \count($op->srcs);
                    $ng = 0;
                    foreach ($op->srcs as $k => $v) {
                        if ($k < $fixed && !isset($fpr[$v])) {
                            if ($ng < $nArgRegs) {
                                $phys[$v] ??= $argRegs[$ng];
                            }
                            $ng++;
                        }
                    }
                    if ($op->dst >= 0 && !isset($fpr[$op->dst])) {
                        $phys[$op->dst] ??= $retReg;
                    }
                } elseif ($op->op === 'ret' && \count($op->srcs) > 0 && !isset($fpr[$op->srcs[0]])) {
                    $phys[$op->srcs[0]] ??= $retReg;
                } elseif ($op->op === 'mov') {
                    $partner[$op->dst][] = $op->srcs[0];
                    $partner[$op->srcs[0]][] = $op->dst;
                }
            }
        }
        /** @var int[] $order */
        $order = $rg->vregs();
        // ponytail: a huge function allocates over whole intervals (an active vreg occupies its register up to its end):
        // the hole-aware test is a scan of every active vreg's segments per candidate, minutes on the self-compile's
        // biggest bodies. Precision there costs spills only; a smarter occupancy structure would keep the holes.
        $coarse = $rg->coarse;
        \usort($order, static fn(int $a, int $b): int => $rg->start[$a] <=> $rg->start[$b] ?: $a <=> $b);
        /** @var array<int, int[]> $active register key (X: r, d: 32 + r) → vregs still possibly live */
        $active = [];
        /** @var array<int, bool> $callee register key → handed out */
        $callee = [];
        $poolX = $x64 ? X64\Isel::POOL : self::POOL;
        $poolF = $x64 ? X64\Isel::POOL_F : self::POOL_F;
        foreach ($order as $v) {
            $s = $rg->start[$v];
            $isF = isset($fpr[$v]);
            $base = $isF ? 32 : 0;
            if ($isF) {
                $pool = $rg->crosses($v) ? $calleeF : $poolF;
            } else {
                $pool = $rg->crosses($v) ? $calleeX : $poolX;
            }
            /** @var array<int, bool> $free */
            $free = [];
            /** @var array<int, int> $victim reg → sole conflicting vreg, -2 = several */
            $victim = [];
            foreach ($pool as $r) {
                $hit = -1;
                $n = 0;
                if (isset($active[$base + $r])) {
                    // (the vregs whose range ended before this start leave the register's list when it is next asked)
                    /** @var int[] $keep */
                    $keep = [];
                    foreach ($active[$base + $r] as $u) {
                        if ($rg->end[$u] >= $s) {
                            $keep[] = $u;
                        }
                    }
                    $active[$base + $r] = $keep;
                }
                foreach ($active[$base + $r] ?? [] as $u) {
                    if ($coarse || $rg->overlaps($v, $u)) {
                        $hit = $u;
                        $n++;
                    }
                }
                if ($n === 0) {
                    $free[$r] = true;
                } else {
                    $victim[$r] = $n === 1 ? $hit : -2;
                }
            }
            $got = -1;
            if (isset($phys[$v]) && isset($free[$phys[$v]])) {
                $got = $phys[$v];
            }
            if ($got < 0) {
                foreach ($partner[$v] ?? [] as $u) {
                    if (isset($ra->reg[$u]) && isset($free[$ra->reg[$u]])) {
                        $got = $ra->reg[$u];
                        break;
                    }
                }
            }
            if ($got < 0) {
                foreach ($pool as $r) {
                    if (isset($free[$r])) {
                        $got = $r;
                        break;
                    }
                }
            }
            if ($got < 0) {
                $best = -1;
                foreach ($victim as $r => $u) {
                    if ($u >= 0 && $rg->end[$u] > $rg->end[$v] && ($best < 0 || $rg->end[$u] > $rg->end[$victim[$best]])) {
                        $best = $r;
                    }
                }
                if ($best < 0) {
                    $ra->slot[$v] = $ra->nSlots++;
                    continue;
                }
                $u = $victim[$best];
                $got = $best;
                unset($ra->reg[$u]);
                $ra->slot[$u] = $ra->nSlots++;
                /** @var int[] $rest */
                $rest = [];
                foreach ($active[$base + $best] as $w) {
                    if ($w !== $u) {
                        $rest[] = $w;
                    }
                }
                $active[$base + $best] = $rest;
            }
            $ra->reg[$v] = $got;
            $active[$base + $got][] = $v;
            if (\in_array($got, $isF ? $calleeF : $calleeX, true)) {
                $callee[$base + $got] = true;
            }
        }
        foreach ($calleeX as $r) {
            if (isset($callee[$r])) {
                $ra->usedCallee[] = $r;
            }
        }
        foreach ($calleeF as $r) {
            if (isset($callee[32 + $r])) {
                $ra->usedCalleeF[] = $r;
            }
        }
        return $ra;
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
