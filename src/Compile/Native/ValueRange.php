<?php

namespace Compile\Native;

/**
 * Integer value ranges over LIR, for one purpose: an `ovf` whose operands' ranges cannot overflow becomes the plain op
 * and a branch to its no-overflow successor (php's ArithmeticError stays wherever overflow is possible). LIR is not
 * SSA, so it is a forward dataflow over blocks: each block's entry state is the join of its predecessors' exit states,
 * iterated to a fixpoint; a range still changing after {@see WIDEN} visits of a block becomes unknown, so loops end.
 * A state is one int map: vreg v's range is `[st[2v], st[2v+1]]`, absent = unknown. A bound is within ±(2^62 − 1)
 * ({@see LIM}: the sum or difference of two such never overflows, a product is checked against it) or open:
 * `PHP_INT_MIN` as the low bound, `PHP_INT_MAX` as the high one (half-bounded, `[2, +∞)`; never both — that is absent).
 * Sources of ranges: constants, `and` / `andi` with a non-negative mask, logical shifts right, byte loads, `cset`,
 * `eqany`, the process argc word ({@see StdRuntime::ARGC}, a C int), arithmetic on known ranges, and the edges of a
 * compare: the taken / not-taken successor of `cbr` learns the condition / its negation about both operands
 * ({@see refine}), the no-overflow successor of an `ovf` the result's range. A counting loop's step is also Lower's
 * `safeSteps`.
 */
