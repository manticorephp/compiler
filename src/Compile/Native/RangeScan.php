<?php

namespace Compile\Native;

/**
 * Linear scan over exact {@see Ranges} (lifetime holes honoured, so a value dead
 * across a call does not need a callee-saved register), one register file per class.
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
    private const TMP = [9, 10, 11, 12, 13, 14, 15];
    private const ARG = [7, 6, 5, 4, 3, 2, 1, 0];
    private const TMP_F = [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31];

    public static function run(LirFunc $f): Alloc
    {
        self::paramsFirst($f);
        $rg = Ranges::compute($f);
        $fpr = $f->fpr;
        $ra = new Alloc();
        /** @var array<int, int> $phys */
        $phys = [];
        /** @var array<int, int[]> $partner */
        $partner = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'param' && $op->imm < 8 && !isset($fpr[$op->dst])) {
                    $phys[$op->dst] ??= $op->imm;
                } elseif ($op->op === 'call') {
                    $fixed = $op->hasImm ? $op->imm : \count($op->srcs);
                    $ng = 0;
                    foreach ($op->srcs as $k => $v) {
                        if ($k < $fixed && !isset($fpr[$v])) {
                            $phys[$v] ??= $ng++;
                        }
                    }
                    if ($op->dst >= 0 && !isset($fpr[$op->dst])) {
                        $phys[$op->dst] ??= 0;
                    }
                } elseif ($op->op === 'ret' && \count($op->srcs) > 0 && !isset($fpr[$op->srcs[0]])) {
                    $phys[$op->srcs[0]] ??= 0;
                } elseif ($op->op === 'mov') {
                    $partner[$op->dst][] = $op->srcs[0];
                    $partner[$op->srcs[0]][] = $op->dst;
                }
            }
        }
        /** @var int[] $order */
        $order = \array_keys($rg->start);
        \usort($order, static fn(int $a, int $b): int => $rg->start[$a] <=> $rg->start[$b] ?: $a <=> $b);
        /** @var array<int, int[]> $active register key (X: r, d: 32 + r) → vregs still possibly live */
        $active = [];
        /** @var array<int, bool> $callee register key → handed out */
        $callee = [];
        $poolX = \array_merge(self::TMP, self::ARG, self::CALLEE);
        $poolF = \array_merge(self::TMP_F, self::CALLEE_F);
        foreach ($order as $v) {
            $s = $rg->start[$v];
            foreach ($active as $key => $list) {
                /** @var int[] $keep */
                $keep = [];
                foreach ($list as $u) {
                    if ($rg->end[$u] >= $s) {
                        $keep[] = $u;
                    }
                }
                $active[$key] = $keep;
            }
            $isF = isset($fpr[$v]);
            $base = $isF ? 32 : 0;
            if ($isF) {
                $pool = $rg->crosses($v) ? self::CALLEE_F : $poolF;
            } else {
                $pool = $rg->crosses($v) ? self::CALLEE : $poolX;
            }
            /** @var array<int, bool> $free */
            $free = [];
            /** @var array<int, int> $victim reg → sole conflicting vreg, -2 = several */
            $victim = [];
            foreach ($pool as $r) {
                $hit = -1;
                $n = 0;
                foreach ($active[$base + $r] ?? [] as $u) {
                    if ($rg->overlaps($v, $u)) {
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
            if ($isF ? $got >= 8 && $got <= 15 : $got >= 19) {
                $callee[$base + $got] = true;
            }
        }
        foreach (self::CALLEE as $r) {
            if (isset($callee[$r])) {
                $ra->usedCallee[] = $r;
            }
        }
        foreach (self::CALLEE_F as $r) {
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
        $entry->ops = \array_merge($params, $rest);
    }
}
