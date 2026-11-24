<?php

namespace Compile\Native;

/**
 * Global CSE over non-SSA LIR by available-expression dataflow on (expression, holder) pairs.
 * A pair is a pure op whose dst is defined exactly once and is not one of its own srcs: the holder.
 * It is available at a point when on every path the op ran and since then none of its srcs was
 * redefined (the holder, single-def, cannot change). A later pure op with the same key whose pair is
 * available becomes `mov dst, holder`. Operands may be multi-def locals: any def of a vreg kills
 * every pair that reads it. Never numbers loads, stores, calls or trapping div / mod / fdiv; floats
 * are exact repeats only (no commutation). No dominator tree is needed: "available on all paths" is
 * strictly stronger than "dominated by a computation with no intervening def".
 * ponytail: no PRE (an expression available on only some paths stays), no phi for differing holders,
 * pair count x block count capped at CAP bit-words' worth; larger functions are skipped.
 */
final class Gcse
{
    private const PURE = ['add' => true, 'sub' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true, 'asri' => true, 'smulh' => true,
        'neg' => true, 'bnot' => true, 'cset' => true, 'msub' => true,
        'andi' => true, 'orri' => true, 'eori' => true, 'smod2' => true, 'fslot' => true,
        'fadd' => true, 'fsub' => true, 'fmul' => true, 'fneg' => true, 'fabs' => true,
        'fsqrt' => true, 'frintm' => true, 'frintp' => true, 'i2f' => true, 'f2i' => true, 'ldh' => true];
    private const COMMUTATIVE = ['add' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true, 'smulh' => true];
    private const CAP = 6000000;

