<?php

namespace Compile\Native;

/**
 * Hoists constants (magic numbers, wide immediates, float bit patterns; widest first) out of
 * call-free loops into the loop's single outside predecessor. Loops come from
 * layout back edges (the function entry block counts as an entry edge); Lower and CfgClean keep a loop's blocks contiguous.
 * Also addresses (`adr` of a symbol, `fslot`): no operands, no memory access.
 * ponytail: constants and addresses only, at most MAX per loop (register pressure), no general invariants.
 */
final class Licm
{
    private const MAX = 4;

    public static function run(LirFunc $f): void
    {
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int> $defs */
        $defs = [];
        /** @var int[] $calls position → calls in the blocks before it: a call-free span in O(1) */
        $calls = [0];
        foreach ($f->blocks as $i => $b) {
            $n = 0;
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst] = ($defs[$op->dst] ?? 0) + 1;
                }
                if ($op->isCall()) {
                    $n++;
                }
            }
            $calls[$i + 1] = $calls[$i] + $n;
        }
        /** @var array<int, array{int, int}> $loops */
        $loops = [];
        foreach ($f->blocks as $j => $b) {
            foreach ($b->successors() as $s) {
                if ($index[$s] <= $j) {
                    $loops[] = [$index[$s], $j];
                }
            }
        }
        \usort($loops, static fn(array $a, array $b): int => ($a[1] - $a[0]) <=> ($b[1] - $b[0]));
        foreach ($loops as [$lo, $hi]) {
            if ($calls[$hi + 1] === $calls[$lo]) {
                self::hoist($f, $index, $defs, $lo, $hi);
            }
        }
    }

    /**
     * The span `[$lo, $hi]` holds no call (checked by the caller).
     * @param array<int, int> $index
     * @param array<int, int> $defs
     */
    private static function hoist(LirFunc $f, array $index, array $defs, int $lo, int $hi): void
    {
        if ($lo === 0) {
            return;
        }
        $pre = -1;
        $entries = 0;
        // a second entry ends the scan: a cold block laid out last that branches back is a layout "loop" spanning most of
        // the function, entered by every overflow branch above it (frame_large: 18 s of Licm when scanned in full)
        foreach ($f->blocks as $i => $b) {
            if ($i >= $lo && $i <= $hi) {
                continue;
            }
            foreach ($b->successors() as $s) {
                if ($index[$s] >= $lo && $index[$s] <= $hi) {
                    $entries++;
                    $pre = $i;
                    if ($entries > 1) {
                        return;
                    }
                }
            }
        }
        if ($entries !== 1 || $f->blocks[$pre]->ops[\count($f->blocks[$pre]->ops) - 1]->op !== 'br') {
            return;
        }
        /** @var array<int, int> $cand vreg → words */
        $cand = [];
        for ($i = $lo; $i <= $hi; $i++) {
            foreach ($f->blocks[$i]->ops as $op) {
                if (($op->op === 'const' || $op->op === 'fconst') && ($defs[$op->dst] ?? 0) === 1 && $op->imm !== 0) {
                    $cand[$op->dst] = self::words($op->imm) + ($op->op === 'fconst' ? 1 : 0);
                } elseif (($op->op === 'adr' || $op->op === 'fslot') && ($defs[$op->dst] ?? 0) === 1) {
                    $cand[$op->dst] = $op->op === 'adr' ? 2 : 1;
                }
            }
        }
        \arsort($cand);
        /** @var array<int, bool> $take */
        $take = \array_fill_keys(\array_slice(\array_keys($cand), 0, self::MAX), true);
        /** @var LirOp[] $moved */
        $moved = [];
        for ($i = $lo; $i <= $hi; $i++) {
            $b = $f->blocks[$i];
            /** @var LirOp[] $kept */
            $kept = [];
            foreach ($b->ops as $op) {
                if (isset($take[$op->dst]) && ($op->op === 'const' || $op->op === 'fconst' || $op->op === 'adr' || $op->op === 'fslot')) {
                    $moved[] = $op;
                } else {
                    $kept[] = $op;
                }
            }
            $b->ops = $kept;
        }
        $p = $f->blocks[$pre];
        // (an element read, not array_pop's answer: a cell stored back erased `LirBlock::$ops` program-wide)
        $term = $p->ops[\count($p->ops) - 1];
        \array_pop($p->ops);
        foreach ($moved as $op) {
            $p->ops[] = $op;
        }
        $p->ops[] = $term;
    }

    /** Number of 16-bit chunks mov-immediate needs (ones/zeros are free). */
    private static function words(int $v): int
    {
        $zeros = 0;
        $ones = 0;
        for ($hw = 0; $hw < 4; $hw++) {
            $c = ($v >> (16 * $hw)) & 0xFFFF;
            if ($c === 0) {
                $zeros++;
            } elseif ($c === 0xFFFF) {
                $ones++;
            }
        }
        return 4 - \max($zeros, $ones);
    }
}
