<?php

namespace Compile\Native;

/**
 * Jump threading through blocks that only `br`, `cbr` with equal targets → `br`,
 * unreachable-block pruning, and merging a block into its sole predecessor.
 * Layout order of the surviving blocks is kept (Isel turns `br next` into a fall-through).
 * Per-block state is in lists indexed by block id (< {@see LirFunc::$nextBlock}), not maps.
 */
final class CfgClean
{
    public static function run(LirFunc $f): void
    {
        $entry = $f->blocks[0]->id;
        $nb = $f->nextBlock;
        /** @var list<int> $fwd forwarding block → its sole target, -1 none */
        $fwd = [];
        for ($i = 0; $i < $nb; $i++) {
            $fwd[] = -1;
        }
        foreach ($f->blocks as $b) {
            if ($b->id !== $entry && \count($b->ops) === 1 && $b->ops[0]->op === 'br') {
                $fwd[$b->id] = $b->ops[0]->t1;
            }
        }
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            if ($n === 0) {
                continue;
            }
            $t = $b->ops[$n - 1];
            // (a rewritten terminator has no source position of its own: an unchanged one is kept only when it has none either)
            $plain = $t->line === 0 && $t->scope === 0;
            if ($t->op === 'br') {
                $t1 = self::resolve($fwd, $t->t1);
                if (!$plain || $t1 !== $t->t1) {
                    $b->ops[$n - 1] = new LirOp('br', -1, [], 0, false, '', '', $t1);
                }
            } elseif ($t->op === 'chkexc') {
                $t1 = self::resolve($fwd, $t->t1);
                $t2 = self::resolve($fwd, $t->t2);
                if (!$plain || $t1 !== $t->t1 || $t2 !== $t->t2) {
                    $b->ops[$n - 1] = new LirOp('chkexc', -1, [], 0, false, '', '', $t1, $t2);
                }
            } elseif ($t->op === 'ovf') {
                $t1 = self::resolve($fwd, $t->t1);
                $t2 = self::resolve($fwd, $t->t2);
                if (!$plain || $t1 !== $t->t1 || $t2 !== $t->t2 || $t->imm !== 0 || $t->hasImm || $t->cond !== '') {
                    $b->ops[$n - 1] = new LirOp('ovf', $t->dst, $t->srcs, 0, false, $t->sym, '', $t1, $t2);
                }
            } elseif ($t->op === 'cbr') {
                $t1 = self::resolve($fwd, $t->t1);
                $t2 = self::resolve($fwd, $t->t2);
                if ($t1 === $t2) {
                    $b->ops[$n - 1] = new LirOp('br', -1, [], 0, false, '', '', $t1);
                } elseif (!$plain || $t1 !== $t->t1 || $t2 !== $t->t2 || $t->dst !== -1 || $t->sym !== '') {
                    $b->ops[$n - 1] = new LirOp('cbr', -1, $t->srcs, $t->imm, $t->hasImm, '', $t->cond, $t1, $t2);
                }
            }
        }
        self::prune($f);
        self::merge($f);
    }

    /** @param list<int> $fwd */
    private static function resolve(array $fwd, int $id): int
    {
        $hops = 0;
        while ($fwd[$id] >= 0 && $hops++ < 64) {
            $id = $fwd[$id];
        }
        return $id;
    }

    /**
     * Block id → its position in `$f->blocks`, -1 for an id no block has.
     * @return list<int>
     */
    private static function positions(LirFunc $f): array
    {
        /** @var list<int> $pos */
        $pos = [];
        $nb = $f->nextBlock;
        for ($i = 0; $i < $nb; $i++) {
            $pos[] = -1;
        }
        foreach ($f->blocks as $i => $b) {
            $pos[$b->id] = $i;
        }
        return $pos;
    }

    private static function prune(LirFunc $f): void
    {
        $pos = self::positions($f);
        /** @var list<bool> $live */
        $live = [];
        $nb = $f->nextBlock;
        for ($i = 0; $i < $nb; $i++) {
            $live[] = false;
        }
        // (a queue read front to back: only the set reached counts; see Skel::strip on `[$x]` with array_pop)
        /** @var list<int> $work */
        $work = [];
        $work[] = $f->blocks[0]->id;
        for ($h = 0; $h < \count($work); $h++) {
            $id = $work[$h];
            if ($live[$id]) {
                continue;
            }
            $live[$id] = true;
            foreach ($f->blocks[$pos[$id]]->successors() as $s) {
                $work[] = $s;
            }
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        $all = true;
        foreach ($f->blocks as $b) {
            if ($live[$b->id]) {
                $kept[] = $b;
            } else {
                $all = false;
            }
        }
        if (!$all) {
            $f->blocks = $kept;
        }
    }

    private static function merge(LirFunc $f): void
    {
        $nb = $f->nextBlock;
        /** @var list<int> $preds */
        $preds = [];
        /** @var list<bool> $gone */
        $gone = [];
        for ($i = 0; $i < $nb; $i++) {
            $preds[] = 0;
            $gone[] = false;
        }
        foreach ($f->blocks as $b) {
            foreach ($b->successors() as $s) {
                $preds[$s]++;
            }
        }
        $pos = self::positions($f);
        $entry = $f->blocks[0]->id;
        $any = false;
        foreach ($f->blocks as $b) {
            if ($gone[$b->id]) {
                continue;
            }
            while (true) {
                $n = \count($b->ops);
                $t = $b->ops[$n - 1];
                if ($t->op !== 'br') {
                    break;
                }
                $s = $t->t1;
                if ($s === $b->id || $s === $entry || $preds[$s] !== 1 || $gone[$s]) {
                    break;
                }
                \array_pop($b->ops);
                foreach ($f->blocks[$pos[$s]]->ops as $op) {
                    $b->ops[] = $op;
                }
                $gone[$s] = true;
                $any = true;
            }
        }
        if (!$any) {
            return;
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        foreach ($f->blocks as $b) {
            if (!$gone[$b->id]) {
                $kept[] = $b;
            }
        }
        $f->blocks = $kept;
    }
}