    public static function run(LirFunc $f): void
    {
        $nb = \count($f->blocks);
        /** @var array<int, int> $idx label -> position */
        $idx = [];
        foreach ($f->blocks as $i => $b) {
            $idx[$b->id] = $i;
        }
        $defs = $f->vregZeros();
        /** @var list<int> $at block position → its first op's number (ops numbered in layout order) */
        $at = [];
        /** @var list<int> $pairOf op number → pair id, -1 none */
        $pairOf = [];
        foreach ($f->blocks as $b) {
            $at[] = \count($pairOf);
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst]++;
                }
                $pairOf[] = -1;
            }
        }
        /** @var array<int, int> $holder */
        $holder = [];
        /** @var array<string, int[]> $byKey */
        $byKey = [];
        /** @var array<int, string> $keyOf */
        $keyOf = [];
        // the pairs reading each vreg, as linked lists (lists, not a map of arrays): `$ubHead[v]` = 1 + its first
        // entry (0: none), `$ubNext[e]` = 1 + the next, `$ubPair[e]` its pair. The order is free: each entry only
        // sets or clears a pair's bit.
        $ubHead = $f->vregZeros();
        /** @var list<int> $ubNext */
        $ubNext = [];
        /** @var list<int> $ubPair */
        $ubPair = [];
        $p = 0;
        foreach ($f->blocks as $bi => $b) {
            foreach ($b->ops as $oi => $op) {
                if (!isset(self::PURE[$op->op]) || $op->dst < 0 || $defs[$op->dst] !== 1 || $op->reads($op->dst)) {
                    continue;
                }
                $k = self::key($op);
                $pairOf[$at[$bi] + $oi] = $p;
                $holder[$p] = $op->dst;
                $keyOf[$p] = $k;
                $byKey[$k][] = $p;
                foreach ($op->srcs as $s) {
                    $ubNext[] = $ubHead[$s];
                    $ubPair[] = $p;
                    $ubHead[$s] = \count($ubPair);
                }
                $p++;
            }
        }
        if ($p === 0 || $p * $nb > self::CAP) {
            return;
        }
        $w = ($p + 63) >> 6;

        /** @var int[] $rpo block positions, reverse postorder from the entry */
        $rpo = [];
        $seen = [0 => true];
        $stack = [[0, 0]];
        /** @var int[] $post */
        $post = [];
        while ($stack !== []) {
            $top = \count($stack) - 1;
            [$bi, $si] = $stack[$top];
            $succ = $f->blocks[$bi]->successors();
            if ($si < \count($succ)) {
                $stack[$top][1] = $si + 1;
                $t = $idx[$succ[$si]] ?? -1;
                if ($t >= 0 && !isset($seen[$t])) {
                    $seen[$t] = true;
                    $stack[] = [$t, 0];
                }
            } else {
                $post[] = $bi;
                \array_pop($stack);
            }
        }
        $rpo = \array_reverse($post);
        /** @var array<int, int[]> $preds */
        $preds = [];
        foreach ($rpo as $bi) {
            foreach ($f->blocks[$bi]->successors() as $sl) {
                $t = $idx[$sl] ?? -1;
                if ($t >= 0) {
                    $preds[$t][] = $bi;
                }
            }
        }

        /** @var array<int, int[]> $gen */
        $gen = [];
        /** @var array<int, int[]> $kill */
        $kill = [];
        foreach ($rpo as $bi) {
            $g = self::words($w, 0);
            $kl = $g;
            foreach ($f->blocks[$bi]->ops as $oi => $op) {
                if ($op->dst >= 0) {
                    for ($e = $ubHead[$op->dst]; $e > 0; $e = $ubNext[$e - 1]) {
                        $q = $ubPair[$e - 1];
                        $g[$q >> 6] &= ~(1 << ($q & 63));
                        $kl[$q >> 6] |= 1 << ($q & 63);
                    }
                    $q = $pairOf[$at[$bi] + $oi];
                    if ($q >= 0) {
                        $g[$q >> 6] |= 1 << ($q & 63);
                        $kl[$q >> 6] &= ~(1 << ($q & 63));
                    }
                }
            }
            $gen[$bi] = $g;
            $kill[$bi] = $kl;
        }

        $full = self::words($w, -1);
        $none = self::words($w, 0);
        /** @var array<int, int[]> $out */
        $out = [];
        foreach ($rpo as $bi) {
            $out[$bi] = $full;
        }
        /** @var array<int, int[]> $in */
        $in = [];
        do {
            $changed = false;
            foreach ($rpo as $bi) {
                $cur = $bi === 0 ? $none : $full;
                if ($bi !== 0) {
                    foreach ($preds[$bi] ?? [] as $pr) {
                        $o = $out[$pr];
                        for ($i = 0; $i < $w; $i++) {
                            $cur[$i] &= $o[$i];
                        }
                    }
                }
                $in[$bi] = $cur;
                $g = $gen[$bi];
                $kl = $kill[$bi];
                $n = [];
                for ($i = 0; $i < $w; $i++) {
                    $n[$i] = $g[$i] | ($cur[$i] & ~$kl[$i]);
                }
                if ($n !== $out[$bi]) {
                    $out[$bi] = $n;
                    $changed = true;
                }
            }
        } while ($changed);

        foreach ($rpo as $bi) {
            $b = $f->blocks[$bi];
            $cur = $in[$bi];
            /** @var LirOp[] $ops */
            $ops = [];
            foreach ($b->ops as $oi => $op) {
                $q = $pairOf[$at[$bi] + $oi];
                if ($q >= 0) {
                    foreach ($byKey[$keyOf[$q]] as $h) {
                        if ($h !== $q && ($cur[$h >> 6] >> ($h & 63) & 1) === 1) {
                            $op = new LirOp('mov', $op->dst, [$holder[$h]]);
                            break;
                        }
                    }
                }
                $ops[] = $op;
                if ($op->dst >= 0) {
                    for ($e = $ubHead[$op->dst]; $e > 0; $e = $ubNext[$e - 1]) {
                        $x = $ubPair[$e - 1];
                        $cur[$x >> 6] &= ~(1 << ($x & 63));
                    }
                    if ($q >= 0) {
                        $cur[$q >> 6] |= 1 << ($q & 63);
                    }
                }
            }
            $b->ops = $ops;
        }
    }

    /**
     * `$w` words of `$v` (a typed loop, not `array_fill`: the prelude helper answers a cell-element array)
     * @return list<int>
     */
    private static function words(int $w, int $v): array
    {
        /** @var list<int> $a */
        $a = [];
        for ($i = 0; $i < $w; $i++) {
            $a[] = $v;
        }
        return $a;
    }

    private static function key(LirOp $op): string
    {
        $s = $op->srcs;
        if (isset(self::COMMUTATIVE[$op->op]) && \count($s) === 2 && $s[0] > $s[1]) {
            $s = [$s[1], $s[0]];
        }
        return $op->op . '|' . $op->imm . '|' . ($op->hasImm ? 1 : 0) . '|' . $op->cond . '|' . \implode(',', $s);
    }
}
