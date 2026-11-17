<?php

namespace Compile\Native;

/**
 * Poletto–Sarkar linear scan over {@see Liveness} hulls. A value live across a
 * call gets x19–x28 (callee-saved); others try x9–x15 first. No register →
 * the interval ending last loses its register and lives in a frame slot for
 * its whole life. x0–x8, x16, x17 stay free for the ABI and isel scratch.
 * ponytail: one slot per spilled vreg, no slot reuse, no splitting.
 */
final class LinearScan
{
    public const CALLER = [9, 10, 11, 12, 13, 14, 15];
    public const CALLEE = [19, 20, 21, 22, 23, 24, 25, 26, 27, 28];

    /** @var array<int, int> vreg → physical register */
    public array $reg = [];
    /** @var array<int, int> vreg → spill slot index */
    public array $slot = [];
    public int $nSlots = 0;
    /** @var int[] callee-saved registers handed out, ascending */
    public array $usedCallee = [];

    public static function run(Liveness $lv): self
    {
        $ra = new self();
        /** @var int[] $order */
        $order = \array_keys($lv->start);
        \usort($order, static fn(int $a, int $b): int => $lv->start[$a] <=> $lv->start[$b] ?: $a <=> $b);
        /** @var array<int, bool> $busy */
        $busy = [];
        /** @var int[] $active */
        $active = [];
        /** @var array<int, bool> $callee */
        $callee = [];
        foreach ($order as $v) {
            $s = $lv->start[$v];
            /** @var int[] $keep */
            $keep = [];
            foreach ($active as $a) {
                if ($lv->end[$a] < $s) {
                    unset($busy[$ra->reg[$a]]);
                } else {
                    $keep[] = $a;
                }
            }
            $active = $keep;
            $pool = $lv->crossesCall($v) ? self::CALLEE : \array_merge(self::CALLER, self::CALLEE);
            $got = -1;
            foreach ($pool as $r) {
                if (!isset($busy[$r])) {
                    $got = $r;
                    break;
                }
            }
            if ($got < 0) {
                $victim = -1;
                foreach ($active as $a) {
                    if (\in_array($ra->reg[$a], $pool, true) && ($victim < 0 || $lv->end[$a] > $lv->end[$victim])) {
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
            $busy[$got] = true;
            $active[] = $v;
            if ($got >= 19) {
                $callee[$got] = true;
            }
        }
        foreach (self::CALLEE as $r) {
            if (isset($callee[$r])) {
                $ra->usedCallee[] = $r;
            }
        }
        return $ra;
    }
}
