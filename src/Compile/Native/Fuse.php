<?php

namespace Compile\Native;

/**
 * Selection-only op fusion within a block, each step a single-def single-use temporary folded into its reader:
 *   `t = lsli x, k; d = add a, t`           → `addl d, a, x` (k 1..3; x86_64: an `addi` under the shift joins the displacement)
 *   `p = add a, b` / `addl`; `ld d, [p]`    → `ldx d, a, b` (also st ldf stf; arm64: shift 0 or 3 and no displacement)
 *   `t = asri|lsri x, k; d = andi t, 2^w-1` → `bfx d, x` (arm64 ubfx; x86_64 has no such instruction)
 * Runs on what goes to selection ({@see Program::select}), on a copy, as {@see IfConvert}: the passes and an inlining caller never
 * see these ops. A fold needs every operand it moves down unchanged up to the reader, and no call between (no range grows over one).
 */
final class Fuse
{
    /** `$f` itself when nothing folds, else a changed copy. */
    public static function run(LirFunc $f): LirFunc
    {
        $x64 = Target::$x64;
        $defs = $f->vregZeros();
        $uses = $f->vregZeros();
        /** @var list<int> $at vreg → its last def's index in the current block, when {@see $in} is the block's turn */
        $at = $f->vregZeros();
        /** @var list<int> $in */
        $in = $f->vregZeros();
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst]++;
                }
                foreach ($op->srcs as $s) {
                    $uses[$s]++;
                }
            }
        }
        $g = null;
        $turn = 0;
        foreach ($f->blocks as $bi => $b) {
            $turn++;
            $call = -1;
            $src = $b->ops;
            /** @var list<LirOp> $ops */
            $ops = [];
            /** @var list<bool> $gone */
            $gone = [];
            $any = false;
            foreach ($src as $i => $op) {
                $o = $op->op;
                $new = $op;
                if ($o === 'add') {
                    for ($k = 1; $k >= 0 && $new === $op; $k--) {
                        $t = $op->srcs[$k];
                        $j = $in[$t] === $turn && $defs[$t] === 1 && $uses[$t] === 1 ? $at[$t] : -1;
                        if ($j <= $call || $ops[$j]->op !== 'lsli' || $ops[$j]->imm > 3 || $ops[$j]->imm < 1) {
                            continue;
                        }
                        $x = $ops[$j]->srcs[0];
                        if ($in[$x] === $turn && $at[$x] > $j) {
                            continue;
                        }
                        $gone[$j] = true;
                        $sh = $ops[$j]->imm;
                        $disp = 0;
                        if ($x64 && $in[$x] === $turn && $defs[$x] === 1 && $uses[$x] === 1 && $at[$x] > $call && $ops[$at[$x]]->op === 'addi') {
                            $l = $at[$x];
                            $y = $ops[$l]->srcs[0];
                            if (($in[$y] !== $turn || $at[$y] < $l) && $ops[$l]->imm >= 0 && $ops[$l]->imm < 1 << 24) {
                                $gone[$l] = true;
                                $disp = $ops[$l]->imm << $sh;
                                $x = $y;
                            }
                        }
                        $new = (new LirOp('addl', $op->dst, [$op->srcs[1 - $k], $x], $sh | ($disp << 4)))->at($op);
                    }
                } elseif ($o === 'ld' || $o === 'st' || $o === 'ldf' || $o === 'stf') {
                    $st = $o === 'st' || $o === 'stf';
                    $p = $op->srcs[$st ? 1 : 0];
                    $j = $in[$p] === $turn && $defs[$p] === 1 && $uses[$p] === 1 ? $at[$p] : -1;
                    if ($j > $call && ($ops[$j]->op === 'add' || $ops[$j]->op === 'addl')) {
                        [$a, $x] = $ops[$j]->srcs;
                        $sh = $ops[$j]->op === 'addl' ? $ops[$j]->imm & 15 : 0;
                        $disp = ($ops[$j]->op === 'addl' ? $ops[$j]->imm >> 4 : 0) + $op->imm;
                        if (($in[$a] !== $turn || $at[$a] < $j) && ($in[$x] !== $turn || $at[$x] < $j)
                            && ($x64 ? $disp >= -(1 << 30) && $disp < 1 << 30 : $disp === 0 && ($sh === 0 || $sh === 3))) {
                            $gone[$j] = true;
                            $new = (new LirOp($o . 'x', $op->dst, $st ? [$op->srcs[0], $a, $x] : [$a, $x], $sh | ($disp << 4)))->at($op);
                        }
                    }
                } elseif ($o === 'andi' && !$x64 && $op->imm > 0 && $op->imm !== \PHP_INT_MAX && ($op->imm & ($op->imm + 1)) === 0) {
                    $t = $op->srcs[0];
                    $j = $in[$t] === $turn && $defs[$t] === 1 && $uses[$t] === 1 ? $at[$t] : -1;
                    if ($j > $call && ($ops[$j]->op === 'asri' || $ops[$j]->op === 'lsri')) {
                        $x = $ops[$j]->srcs[0];
                        $lsb = $ops[$j]->imm;
                        $w = 0;
                        for ($m = $op->imm; $m > 0; $m >>= 1) {
                            $w++;
                        }
                        if ($lsb + $w <= 64 && ($in[$x] !== $turn || $at[$x] < $j)) {
                            $gone[$j] = true;
                            $new = (new LirOp('bfx', $op->dst, [$x], $lsb | ($w << 8)))->at($op);
                        }
                    }
                } elseif ($o === 'call' || $o === 'calli') {
                    $call = $i;
                }
                if ($new !== $op) {
                    $any = true;
                }
                $ops[] = $new;
                $gone[] = false;
                if ($op->dst >= 0) {
                    $in[$op->dst] = $turn;
                    $at[$op->dst] = $i;
                }
            }
            if (!$any) {
                continue;
            }
            /** @var list<LirOp> $kept */
            $kept = [];
            foreach ($ops as $i => $op) {
                if (!$gone[$i]) {
                    $kept[] = $op;
                }
            }
            $g ??= IfConvert::copy($f);
            $g->blocks[$bi]->ops = $kept;
        }
        return $g ?? $f;
    }
}
