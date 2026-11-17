<?php

namespace Compile\Native;

/**
 * Poletto–Sarkar linear scan over {@see Liveness} hulls, one register file per
 * class. X: a value live across a call gets x19–x28 (callee-saved); others try
 * x9–x15 first. Float: d8–d15 (callee-saved, low 64 bits) across calls, d16–d31
 * otherwise. No register → the interval ending last loses its register and
 * lives in a frame slot for its whole life. x0–x8, x16, x17 and d0–d7 stay free
 * for the ABI and isel scratch.
 * ponytail: one slot per spilled vreg, no slot reuse, no splitting.
 */
final class LinearScan
{
    public const CALLER = [9, 10, 11, 12, 13, 14, 15];
    public const CALLEE = [19, 20, 21, 22, 23, 24, 25, 26, 27, 28];
    public const CALLER_F = [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31];
    public const CALLEE_F = [8, 9, 10, 11, 12, 13, 14, 15];

    /** @var array<int, int> vreg → physical register (its class is the vreg's) */
    public array $reg = [];
    /** @var array<int, int> vreg → spill slot index */
    public array $slot = [];
    public int $nSlots = 0;
    /** @var int[] callee-saved X registers handed out, ascending */
    public array $usedCallee = [];
    /** @var int[] callee-saved d registers handed out, ascending */
    public array $usedCalleeF = [];

    /** @param array<int, bool> $fpr float vregs ({@see LirFunc::$fpr}) */
    public static function run(Liveness $lv, array $fpr = []): self
    {
        $ra = new self();
        /** @var int[] $order */
        $order = \array_keys($lv->start);
        \usort($order, static fn(int $a, int $b): int => $lv->start[$a] <=> $lv->start[$b] ?: $a <=> $b);
        /** @var array<int, bool> $busy register key (X: r, d: 32 + r) → taken */
        $busy = [];
        /** @var int[] $active */
        $active = [];
        /** @var array<int, bool> $callee register key → handed out */
        $callee = [];
        foreach ($order as $v) {
            $s = $lv->start[$v];
            $isF = isset($fpr[$v]);
            $base = $isF ? 32 : 0;
            /** @var int[] $keep */
            $keep = [];
            foreach ($active as $a) {
                if ($lv->end[$a] < $s) {
                    unset($busy[(isset($fpr[$a]) ? 32 : 0) + $ra->reg[$a]]);
                } else {
                    $keep[] = $a;
                }
            }
            $active = $keep;
            if ($isF) {
                $pool = $lv->crossesCall($v) ? self::CALLEE_F : \array_merge(self::CALLER_F, self::CALLEE_F);
            } else {
                $pool = $lv->crossesCall($v) ? self::CALLEE : \array_merge(self::CALLER, self::CALLEE);
            }
            $got = -1;
            foreach ($pool as $r) {
                if (!isset($busy[$base + $r])) {
                    $got = $r;
                    break;
                }
            }
            if ($got < 0) {
                $victim = -1;
                foreach ($active as $a) {
                    if (isset($fpr[$a]) === $isF && \in_array($ra->reg[$a], $pool, true)
                        && ($victim < 0 || $lv->end[$a] > $lv->end[$victim])) {
                        $victim = $a;
                    }
                }
                if ($victim >= 0 && $lv->end[$victim] > $lv->end[$v]) {
                    $got = $ra->reg[$victim];
                    unset($ra->reg[$victim]);
                    $ra->slot[$victim] = $ra->nSlots++;
                    /** @var int[] $rest */
                    $rest = [];
                    foreach ($active as $a) {
                        if ($a !== $victim) {
                            $rest[] = $a;
                        }
                    }
                    $active = $rest;
                } else {
                    $ra->slot[$v] = $ra->nSlots++;
                    continue;
                }
            }
            $ra->reg[$v] = $got;
            $busy[$base + $got] = true;
            $active[] = $v;
            if ($isF ? $got <= 15 : $got >= 19) {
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
}
