<?php

namespace Compile\Native;

/**
 * `t = op …; mov d, t` with t a single-def single-use temp → `d = op …`
 * (when nothing between reads or writes d). Removes the phi-like copies at
 * ternary joins and call results moved into locals.
 */
final class Retarget
{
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
            /** @var array<int, int> $defAt temp → index of its def in this block */
            $defAt = [];
            for ($i = 0; $i < $n; $i++) {
                $op = $ops[$i];
                if ($op->op === 'mov') {
                    $t = $op->srcs[0];
                    $d = $op->dst;
                    if ($t !== $d && ($defs[$t] ?? 0) === 1 && ($uses[$t] ?? 0) === 1 && isset($defAt[$t])
                        && self::clear($ops, $defAt[$t] + 1, $i, $d)) {
                        $p = $ops[$defAt[$t]];
                        $ops[$defAt[$t]] = new LirOp($p->op, $d, $p->srcs, $p->imm, $p->hasImm, $p->sym, $p->cond, $p->t1, $p->t2);
                        $ops[$i] = new LirOp('nop');
                        unset($defAt[$t]);
                        continue;
                    }
                }
                if ($op->dst >= 0) {
                    $defAt[$op->dst] = $i;
                }
            }
            /** @var LirOp[] $kept */
            $kept = [];
            foreach ($ops as $op) {
                if ($op->op !== 'nop') {
                    $kept[] = $op;
                }
            }
            $b->ops = $kept;
        }
    }

    /** @param LirOp[] $ops */
    private static function clear(array $ops, int $from, int $to, int $d): bool
    {
        for ($j = $from; $j < $to; $j++) {
            $o = $ops[$j];
            if ($o->dst === $d || \in_array($d, $o->srcs, true)) {
                return false;
            }
        }
        return true;
    }
}
