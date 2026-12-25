<?php

namespace Compile\Native;

/**
 * Hoists constants (magic numbers, wide immediates, float bit patterns; widest first) out of
 * call-free loops into the loop's single outside predecessor. Loops come from
 * layout back edges (the function entry block counts as an entry edge); Lower and CfgClean keep a loop's blocks contiguous,
 * except cold paths, which Lower lays out at the end of the function. A loop is its back edge's span, plus the cold
 * blocks that leave the span and come back into it (an overflow arm going on in floats), minus the span's blocks that
 * leave for good (a raise): the call-free test and the candidates look at the blocks that reach the back edge again. A
 * hoisted constant is not live in a block that leaves (exact ranges), so that block's call costs it nothing.
 * Also addresses (`adr` of a symbol, `fslot`): no operands, no memory access.
 * ponytail: constants and addresses only, at most MAX per loop (register pressure), no general invariants; a span holding
 * a call or entered from a cold block is walked only up to SPAN blocks, a cold path back into it up to COLD blocks.
 */
final class Licm
{
    private const MAX = 4;
    private const SPAN = 512;
    private const COLD = 32;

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
        /** @var array<int, int[]> $preds block position → predecessor positions */
        $preds = [];
        /** @var array<int, int[]> $succs block position → successor positions */
        $succs = [];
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
            $succs[$i] = [];
            foreach ($b->successors() as $s) {
                $preds[$index[$s]][] = $i;
                $succs[$i][] = $index[$s];
            }
        }
        /** @var array<int, array{int, int}> $loops */
        $loops = [];
        foreach ($succs as $j => $ss) {
            foreach ($ss as $s) {
                if ($s <= $j) {
                    $loops[] = [$s, $j];
                }
            }
        }
        \usort($loops, static fn(array $a, array $b): int => ($a[1] - $a[0]) <=> ($b[1] - $b[0]));
        foreach ($loops as [$lo, $hi]) {
            if ($lo === 0) {
                continue;
            }
            $callFree = $calls[$hi + 1] === $calls[$lo];
            if (!$callFree && $hi - $lo >= self::SPAN) {
                // (before the entry scan: a function of many back edges over long spans, each walked whole, was quadratic —
                // 64 s of a 347 000-op body)
                continue;
            }
            /** @var array<int, bool> $entries outside blocks entering the span */
            $entries = [];
            for ($i = $lo; $i <= $hi; $i++) {
                foreach ($preds[$i] ?? [] as $p) {
                    if ($p < $lo || $p > $hi) {
                        $entries[$p] = true;
                    }
                }
            }
            if (\count($entries) === 1 && $callFree) {
                self::hoist($f, $defs, (int)\array_key_first($entries), \range($lo, $hi));
                continue;
            }
            if ($entries === [] || \count($entries) > 4 || $hi - $lo >= self::SPAN) {                continue;
            }
            foreach ($entries as $pre => $_) {
                $cold = self::cold($preds, $lo, $hi, $pre, $entries);
                if ($cold === null) {
                    continue;
                }
                $body = self::body($preds, $lo, $hi, $cold);
                foreach ($body as $i) {
                    if ($calls[$i + 1] !== $calls[$i]) {
                        continue 3;
                    }
                }
                self::hoist($f, $defs, $pre, $body);
                continue 2;
            }
        }
    }

    /**
     * The blocks outside span `[$lo, $hi]` on paths that leave it and come back without passing `$pre`, when every
     * other entry of the span is one of them and they have no entry of their own (so `$pre` dominates the loop); null
     * otherwise.
     * @param array<int, int[]> $preds
     * @param array<int, bool> $entries
     * @return array<int, bool>|null
     */
    private static function cold(array $preds, int $lo, int $hi, int $pre, array $entries): ?array
    {
        /** @var array<int, bool> $back outside blocks reaching the span, not through `$pre` */
        $back = [];
        $work = [];
        foreach ($entries as $e => $_) {
            if ($e !== $pre) {
                $back[$e] = true;
                $work[] = $e;
            }
        }
        while ($work !== []) {
            $i = \array_pop($work);
            foreach ($preds[$i] ?? [] as $p) {
                if (($p < $lo || $p > $hi) && $p !== $pre && !isset($back[$p])) {
                    if (\count($back) >= self::COLD) {
                        return null;
                    }
                    $back[$p] = true;
                    $work[] = $p;
                }
            }
        }
        // each of them must also be reached from the span: a block reaching it from elsewhere is a second entry
        foreach ($back as $i => $_) {
            foreach ($preds[$i] ?? [] as $p) {
                if (($p < $lo || $p > $hi) && !isset($back[$p])) {
                    return null;
                }
            }
            if ($i === 0 || !isset($preds[$i])) {
                // (the function's entry block is entered from outside, back edges to it or not)
                return null;
            }
        }
        return $back;
    }

    /**
     * The loop's blocks that reach its back edge (block `$hi`) again: the span's and the cold ones'.
     * @param array<int, int[]> $preds
     * @param array<int, bool> $cold
     * @return int[]
     */
    private static function body(array $preds, int $lo, int $hi, array $cold): array
    {
        $in = [$hi => true];
        $work = [$hi];
        while ($work !== []) {
            $i = \array_pop($work);
            foreach ($preds[$i] ?? [] as $p) {
                if ((($p >= $lo && $p <= $hi) || isset($cold[$p])) && !isset($in[$p])) {
                    $in[$p] = true;
                    $work[] = $p;
                }
            }
        }
        $out = \array_keys($in);
        \sort($out);
        return $out;
    }

    /**
     * Hoist the widest constants of blocks `$blocks` (call-free, dominated by `$pre`: checked by the caller) into `$pre`.
     * @param array<int, int> $defs
     * @param int[] $blocks
     */
    private static function hoist(LirFunc $f, array $defs, int $pre, array $blocks): void
    {
        if ($f->blocks[$pre]->ops[\count($f->blocks[$pre]->ops) - 1]->op !== 'br') {
            return;
        }
        /** @var array<int, int> $cand vreg → words */
        $cand = [];
        foreach ($blocks as $i) {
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
        if ($take === []) {
            return;
        }
        /** @var LirOp[] $moved */
        $moved = [];
        foreach ($blocks as $i) {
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
