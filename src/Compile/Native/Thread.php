<?php

namespace Compile\Native;

/**
 * Jump threading over a constant condition: a block `B` = [`const` ops…, `cbr v cond imm`] and a predecessor `P` that
 * ends `br B` after setting `v` by a `const` (no later write of `v` in `P`): `P` takes copies of `B`'s constants and
 * branches straight to the target the constant picks. The subtype bit of an unboxed `int|float` is such a `v`
 * (docs/design/numeric-union.md): each path that knows its subtype skips the re-test, as LLVM's jump threading does.
 * Linear: each block is threaded at most {@see ROUNDS} times. `B` stays for its other predecessors; CfgClean drops it
 * when none is left.
 */
final class Thread
{
    private const ROUNDS = 4;

    public static function run(LirFunc $f): void
    {
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $changed = false;
            foreach ($f->blocks as $p) {
                $n = \count($p->ops);
                if ($n === 0 || $p->ops[$n - 1]->op !== 'br') {
                    continue;
                }
                $b = $byId[$p->ops[$n - 1]->t1] ?? null;
                if ($b === null || $b === $p) {
                    continue;
                }
                $to = self::target($p, $b);
                if ($to < 0) {
                    continue;
                }
                $m = \count($b->ops);
                \array_pop($p->ops);
                for ($i = 0; $i < $m - 1; $i++) {
                    $o = $b->ops[$i];
                    $p->ops[] = (new LirOp('const', $o->dst, [], $o->imm))->at($o);
                }
                $p->ops[] = (new LirOp('br', -1, [], 0, false, '', '', $to))->at($b->ops[$m - 1]);
                $changed = true;
            }
            if (!$changed) {
                return;
            }
        }
    }

    /** The block `b`'s `cbr` sends `p` to (it set the tested vreg to a constant), -1 when that is not known. */
    private static function target(LirBlock $p, LirBlock $b): int
    {
        $m = \count($b->ops);
        if ($m === 0) {
            return -1;
        }
        $t = $b->ops[$m - 1];
        if ($t->op !== 'cbr' || !$t->hasImm || \count($t->srcs) !== 1) {
            return -1;
        }
        $v = $t->srcs[0];
        for ($i = 0; $i < $m - 1; $i++) {
            $o = $b->ops[$i];
            if ($o->op !== 'const' || $o->dst === $v) {
                return -1;
            }
        }
        // the last write of `v` in `p`
        for ($i = \count($p->ops) - 2; $i >= 0; $i--) {
            $o = $p->ops[$i];
            if ($o->dst === $v) {
                if ($o->op !== 'const') {
                    return -1;
                }
                $k = $o->imm;
                $c = $t->imm;
                $yes = match ($t->cond) {
                    'eq' => $k === $c,
                    'ne' => $k !== $c,
                    'lt' => $k < $c,
                    'le' => $k <= $c,
                    'gt' => $k > $c,
                    'ge' => $k >= $c,
                    default => null,
                };
                if ($yes === null) {
                    return -1;
                }
                return $yes ? $t->t1 : $t->t2;
            }
        }
        return -1;
    }
}
