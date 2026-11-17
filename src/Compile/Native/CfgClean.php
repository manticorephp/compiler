<?php

namespace Compile\Native;

/**
 * Jump threading through blocks that only `br`, `cbr` with equal targets → `br`,
 * unreachable-block pruning, and merging a block into its sole predecessor.
 * Layout order of the surviving blocks is kept (Isel turns `br next` into a fall-through).
 */
final class CfgClean
{
    public static function run(LirFunc $f): void
    {
        $entry = $f->blocks[0]->id;
        /** @var array<int, int> $fwd forwarding block → its sole target */
        $fwd = [];
        foreach ($f->blocks as $b) {
            if ($b->id !== $entry && \count($b->ops) === 1 && $b->ops[0]->op === 'br') {
                $fwd[$b->id] = $b->ops[0]->t1;
            }
        }
        $resolve = static function (int $id) use ($fwd): int {
            $hops = 0;
            while (isset($fwd[$id]) && $hops++ < 64) {
                $id = $fwd[$id];
            }
            return $id;
        };
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            if ($n === 0) {
                continue;
            }
            $t = $b->ops[$n - 1];
            if ($t->op === 'br') {
                $b->ops[$n - 1] = new LirOp('br', -1, [], 0, false, '', '', $resolve($t->t1));
            } elseif ($t->op === 'chkexc') {
                $b->ops[$n - 1] = new LirOp('chkexc', -1, [], 0, false, '', '', $resolve($t->t1), $resolve($t->t2));
            } elseif ($t->op === 'ovf') {
                $b->ops[$n - 1] = new LirOp('ovf', $t->dst, $t->srcs, 0, false, $t->sym, '', $resolve($t->t1), $resolve($t->t2));
            } elseif ($t->op === 'cbr') {
                $t1 = $resolve($t->t1);
                $t2 = $resolve($t->t2);
                $b->ops[$n - 1] = $t1 === $t2
                    ? new LirOp('br', -1, [], 0, false, '', '', $t1)
                    : new LirOp('cbr', -1, $t->srcs, $t->imm, $t->hasImm, '', $t->cond, $t1, $t2);
            }
        }
        self::prune($f);
        self::merge($f);
    }

    private static function prune(LirFunc $f): void
    {
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        /** @var array<int, bool> $live */
        $live = [];
        $work = [$f->blocks[0]->id];
        while (\count($work) > 0) {
            $id = \array_pop($work);
            if (isset($live[$id])) {
                continue;
            }
            $live[$id] = true;
            foreach ($byId[$id]->successors() as $s) {
                $work[] = $s;
            }
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        foreach ($f->blocks as $b) {
            if (isset($live[$b->id])) {
                $kept[] = $b;
            }
        }
        $f->blocks = $kept;
    }

    private static function merge(LirFunc $f): void
    {
        /** @var array<int, int> $preds */
        $preds = [];
        foreach ($f->blocks as $b) {
            foreach ($b->successors() as $s) {
                $preds[$s] = ($preds[$s] ?? 0) + 1;
            }
        }
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        $entry = $f->blocks[0]->id;
        /** @var array<int, bool> $gone */
        $gone = [];
        foreach ($f->blocks as $b) {
            if (isset($gone[$b->id])) {
                continue;
            }
            while (true) {
                $n = \count($b->ops);
                $t = $b->ops[$n - 1];
                if ($t->op !== 'br') {
                    break;
                }
                $s = $t->t1;
                if ($s === $b->id || $s === $entry || ($preds[$s] ?? 0) !== 1 || isset($gone[$s])) {
                    break;
                }
                \array_pop($b->ops);
                foreach ($byId[$s]->ops as $op) {
                    $b->ops[] = $op;
                }
                $gone[$s] = true;
            }
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        foreach ($f->blocks as $b) {
            if (!isset($gone[$b->id])) {
                $kept[] = $b;
            }
        }
        $f->blocks = $kept;
    }
}
