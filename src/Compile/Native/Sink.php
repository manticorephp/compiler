<?php

namespace Compile\Native;

/**
 * `t = op a, b; … (reads d) …; mov d, t` with t a single-def single-use temp: moves the pure `op`
 * down next to the `mov` so Retarget can write `d` directly (mandel's `$t = …; $y = …$x…; $x = $t`
 * loses its fmov). The op moves only past ops that neither define one of its srcs nor are calls,
 * so no value it reads changes and no live range grows across a call.
 * ponytail: one op per `mov`, no general instruction scheduling.
 */
final class Sink
{
    private const PURE = ['add' => true, 'sub' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true, 'asri' => true, 'smulh' => true,
        'neg' => true, 'bnot' => true, 'cset' => true, 'msub' => true,
        'andi' => true, 'orri' => true, 'eori' => true, 'smod2' => true,
        'fadd' => true, 'fsub' => true, 'fmul' => true, 'fneg' => true, 'fabs' => true,
        'fsqrt' => true, 'frintm' => true, 'frintp' => true, 'i2f' => true, 'f2i' => true];

    public static function run(LirFunc $f): void
    {
        /** @var array<int, int> $defs */
        $defs = [];
        /** @var array<int, int> $uses */
        $uses = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst] = ($defs[$op->dst] ?? 0) + 1;
                }
                foreach ($op->srcs as $s) {
                    $uses[$s] = ($uses[$s] ?? 0) + 1;
                }
            }
        }
        foreach ($f->blocks as $b) {
            $ops = $b->ops;
            $n = \count($ops);
            /** @var array<int, int> $defAt */
            $defAt = [];
            $moved = false;
            for ($i = 0; $i < $n; $i++) {
                $op = $ops[$i];
                if ($op->op === 'mov') {
                    $t = $op->srcs[0];
                    $d = $op->dst;
                    $j = $defAt[$t] ?? -1;
                    if ($j >= 0 && $j < $i - 1 && $t !== $d && ($defs[$t] ?? 0) === 1 && ($uses[$t] ?? 0) === 1
                        && isset(self::PURE[$ops[$j]->op]) && self::movable($ops, $j, $i, $d)) {
                        $p = $ops[$j];
                        for ($k = $j; $k < $i - 1; $k++) {
                            $ops[$k] = $ops[$k + 1];
                        }
                        $ops[$i - 1] = $p;
                        $moved = true;
                        foreach ($defAt as $v => $at) {
                            if ($at > $j && $at < $i) {
                                $defAt[$v] = $at - 1;
                            }
                        }
                        $defAt[$t] = $i - 1;
                        continue;
                    }
                }
                if ($op->dst >= 0) {
                    $defAt[$op->dst] = $i;
                }
            }
            if ($moved) {
                $b->ops = $ops;
            }
        }
    }

    /** @param LirOp[] $ops */
    private static function movable(array $ops, int $j, int $i, int $d): bool
    {
        $p = $ops[$j];
        $readsD = false;
        for ($k = $j + 1; $k < $i; $k++) {
            $o = $ops[$k];
            if ($o->isCall() || ($o->dst >= 0 && \in_array($o->dst, $p->srcs, true))) {
                return false;
            }
            if ($o->dst === $d) {
                return false;
            }
            if (\in_array($d, $o->srcs, true)) {
                $readsD = true;
            }
        }
        return $readsD;
    }
}
