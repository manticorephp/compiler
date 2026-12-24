<?php

namespace Compile\Native;

/**
 * A two-way branch that only picks a value becomes a `sel`: `cbr T, E; T: d = op…; br J; E: d = op…; br J` (or one arm empty, `d`
 * kept) → both ops into fresh vregs, `sel d`, `br J`. An arm is at most one cheap op without effects: a load, a store, a call, a
 * division or an overflow check stays behind its branch, and so does an arm entered from elsewhere. Integer compares and values only.
 * Made for selection only ({@see Program::select}), on a copy: the optimized body stays free of `sel`, so a caller that inlines it still
 * folds the condition and reads the value's range off the branch.
 * ponytail: no cost model, a branch the predictor always gets right over one op costs about the same as the `sel`.
 */
final class IfConvert
{
    private const CHEAP = ['mov' => true, 'const' => true, 'add' => true, 'sub' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true, 'asri' => true, 'andi' => true, 'orri' => true, 'eori' => true,
        'neg' => true, 'bnot' => true];

    /** `$f` itself when nothing converts, else a converted copy. */
    public static function run(LirFunc $f): LirFunc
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
        $g = null;
        foreach ($f->blocks as $i => $b) {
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
            $g ??= self::copy($f);
            // (an arm ends in a `br`, so the copy's arms are still the original's)
            $c = $g->blocks[$i];
            $c->ops = $b->slice(0, $n - 1);
            $srcs = $t->srcs;
            $srcs[] = self::value($g, $c, $px, $d);
            $srcs[] = self::value($g, $c, $py, $d);
            $c->ops[] = (new LirOp('sel', $d, $srcs, $t->imm, $t->hasImm, '', $t->cond))->at($p);
            $c->ops[] = new LirOp('br', -1, [], 0, false, '', '', $join);
        }
        if ($g === null) {
            return $f;
        }
        CfgClean::run($g);
        Dce::run($g);
        return $g;
    }

    /** `$f` with blocks of its own (the ops, never written in place, are shared). */
    private static function copy(LirFunc $f): LirFunc
    {
        $g = new LirFunc($f->name, $f->symbol);
        foreach ($f->blocks as $b) {
            $n = new LirBlock($b->id);
            $n->ops = $b->ops;
            $g->blocks[] = $n;
        }
        $g->nextVreg = $f->nextVreg;
        $g->nextBlock = $f->nextBlock;
        $g->fpr = $f->fpr;
        $g->frameSlots = $f->frameSlots;
        $g->cellVregs = $f->cellVregs;
        $g->inlined = $f->inlined;
        $g->file = $f->file;
        $g->scopes = $f->scopes;
        return $g;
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