final class ValueRange
{
    private const LIM = (1 << 62) - 1;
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
            $st = self::transfer($f->blocks[$i], self::entry($f, $i, $preds[$i], $out, $done, $rel), $argc, $rel, -1);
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
                    if (self::same($old, $st)) {
                        // (widened back to the last exit state: nothing new for the successors)
                        continue;
                    }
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
            $st = self::transfer($b, self::entry($f, $i, $preds[$i], $out, $done, $rel), $argc, $rel, $n - 1);
            $a = $t->srcs[0];
            if ($t->hasImm) {
                // (an inlined callee's, already through Gcse)
                $lo = 0;
                $hi = 0;
                if (isset($st[2 * $a]) && self::arith($t->sym, $st[2 * $a], $st[2 * $a + 1], $t->imm, $t->imm, $lo, $hi)) {
                    $kc = $t->sym === 'sub' ? -$t->imm : $t->imm;
                    \array_pop($b->ops);
                    $b->ops[] = (new LirOp($kc >= 0 ? 'addi' : 'subi', $t->dst, [$a], \abs($kc), true))->at($t);
                    $b->ops[] = (new LirOp('br', -1, [], 0, false, '', '', $t->t2))->at($t);
                }
                continue;
            }
            $c = $t->srcs[1];
            $lo = 0;
            $hi = 0;
            // (an ovf of an open operand is dropped only when the open side cannot cross: `$n - 1` on `[2, +∞)`)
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
            } elseif (($t->sym === 'add' || $t->sym === 'sub') && ($kc = self::constOf($st, $c)) !== null && \abs($kc) < 4096) {
                // `$n - 1`: the constant into the immediate (LocalOpt saw an ovf, not a sub)
                $kc = $t->sym === 'sub' ? -$kc : $kc;
                $b->ops[] = (new LirOp($kc >= 0 ? 'addi' : 'subi', $t->dst, [$a], \abs($kc), true))->at($t);
            } elseif ($t->sym === 'add' && ($ka = self::constOf($st, $a)) !== null && \abs($ka) < 4096) {
                $b->ops[] = (new LirOp($ka >= 0 ? 'addi' : 'subi', $t->dst, [$c], \abs($ka), true))->at($t);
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
                if ($o === 'cbr' && $op->t1 !== $op->t2) {
                    // a compare's edges bound its operands (one by the other's range)
                    $x = $op->srcs[0];
                    $source[$x] = true;
                    if (!$op->hasImm && \count($op->srcs) > 1) {
                        $y = $op->srcs[1];
                        $source[$y] = true;
                        $srcsOf[$x][] = $y;
                        $srcsOf[$y][] = $x;
                    }
                }
                if ($d < 0) {
                    continue;
                }
                if ($o === 'const' || $o === 'ldb' || $o === 'cset' || $o === 'eqany' || $o === 'andi' || $o === 'lsri' || $o === 'ld' || $o === 'vfindb' || $o === 'vhighb' || $o === 'vcntb' || $o === 'vsetb') {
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
     * @param array<int, bool> $rel
     * @return array<int, int>
     */
    private static function entry(LirFunc $f, int $i, array $preds, array $out, array $done, array $rel): array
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
            $po = self::refine($f->blocks[$p], $f->blocks[$i]->id, $out[$p], $rel);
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
                $known = true;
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
            } elseif ($o === 'vfindb' || $o === 'vhighb' || $o === 'vcntb' || $o === 'vsetb') {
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
            } elseif ($o === 'add' || $o === 'sub' || $o === 'mul') {
                $a = 2 * $s[0];
                $c = 2 * $s[1];
                $known = isset($st[$a]) && isset($st[$c]) && self::arith($o, $st[$a], $st[$a + 1], $st[$c], $st[$c + 1], $lo, $hi);
            } elseif ($o === 'ovf') {
                // the no-overflow successor's range ({@see refine} forgets it on the overflow edge): what the open
                // arithmetic gives, an open side where it may cross
                $a = 2 * $s[0];
                if ($op->hasImm) {
                    $known = isset($st[$a]);
                    if ($known) {
                        self::arith($op->sym, $st[$a], $st[$a + 1], $op->imm, $op->imm, $lo, $hi);
                        self::put($st, $d, $lo, $hi);
                    } else {
                        unset($st[2 * $d], $st[2 * $d + 1]);
                    }
                    continue;
                }
                $c = 2 * $s[1];
                $known = isset($st[$a]) && isset($st[$c]) && (self::arith($op->sym, $st[$a], $st[$a + 1], $st[$c], $st[$c + 1], $lo, $hi) || $op->sym !== 'mul');
            }
            if ($known) {
                self::put($st, $d, $lo, $hi);
            } else {
                unset($st[2 * $d], $st[2 * $d + 1]);
            }
        }
        return $st;
    }

    /**
     * `[lo, hi]` as vreg `$d`'s range in `$st`: a bound past ±{@see LIM} opens (or, on the far side, clamps to it);
     * both open is unknown.
     * @param array<int, int> $st
     */
    private static function put(array &$st, int $d, int $lo, int $hi): void
    {
        if ($lo < -self::LIM) {
            $lo = \PHP_INT_MIN;
        } elseif ($lo > self::LIM) {
            $lo = self::LIM;
        }
        if ($hi > self::LIM) {
            $hi = \PHP_INT_MAX;
        } elseif ($hi < -self::LIM) {
            $hi = -self::LIM;
        }
        if ($lo === \PHP_INT_MIN && $hi === \PHP_INT_MAX) {
            unset($st[2 * $d], $st[2 * $d + 1]);
            return;
        }
        $st[2 * $d] = $lo;
        $st[2 * $d + 1] = $hi;
    }

    private const NEG = ['eq' => 'ne', 'ne' => 'eq', 'lt' => 'ge', 'ge' => 'lt', 'le' => 'gt', 'gt' => 'le',
        'lo' => 'hs', 'hs' => 'lo', 'ls' => 'hi', 'hi' => 'ls'];
    /** `a cond b` as `b cond' a` */
    private const SWAP = ['eq' => 'eq', 'ne' => 'ne', 'lt' => 'gt', 'gt' => 'lt', 'le' => 'ge', 'ge' => 'le',
        'lo' => 'hi', 'hi' => 'lo', 'ls' => 'hs', 'hs' => 'ls'];

    /**
     * Exit state `$st` of block `$b` as seen on its edge to the block with id `$to`: a `cbr` adds what its condition
     * (taken) or the negation (not taken) says about each operand, an `ovf`'s overflow edge forgets the result.
     * Only tracked vregs ({@see relevant}: a compare ties both operands) are narrowed or read — another's entry would go
     * stale at its next definition, which {@see transfer} skips.
     * @param array<int, int> $st
     * @param array<int, bool> $rel
     * @return array<int, int>
     */
    private static function refine(LirBlock $b, int $to, array $st, array $rel): array
    {
        $n = \count($b->ops);
        if ($n === 0) {
            return $st;
        }
        $t = $b->ops[$n - 1];
        if ($t->op === 'ovf') {
            if ($to === $t->t1) {
                unset($st[2 * $t->dst], $st[2 * $t->dst + 1]);
            }
            return $st;
        }
        if ($t->op !== 'cbr' || $t->t1 === $t->t2 || !isset(self::NEG[$t->cond])) {
            return $st;
        }
        $x = $t->srcs[0];
        if (!isset($rel[$x])) {
            return $st;
        }
        $cond = $to === $t->t1 ? $t->cond : self::NEG[$t->cond];
        if ($t->hasImm) {
            self::meet($st, $x, $cond, $t->imm, $t->imm);
            return $st;
        }
        if (\count($t->srcs) < 2) {
            return $st;
        }
        $y = $t->srcs[1];
        if (!isset($rel[$y])) {
            return $st;
        }
        $ylo = $st[2 * $y] ?? \PHP_INT_MIN;
        $yhi = $st[2 * $y + 1] ?? \PHP_INT_MAX;
        $xlo = $st[2 * $x] ?? \PHP_INT_MIN;
        $xhi = $st[2 * $x + 1] ?? \PHP_INT_MAX;
        self::meet($st, $x, $cond, $ylo, $yhi);
        self::meet($st, $y, self::SWAP[$cond], $xlo, $xhi);
        return $st;
    }

    /**
     * Narrow `$v`'s range in `$st` by `v cond w` for some w in `[wlo, whi]` (an open bound: none on that side). An
     * empty result (a dead edge) leaves the range as it was.
     * @param array<int, int> $st
     */
    private static function meet(array &$st, int $v, string $cond, int $wlo, int $whi): void
    {
        $lo = $st[2 * $v] ?? \PHP_INT_MIN;
        $hi = $st[2 * $v + 1] ?? \PHP_INT_MAX;
        $nlo = $lo;
        $nhi = $hi;
        if ($cond === 'lt' && $whi !== \PHP_INT_MAX) {
            $nhi = \min($hi, $whi - 1);
        } elseif ($cond === 'le' && $whi !== \PHP_INT_MAX) {
            $nhi = \min($hi, $whi);
        } elseif ($cond === 'gt' && $wlo !== \PHP_INT_MIN) {
            $nlo = \max($lo, $wlo + 1);
        } elseif ($cond === 'ge' && $wlo !== \PHP_INT_MIN) {
            $nlo = \max($lo, $wlo);
        } elseif ($cond === 'eq') {
            $nlo = \max($lo, $wlo);
            $nhi = \min($hi, $whi);
        } elseif ($cond === 'ne' && $wlo === $whi) {
            if ($lo === $wlo) {
                $nlo = $lo + 1;
            } elseif ($hi === $wlo) {
                $nhi = $hi - 1;
            }
        } elseif (($cond === 'lo' || $cond === 'ls') && $wlo >= 0) {
            // unsigned below a non-negative bound: non-negative and below it
            $nlo = \max($lo, 0);
            if ($whi !== \PHP_INT_MAX) {
                $nhi = \min($hi, $cond === 'lo' ? $whi - 1 : $whi);
            }
        }
        if ($nlo > $nhi || ($nlo === $lo && $nhi === $hi)) {
            return;
        }
        self::put($st, $v, $nlo, $nhi);
    }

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

    /**
     * `[alo, ahi] op [blo, bhi]` into `[lo, hi]` (an open bound where an operand's open side reaches it); true when
     * the 64-bit operation cannot overflow (a product: both operands closed and the result within ±{@see LIM}).
     */
    private static function arith(string $op, int $alo, int $ahi, int $blo, int $bhi, int &$lo, int &$hi): bool
    {
        $min = \PHP_INT_MIN;
        $max = \PHP_INT_MAX;
        if ($op === 'add') {
            $lo = $alo === $min || $blo === $min ? $min : $alo + $blo;
            $hi = $ahi === $max || $bhi === $max ? $max : $ahi + $bhi;
            return !(($alo === $min && $blo < 0) || ($blo === $min && $alo < 0) || ($ahi === $max && $bhi > 0) || ($bhi === $max && $ahi > 0));
        }
        if ($op === 'sub') {
            $lo = $alo === $min || $bhi === $max ? $min : $alo - $bhi;
            $hi = $ahi === $max || $blo === $min ? $max : $ahi - $blo;
            // (a − MAX stays ≥ MIN only for a ≥ −1, a − MIN ≤ MAX only for a < 0)
            return !(($alo === $min && $bhi > 0) || ($bhi === $max && $alo < 0) || ($ahi === $max && $blo < 0) || ($blo === $min && $ahi >= 0));
        }
        if ($op === 'mul') {
            if ($alo === $min || $ahi === $max || $blo === $min || $bhi === $max) {
                return false;
            }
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
     * Widening: the ranges of `$new` with each bound that differs from `$old`'s opened; a range both open, or new, unknown.
     * @param array<int, int> $old
     * @param array<int, int> $new
     * @return array<int, int>
     */
    private static function keepSame(array $old, array $new): array
    {
        /** @var array<int, int> $out */
        $out = [];
        foreach ($new as $k => $v) {
            if (($k & 1) !== 0 || !isset($old[$k])) {
                continue;
            }
            // a bound that moved opens
            $lo = $old[$k] === $v ? $v : \PHP_INT_MIN;
            $hi = $old[$k + 1] === $new[$k + 1] ? $new[$k + 1] : \PHP_INT_MAX;
            if ($lo !== \PHP_INT_MIN || $hi !== \PHP_INT_MAX) {
                $out[$k] = $lo;
                $out[$k + 1] = $hi;
            }
        }
        return $out;
    }
}
