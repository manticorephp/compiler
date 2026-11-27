<?php

namespace Compile\Native;

/**
 * Integer value ranges over LIR, for one purpose: an `ovf` whose operands' ranges cannot overflow becomes the plain op
 * and a branch to its no-overflow successor (php's ArithmeticError stays wherever overflow is possible). LIR is not
 * SSA, so it is a forward dataflow over blocks: each block's entry state is the join of its predecessors' exit states,
 * iterated to a fixpoint; a range still changing after {@see WIDEN} visits of a block becomes unknown, so loops end.
 * A state is one int map: vreg v's range is `[st[2v], st[2v+1]]`, absent = unknown. Ranges are kept within ±2^62
 * ({@see LIM}): the sum or difference of two such never overflows, and a product is checked against the bound.
 * Sources of ranges: constants, `and` / `andi` with a non-negative mask, logical shifts right, byte loads, `cset`,
 * `eqany`, the process argc word ({@see StdRuntime::ARGC}, a C int), and arithmetic on known ranges. No edge
 * refinement (a counting loop's step is Lower's `safeSteps`).
 */
final class ValueRange
{
    private const LIM = 1 << 62;
    private const WIDEN = 4;
    /** past these sizes the function is left alone (the dataflow is blocks × tracked vregs) */
    private const MAX_BLOCKS = 4000;
    private const MAX_OPS = 60000;

