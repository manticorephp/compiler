<?php

namespace Compile\Native;

/**
 * Linear scan over exact {@see Ranges} (lifetime holes honoured, so a value dead
 * across a call does not need a callee-saved register). Register classes:
 * values live across a call → x19–x28; others → x9–x15, then x7…x0, then x19–x28.
 * Hints: parameters → x_i, call arguments → x_k, call results / return values → x0,
 * `mov` partners → each other's register. Isel resolves the argument shuffles as parallel moves.
 * No register free: evict the single conflicting interval ending last if it outlives
 * this one, else spill this one. ponytail: whole-interval spills, no splitting, no slot reuse.
 */
final class RangeScan
{
    private const TMP = [9, 10, 11, 12, 13, 14, 15];
    private const ARG = [7, 6, 5, 4, 3, 2, 1, 0];

    public static function run(LirFunc $f): LinearScan
    {
        $rg = Ranges::compute($f);
        $ra = new LinearScan();
        /** @var array<int, int> $phys */
        $phys = [];
        /** @var array<int, int[]> $partner */
        $partner = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'param' && $op->imm < 8) {
                    $phys[$op->dst] ??= $op->imm;
                } elseif ($op->op === 'call') {
                    foreach ($op->srcs as $k => $v) {
                        $phys[$v] ??= $k;
                    }
                    if ($op->dst >= 0) {
                        $phys[$op->dst] ??= 0;
                    }
                } elseif ($op->op === 'ret' && \count($op->srcs) > 0) {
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
        /** @var array<int, int[]> $active phys reg → vregs still possibly live */
        $active = [];
        /** @var array<int, bool> $usedCallee */
        $usedCallee = [];
        $tmpArgCallee = \array_merge(self::TMP, self::ARG, LinearScan::CALLEE);
        foreach ($order as $v) {
            $s = $rg->start[$v];
            foreach ($active as $r => $list) {
                $keep = [];
                foreach ($list as $u) {
                    if ($rg->end[$u] >= $s) {
                        $keep[] = $u;
                    }
                }
                $active[$r] = $keep;
            }
            $pool = $rg->crosses($v) ? LinearScan::CALLEE : $tmpArgCallee;
            /** @var array<int, bool> $free */
            $free = [];
            /** @var array<int, int> $victim reg → sole conflicting vreg, -2 = several */
            $victim = [];
            foreach ($pool as $r) {
                $hit = -1;
                $n = 0;
                foreach ($active[$r] ?? [] as $u) {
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
                $rest = [];
                foreach ($active[$best] as $w) {
                    if ($w !== $u) {
                        $rest[] = $w;
                    }
                }
                $active[$best] = $rest;
            }
            $ra->reg[$v] = $got;
            $active[$got][] = $v;
            if ($got >= 19) {
                $usedCallee[$got] = true;
            }
        }
        foreach (LinearScan::CALLEE as $r) {
            if (isset($usedCallee[$r])) {
                $ra->usedCallee[] = $r;
            }
        }
        return $ra;
    }
}
