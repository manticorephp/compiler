<?php

namespace Compile\Native;

/**
 * `t = op …; mov d, t` with t a single-def single-use temp → `d = op …`
 * (when nothing between reads or writes d). Removes the phi-like copies at
 * ternary joins and call results moved into locals. Across a `chkexc` too: `t = call; chkexc L, C`
 * with `mov d, t` in C (whose only predecessor is the check) becomes `d = call` when `d` is not
 * live into the landing L — on the exceptional edge `d` would hold the call's garbage x0.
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
        self::forwardCopies($f, $defs, $uses);
        foreach ($f->blocks as $b) {
            // (in place: the block, not a copy of its ops, travels to clear — {@see LirBlock::$ops})
            $n = \count($b->ops);
            /** @var array<int, int> $defAt temp → index of its def in this block */
            $defAt = [];
            for ($i = 0; $i < $n; $i++) {
                $op = $b->ops[$i];
                if ($op->op === 'mov') {
                    $t = $op->srcs[0];
                    $d = $op->dst;
                    if ($t !== $d && ($defs[$t] ?? 0) === 1 && ($uses[$t] ?? 0) === 1 && isset($defAt[$t])
                        && self::clear($b, $defAt[$t] + 1, $i, $d)) {
                        $p = $b->ops[$defAt[$t]];
                        $b->ops[$defAt[$t]] = new LirOp($p->op, $d, $p->srcs, $p->imm, $p->hasImm, $p->sym, $p->cond, $p->t1, $p->t2);
                        $b->ops[$i] = new LirOp('nop');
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
            foreach ($b->ops as $op) {
                if ($op->op !== 'nop') {
                    $kept[] = $op;
                }
            }
            $b->ops = $kept;
        }
        self::acrossChecks($f, $defs, $uses);
    }

    /**
     * `x = mov s` with x single-def single-use, read later in the same block with no def of `s` between:
     * the reader takes `s` and the copy goes (the copies SlotPromote leaves around an inlined by-ref body).
     * @param array<int, int> $defs
     * @param array<int, int> $uses
     */
    private static function forwardCopies(LirFunc $f, array &$defs, array &$uses): void
    {
        foreach ($f->blocks as $b) {
            $ops = $b->ops;
            $n = \count($ops);
            $changed = false;
            for ($i = 0; $i < $n; $i++) {
                $op = $ops[$i];
                if ($op->op !== 'mov') {
                    continue;
                }
                $x = $op->dst;
                $src = $op->srcs[0];
                if ($x === $src || ($defs[$x] ?? 0) !== 1 || ($uses[$x] ?? 0) !== 1 || isset($f->fpr[$x]) !== isset($f->fpr[$src])) {
                    continue;
                }
                for ($j = $i + 1; $j < $n; $j++) {
                    $o = $ops[$j];
                    if (\in_array($x, $o->srcs, true)) {
                        /** @var int[] $srcs */
                        $srcs = [];
                        foreach ($o->srcs as $v) {
                            $srcs[] = $v === $x ? $src : $v;
                        }
                        $ops[$j] = new LirOp($o->op, $o->dst, $srcs, $o->imm, $o->hasImm, $o->sym, $o->cond, $o->t1, $o->t2);
                        $ops[$i] = new LirOp('nop');
                        $defs[$x] = 0;
                        $uses[$x] = 0;
                        $changed = true;
                        break;
                    }
                    if ($o->dst === $src || $o->dst === $x) {
                        break;
                    }
                }
            }
            if ($changed) {
                /** @var LirOp[] $kept */
                $kept = [];
                foreach ($ops as $o) {
                    if ($o->op !== 'nop') {
                        $kept[] = $o;
                    }
                }
                $b->ops = $kept;
            }
        }
    }

    /**
     * @param array<int, int> $defs
     * @param array<int, int> $uses
     */
    private static function acrossChecks(LirFunc $f, array $defs, array $uses): void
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
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            if ($n < 2 || $b->ops[$n - 1]->op !== 'chkexc' || !$b->ops[$n - 2]->isCall()) {
                continue;
            }
            $chk = $b->ops[$n - 1];
            $call = $b->ops[$n - 2];
            $t = $call->dst;
            $c = $byId[$chk->t2] ?? null;
            if ($t < 0 || $c === null || ($preds[$c->id] ?? 0) !== 1 || ($defs[$t] ?? 0) !== 1 || ($uses[$t] ?? 0) !== 1) {
                continue;
            }
            foreach ($c->ops as $i => $op) {
                if ($op->op === 'mov' && $op->srcs[0] === $t) {
                    $d = $op->dst;
                    if ($d !== $t && isset($f->fpr[$d]) === isset($f->fpr[$t]) && self::clear($c, 0, $i, $d) && !self::liveIn($byId, $chk->t1, $d)) {
                        $b->ops[$n - 2] = new LirOp($call->op, $d, $call->srcs, $call->imm, $call->hasImm, $call->sym, $call->cond, $call->t1, $call->t2);
                        $c->ops = $c->slice(0, -1, $i);
                    }
                    break;
                }
                if (\in_array($t, $op->srcs, true)) {
                    break;
                }
            }
        }
    }

    /**
     * Is `$v` read on some path from block `$from` before it is written?
     * @param array<int, LirBlock> $byId
     */
    private static function liveIn(array $byId, int $from, int $v): bool
    {
        /** @var array<int, bool> $seen */
        $seen = [];
        /** @var int[] $work */
        $work = [$from];
        while (\count($work) > 0) {
            $id = \array_pop($work);
            if (isset($seen[$id]) || !isset($byId[$id])) {
                continue;
            }
            $seen[$id] = true;
            $b = $byId[$id];
            $killed = false;
            foreach ($b->ops as $op) {
                if (\in_array($v, $op->srcs, true)) {
                    return true;
                }
                if ($op->dst === $v) {
                    $killed = true;
                    break;
                }
            }
            if (!$killed) {
                foreach ($b->successors() as $s) {
                    $work[] = $s;
                }
            }
        }
        return false;
    }

    /** (The block, not its ops: an array parameter takes every call site's element type, {@see LirBlock::$ops}.) */
    private static function clear(LirBlock $b, int $from, int $to, int $d): bool
    {
        for ($j = $from; $j < $to; $j++) {
            $o = $b->ops[$j];
            if ($o->dst === $d || \in_array($d, $o->srcs, true)) {
                return false;
            }
        }
        return true;
    }
}
