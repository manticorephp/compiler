<?php

namespace Compile\Native;

/**
 * A two-way branch that only picks a value becomes a `sel`: `cbr T, E; T: d = op…; br J; E: d = op…; br J` (or one arm empty, `d`
 * kept) → both ops into fresh vregs, `sel d`, `br J`. An arm is at most one cheap op without effects: a load, a store, a call, a
 * division or an overflow check stays behind its branch, and so does an arm entered from elsewhere. Integer compares and values only.
 * ponytail: no cost model, a branch the predictor always gets right over one op costs about the same as the `sel`.
 */
final class IfConvert
{
    private const CHEAP = ['mov' => true, 'const' => true, 'add' => true, 'sub' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true, 'asri' => true, 'andi' => true, 'orri' => true, 'eori' => true,
        'neg' => true, 'bnot' => true];

    /** Returns whether a branch went (the emptied arms are left to {@see CfgClean}). */
    public static function run(LirFunc $f): bool
    {
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        /** @var array<int, int> $preds */
        $preds = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
            foreach ($b->successors() as $s) {
                $preds[$s] = ($preds[$s] ?? 0) + 1;
            }
        }
        $any = false;
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            $t = $n > 0 ? $b->ops[$n - 1] : null;
            if ($t === null || $t->op !== 'cbr' || $t->t1 === $t->t2 || isset($f->fpr[$t->srcs[0]])) {
                continue;
            }
            $x = self::arm($byId[$t->t1], $preds);
            $y = self::arm($byId[$t->t2], $preds);
            $jx = $x ? $byId[$t->t1]->ops[1]->t1 : -1;
            $jy = $y ? $byId[$t->t2]->ops[1]->t1 : -1;
            $px = null;
            $py = null;
            if ($x && ($jx === $t->t2 || ($y && $jx === $jy))) {
                $px = $byId[$t->t1]->ops[0];
            }
            if ($y && ($jy === $t->t1 || ($x && $jx === $jy))) {
                $py = $byId[$t->t2]->ops[0];
            }
            $p = $px ?? $py;
            if ($p === null || ($px !== null && $py !== null && $px->dst !== $py->dst) || isset($f->fpr[$p->dst])) {
                continue;
            }
            $d = $p->dst;
            $join = $px !== null ? $jx : $jy;
            // (slice, not array_pop: {@see LirBlock::$ops})
            $b->ops = $b->slice(0, $n - 1);
            $srcs = $t->srcs;
            $srcs[] = self::value($f, $b, $px, $d);
            $srcs[] = self::value($f, $b, $py, $d);
            $b->ops[] = (new LirOp('sel', $d, $srcs, $t->imm, $t->hasImm, '', $t->cond))->at($p);
            $b->ops[] = new LirOp('br', -1, [], 0, false, '', '', $join);
            $any = true;
        }
        return $any;
    }

    /** @param array<int, int> $preds */
    private static function arm(LirBlock $b, array $preds): bool
    {
        return $preds[$b->id] === 1 && \count($b->ops) === 2 && isset(self::CHEAP[$b->ops[0]->op]) && $b->ops[1]->op === 'br';
    }

    /** The vreg holding what the arm's op `$p` gives (computed at the end of `$b`); an empty arm leaves `$d` as it is. */
    private static function value(LirFunc $f, LirBlock $b, ?LirOp $p, int $d): int
    {
        if ($p === null) {
            return $d;
        }
        if ($p->op === 'mov') {
            return $p->srcs[0];
        }
        $v = $f->newVreg();
        if (isset($f->cellVregs[$d])) {
            $f->cellVregs[$v] = true;
        }
        $b->ops[] = (new LirOp($p->op, $v, $p->srcs, $p->imm, $p->hasImm, $p->sym))->at($p);
        return $v;
    }
}