    public static function run(LirFunc $f): void
    {
        $nb = \count($f->blocks);
        if ($nb > self::MAX_BLOCKS) {
            return;
        }
        $has = false;
        $ops = 0;
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            $ops += $n;
            if ($n > 0 && $b->ops[$n - 1]->op === 'ovf') {
                $has = true;
            }
        }
        if (!$has || $ops > self::MAX_OPS) {
            return;
        }
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int[]> $preds */
        $preds = [];
        for ($i = 0; $i < $nb; $i++) {
            $preds[$i] = [];
        }
        /** @var array<int, bool> $argc vregs only ever defined as the address of the argc word */
        $argc = [];
        /** @var array<int, bool> $other */
        $other = [];
        foreach ($f->blocks as $i => $b) {
            foreach ($b->successors() as $s) {
                $preds[$index[$s]][] = $i;
            }
            foreach ($b->ops as $op) {
                if ($op->dst < 0) {
                    continue;
                }
                if ($op->op === 'adr' && $op->sym === StdRuntime::ARGC && $op->imm === 0) {
                    $argc[$op->dst] = true;
                } else {
                    $other[$op->dst] = true;
                }
            }
        }
        foreach ($other as $v => $_) {
            unset($argc[$v]);
        }
        $rel = self::relevant($f);
        if (\count($rel) === 0) {
            return;
        }
        /** @var array<int, array<int, int>> $out block index → its exit state */
        $out = [];
        /** @var array<int, bool> $done blocks with an exit state */
        $done = [];
        /** @var array<int, int> $visits */
        $visits = [];
        /** @var array<int, bool> $queued */
        $queued = [];
        /** @var int[] $work */
        $work = [];
        for ($i = $nb - 1; $i >= 0; $i--) {
            $work[] = $i;
            $queued[$i] = true;
        }
        while (\count($work) > 0) {
            $i = \array_pop($work);
            unset($queued[$i]);
            $st = self::transfer($f->blocks[$i], self::entry($i, $preds[$i], $out, $done), $argc, $rel, -1);
            $v = ($visits[$i] ?? 0) + 1;
            $visits[$i] = $v;
            if (isset($done[$i])) {
                $old = $out[$i];
                if (self::same($old, $st)) {
                    continue;
                }
                if ($v > self::WIDEN) {
                    // still changing: what differs from the last exit state becomes unknown
                    $st = self::keepSame($old, $st);
                }
            }
            $out[$i] = $st;
            $done[$i] = true;
            foreach ($f->blocks[$i]->successors() as $s) {
                $j = $index[$s];
                if (!isset($queued[$j])) {
                    $queued[$j] = true;
                    $work[] = $j;
                }
            }
        }
        foreach ($f->blocks as $i => $b) {
            $n = \count($b->ops);
            if ($n === 0 || !isset($done[$i])) {
                continue;
            }
            $t = $b->ops[$n - 1];
            if ($t->op !== 'ovf') {
                continue;
            }
            // the state before the terminator: the block replayed up to it
            $st = self::transfer($b, self::entry($i, $preds[$i], $out, $done), $argc, $rel, $n - 1);
            $a = $t->srcs[0];
            $c = $t->srcs[1];
            $lo = 0;
            $hi = 0;
            if (!isset($st[2 * $a]) || !isset($st[2 * $c])
                || !self::arith($t->sym, $st[2 * $a], $st[2 * $a + 1], $st[2 * $c], $st[2 * $c + 1], $lo, $hi)) {
                continue;
            }
            // (typed locals: an untyped value stored into `LirBlock::$ops` floors the slot program-wide)
            $br = new LirOp('br', -1, [], 0, false, '', '', $t->t2);
            $br->at($t);
            \array_pop($b->ops);
            // a multiply by a constant the ranges pin (LocalOpt ran before the check was dropped): shift and add
            $k = $t->sym === 'mul' ? self::constOf($st, $c) : null;
            $x = $a;
            if ($k === null && $t->sym === 'mul') {
                $k = self::constOf($st, $a);
                $x = $c;
            }
            if ($k !== null && $k > 2 && ($k & ($k - 1)) === 0) {
                $b->ops[] = (new LirOp('lsli', $t->dst, [$x], self::log2($k)))->at($t);
            } elseif ($k !== null && $k > 2 && (($k - 1) & ($k - 2)) === 0) {
                $s = $f->newVreg();
                $b->ops[] = (new LirOp('lsli', $s, [$x], self::log2($k - 1)))->at($t);
                $b->ops[] = (new LirOp('add', $t->dst, [$s, $x]))->at($t);
            } else {
                $b->ops[] = (new LirOp($t->sym, $t->dst, $t->srcs))->at($t);
            }
            $b->ops[] = $br;
        }
    }

    /**
     * The vregs whose range can reach an `ovf` operand: the operands, then the sources of the range-carrying ops that
     * define them, transitively. Only these are tracked (a state of every constant in every block was quadratic in a
     * big `__main`). Empty when no such chain starts at a range source (a constant, a mask, a byte load, …).
     * @return array<int, bool>
     */
    private static function relevant(LirFunc $f): array
    {
        /** @var array<int, int[]> $srcsOf vreg → the sources of the range-carrying ops defining it */
        $srcsOf = [];
        /** @var array<int, bool> $source vregs some op defines with a range of its own */
        $source = [];
        /** @var int[] $work */
        $work = [];
        /** @var array<int, bool> $rel */
        $rel = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                $o = $op->op;
                $d = $op->dst;
                if ($o === 'ovf') {
                    foreach ($op->srcs as $s) {
                        if (!isset($rel[$s])) {
                            $rel[$s] = true;
                            $work[] = $s;
                        }
                    }
                }
                if ($d < 0) {
                    continue;
                }
                if ($o === 'const' || $o === 'ldb' || $o === 'cset' || $o === 'eqany' || $o === 'andi' || $o === 'lsri' || $o === 'ld' || $o === 'vfindb' || $o === 'vcntb') {
                    $source[$d] = true;
                }
                if ($o === 'mov' || $o === 'add' || $o === 'sub' || $o === 'mul' || $o === 'and' || $o === 'andi' || $o === 'lsri' || $o === 'asri'
                    || $o === 'addi' || $o === 'subi' || $o === 'ovf') {
                    if (!isset($srcsOf[$d])) {
                        $srcsOf[$d] = [];
                    }
                    foreach ($op->srcs as $s) {
                        $srcsOf[$d][] = $s;
                    }
                }
            }
        }
        $any = false;
        while (\count($work) > 0) {
            $v = \array_pop($work);
            if (isset($source[$v])) {
                $any = true;
            }
            foreach ($srcsOf[$v] ?? [] as $s) {
                if (!isset($rel[$s])) {
                    $rel[$s] = true;
                    $work[] = $s;
                }
            }
        }
        if (!$any) {
            /** @var array<int, bool> $none */
            $none = [];
            return $none;
        }
        return $rel;
    }

    /**
     * The join of the reached predecessors' exit states (an unreached one is skipped: optimistic, the fixpoint revisits).
     * @param int[] $preds
     * @param array<int, array<int, int>> $out
     * @param array<int, bool> $done
     * @return array<int, int>
     */
    private static function entry(int $i, array $preds, array $out, array $done): array
    {
        /** @var array<int, int> $st */
        $st = [];
        if ($i === 0) {
            return $st;
        }
        $first = true;
        foreach ($preds as $p) {
            if (!isset($done[$p])) {
                continue;
            }
            $po = $out[$p];
            if ($first) {
                $st = $po;
                $first = false;
                continue;
            }
            /** @var array<int, int> $j */
            $j = [];
            foreach ($st as $k => $x) {
                if (isset($po[$k])) {
                    $y = $po[$k];
                    $j[$k] = ($k & 1) === 0 ? \min($x, $y) : \max($x, $y);
                }
            }
            $st = $j;
        }
        return $st;
    }

    /**
     * @param array<int, int> $st
     * @param array<int, bool> $argc
     * @param array<int, bool> $rel
     * @return array<int, int>
     */
    private static function transfer(LirBlock $b, array $st, array $argc, array $rel, int $upTo): array
    {
        $n = $upTo < 0 ? \count($b->ops) : $upTo;
        for ($k = 0; $k < $n; $k++) {
            $op = $b->ops[$k];
            $d = $op->dst;
            if ($d < 0 || !isset($rel[$d])) {
                continue;
            }
            $known = false;
            $lo = 0;
            $hi = 0;
            $o = $op->op;
            $s = $op->srcs;
            if ($o === 'const') {
                $known = $op->imm <= self::LIM && $op->imm >= -self::LIM;
                $lo = $op->imm;
                $hi = $op->imm;
            } elseif ($o === 'mov') {
                if (isset($st[2 * $s[0]])) {
                    $known = true;
                    $lo = $st[2 * $s[0]];
                    $hi = $st[2 * $s[0] + 1];
                }
            } elseif ($o === 'ld') {
                if (isset($argc[$s[0]]) && $op->imm === 0) {
                    $known = true;
                    $hi = 2147483647;
                }
            } elseif ($o === 'ldb') {
                $known = true;
                $hi = 255;
            } elseif ($o === 'cset' || $o === 'eqany') {
                $known = true;
                $hi = 1;
            } elseif ($o === 'vfindb' || $o === 'vcntb') {
                $known = true;
                $hi = 16;
            } elseif ($o === 'andi' || $o === 'and') {
                // a non-negative operand bounds the result from above
                $a = 2 * $s[0];
                $mk = $o === 'andi' || isset($st[2 * $s[1]]);
                $mlo = $o === 'andi' ? $op->imm : ($mk ? $st[2 * $s[1]] : 0);
                $mhi = $o === 'andi' ? $op->imm : ($mk ? $st[2 * $s[1] + 1] : 0);
                $aPos = isset($st[$a]) && $st[$a] >= 0;
                if ($mk && $mlo >= 0) {
                    $known = true;
                    $hi = $aPos ? \min($st[$a + 1], $mhi) : $mhi;
                } elseif ($aPos) {
                    $known = true;
                    $hi = $st[$a + 1];
                }
            } elseif ($o === 'lsri') {
                $a = 2 * $s[0];
                if (isset($st[$a]) && $st[$a] >= 0) {
                    $known = true;
                    $lo = $st[$a] >> $op->imm;
                    $hi = $st[$a + 1] >> $op->imm;
                } elseif ($op->imm >= 2) {
                    $known = true;
                    $hi = \PHP_INT_MAX >> ($op->imm - 1);
                }
            } elseif ($o === 'asri') {
                $a = 2 * $s[0];
                if (isset($st[$a])) {
                    $known = true;
                    $lo = $st[$a] >> $op->imm;
                    $hi = $st[$a + 1] >> $op->imm;
                }
            } elseif ($o === 'addi' || $o === 'subi') {
                $a = 2 * $s[0];
                $c = $o === 'addi' ? $op->imm : -$op->imm;
                $known = isset($st[$a]) && $c <= self::LIM && $c >= -self::LIM && self::arith('add', $st[$a], $st[$a + 1], $c, $c, $lo, $hi);
            } elseif ($o === 'add' || $o === 'sub' || $o === 'mul' || $o === 'ovf') {
                $a = 2 * $s[0];
                $c = 2 * $s[1];
                $known = isset($st[$a]) && isset($st[$c]) && self::arith($o === 'ovf' ? $op->sym : $o, $st[$a], $st[$a + 1], $st[$c], $st[$c + 1], $lo, $hi);
            }
            if ($known && $lo >= -self::LIM && $hi <= self::LIM) {
                $st[2 * $d] = $lo;
                $st[2 * $d + 1] = $hi;
            } else {
                unset($st[2 * $d], $st[2 * $d + 1]);
            }
        }
        return $st;
    }

    /** `[alo, ahi] op [blo, bhi]` (each within ±2^62) into `[lo, hi]`; false when the result may leave ±2^62. */
    /**
     * The constant vreg `$v` holds in state `$st` (its range one value), else null.
     * @param array<int, int> $st
     */
    private static function constOf(array $st, int $v): ?int
    {
        return isset($st[2 * $v]) && $st[2 * $v] === $st[2 * $v + 1] ? $st[2 * $v] : null;
    }

    private static function log2(int $p): int
    {
        $k = 0;
        while ($p > 1) {
            $p >>= 1;
            $k++;
        }
        return $k;
    }

    private static function arith(string $op, int $alo, int $ahi, int $blo, int $bhi, int &$lo, int &$hi): bool
    {
        if ($op === 'add') {
            $lo = $alo + $blo;
            $hi = $ahi + $bhi;
        } elseif ($op === 'sub') {
            $lo = $alo - $bhi;
            $hi = $ahi - $blo;
        } elseif ($op === 'mul') {
            if (!self::mulOk($alo, $blo) || !self::mulOk($alo, $bhi) || !self::mulOk($ahi, $blo) || !self::mulOk($ahi, $bhi)) {
                return false;
            }
            $p1 = $alo * $blo;
            $p2 = $alo * $bhi;
            $p3 = $ahi * $blo;
            $p4 = $ahi * $bhi;
            $lo = \min(\min($p1, $p2), \min($p3, $p4));
            $hi = \max(\max($p1, $p2), \max($p3, $p4));
        } else {
            return false;
        }
        return $lo >= -self::LIM && $hi <= self::LIM;
    }

    /** |x · y| <= 2^62 */
    private static function mulOk(int $x, int $y): bool
    {
        return $x === 0 || $y === 0 || \abs($y) <= \intdiv(self::LIM, \abs($x));
    }

    /**
     * @param array<int, int> $x
     * @param array<int, int> $y
     */
    private static function same(array $x, array $y): bool
    {
        if (\count($x) !== \count($y)) {
            return false;
        }
        foreach ($x as $k => $v) {
            if (!isset($y[$k]) || $y[$k] !== $v) {
                return false;
            }
        }
        return true;
    }

    /**
     * The ranges of `$new` equal to `$old`'s (both bounds); the rest unknown.
     * @param array<int, int> $old
     * @param array<int, int> $new
     * @return array<int, int>
     */
    private static function keepSame(array $old, array $new): array
    {
        /** @var array<int, int> $out */
        $out = [];
        foreach ($new as $k => $v) {
            if (($k & 1) === 0 && isset($old[$k]) && $old[$k] === $v && isset($new[$k + 1]) && isset($old[$k + 1]) && $old[$k + 1] === $new[$k + 1]) {
                $out[$k] = $v;
                $out[$k + 1] = $new[$k + 1];
            }
        }
        return $out;
    }
}
