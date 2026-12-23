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
 * An `ovf` (a block's terminator) is available on its no-overflow edge only, and its repeat there cannot overflow either:
 * `mov` + `br` (the step of `while ($i + 16 <= $n) { …; $i = $i + 16; }`). A source that is a single-def constant is its
 * value in the key (each lowered literal is a vreg of its own).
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
        'fsqrt' => true, 'frintm' => true, 'frintp' => true, 'i2f' => true, 'f2i' => true, 'ldh' => true, 'ovf' => true];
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
        /** @var array<int, int> $const single-def constant vreg → its value */
        $const = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'const' && $defs[$op->dst] === 1) {
                    $const[$op->dst] = $op->imm;
                }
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
                $k = self::key($op, $const);
                $pairOf[$at[$bi] + $oi] = $p;
                $holder[$p] = $op->dst;
                $keyOf[$p] = $k;
                $byKey[$k][] = $p;
                foreach ($op->srcs as $s) {
                    if (isset($const[$s])) {
                        continue;
                    }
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

        // gen / kill / in / out: one flat word list each, block position bi's words at bi * w (no array per block, no
        // new array per round, updated in place word by word — the words are independent)
        $nw = $nb * $w;
        $gen = self::words($nw, 0);
        $kill = $gen;
        foreach ($rpo as $bi) {
            $base = $bi * $w;
            foreach ($f->blocks[$bi]->ops as $oi => $op) {
                if ($op->dst >= 0) {
                    for ($e = $ubHead[$op->dst]; $e > 0; $e = $ubNext[$e - 1]) {
                        $q = $ubPair[$e - 1];
                        $gen[$base + ($q >> 6)] &= ~(1 << ($q & 63));
                        $kill[$base + ($q >> 6)] |= 1 << ($q & 63);
                    }
                    $q = $pairOf[$at[$bi] + $oi];
                    if ($q >= 0) {
                        $gen[$base + ($q >> 6)] |= 1 << ($q & 63);
                        $kill[$base + ($q >> 6)] &= ~(1 << ($q & 63));
                    }
                }
            }
        }

        /** @var array<int, int> $ovfAt block position → the pair of its `ovf` terminator, not available on the overflow edge */
        $ovfAt = [];
        foreach ($rpo as $bi) {
            $n = \count($f->blocks[$bi]->ops);
            if ($n > 0 && $f->blocks[$bi]->ops[$n - 1]->op === 'ovf' && $pairOf[$at[$bi] + $n - 1] >= 0) {
                $ovfAt[$bi] = $pairOf[$at[$bi] + $n - 1];
            }
        }
        $out = self::words($nw, -1);
        $in = self::words($nw, 0);
        do {
            $changed = false;
            foreach ($rpo as $bi) {
                $base = $bi * $w;
                $ps = $bi !== 0 ? $preds[$bi] ?? [] : [];
                for ($i = 0; $i < $w; $i++) {
                    $cw = $bi === 0 ? 0 : -1;
                    foreach ($ps as $pr) {
                        $cw &= $out[$pr * $w + $i];
                        if (isset($ovfAt[$pr]) && ($ovfAt[$pr] >> 6) === $i) {
                            $t = $f->blocks[$pr]->ops[\count($f->blocks[$pr]->ops) - 1];
                            if (($idx[$t->t1] ?? -1) === $bi) {
                                $cw &= ~(1 << ($ovfAt[$pr] & 63));
                            }
                        }
                    }
                    $in[$base + $i] = $cw;
                    $word = $gen[$base + $i] | ($cw & ~$kill[$base + $i]);
                    if ($word !== $out[$base + $i]) {
                        $out[$base + $i] = $word;
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        foreach ($rpo as $bi) {
            $b = $f->blocks[$bi];
            /** @var list<int> $cur */
            $cur = [];
            for ($i = 0; $i < $w; $i++) {
                $cur[] = $in[$bi * $w + $i];
            }
            /** @var LirOp[] $ops */
            $ops = [];
            foreach ($b->ops as $oi => $op) {
                $q = $pairOf[$at[$bi] + $oi];
                if ($q >= 0) {
                    foreach ($byKey[$keyOf[$q]] as $h) {
                        if ($h !== $q && ($cur[$h >> 6] >> ($h & 63) & 1) === 1) {
                            if ($op->op === 'ovf') {
                                $ops[] = (new LirOp('mov', $op->dst, [$holder[$h]]))->at($op);
                                $op = (new LirOp('br', -1, [], 0, false, '', '', $op->t2))->at($op);
                            } else {
                                $op = new LirOp('mov', $op->dst, [$holder[$h]]);
                            }
                            break;
                        }
                    }
                }
                if ($op->op === 'ovf' && $op->sym !== 'mul' && !$op->hasImm) {
                    $op = self::immediate($op, $const);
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

    /**
     * A checked add / sub of a small constant with the constant as its immediate, like the plain ones from LocalOpt
     * (here: {@see ValueRange}, before this pass, reads both operands' ranges).
     * @param array<int, int> $const
     */
    private static function immediate(LirOp $op, array $const): LirOp
    {
        [$a, $c] = $op->srcs;
        if ($op->sym === 'add' && !isset($const[$c])) {
            [$a, $c] = [$c, $a];
        }
        $k = $const[$c] ?? 0;
        if ($k === 0 || $k <= -4096 || $k >= 4096) {
            return $op;
        }
        return (new LirOp('ovf', $op->dst, [$a], $k, true, $op->sym, '', $op->t1, $op->t2))->at($op);
    }

    /** @param array<int, int> $const */
    private static function key(LirOp $op, array $const): string
    {
        $s = $op->srcs;
        if ((isset(self::COMMUTATIVE[$op->op]) || ($op->op === 'ovf' && $op->sym !== 'sub')) && \count($s) === 2 && $s[0] > $s[1]) {
            $s = [$s[1], $s[0]];
        }
        $k = $op->op . '|' . $op->sym . '|' . $op->imm . '|' . ($op->hasImm ? 1 : 0) . '|' . $op->cond;
        foreach ($s as $v) {
            $k .= isset($const[$v]) ? '|#' . $const[$v] : '|' . $v;
        }
        return $k;
    }
}
