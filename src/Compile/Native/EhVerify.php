<?php

namespace Compile\Native;

/**
 * Soundness net for the pending-exception register (docs/design/native/exceptions.md §2):
 * `leaves(f)` = some path reaches a `ret` of `f` with `xexc` possibly nonzero — from a `setexc`, or
 * from a call to a function that leaves, with no `takeexc` after it. Forward may-analysis per
 * function, fixpoint over the program's call graph. A `chkexc` sends the "pending" fact down its
 * landing edge only and "clear" down its continue edge. Every `call` to a leaving function must be
 * followed by a `chkexc`; anything else is a compile error, because code would run on after a throw.
 * Symbols outside the program (libc) never leave: x28 is callee-saved.
 */
final class EhVerify
{
    /**
     * @param LirFunc[] $fns
     * @return array<string, bool> symbol → may exit with an exception pending
     */
    public static function leaves(array $fns): array
    {
        /** @var array<string, bool> $leaves */
        $leaves = [];
        foreach ($fns as $f) {
            $leaves[$f->symbol] = false;
        }
        do {
            $changed = false;
            foreach ($fns as $f) {
                if (!$leaves[$f->symbol] && self::exits($f, $leaves)) {
                    $leaves[$f->symbol] = true;
                    $changed = true;
                }
            }
        } while ($changed);
        return $leaves;
    }

    /**
     * @param LirFunc[] $fns
     * @throws \RuntimeException naming caller, callee and the reason
     */
    public static function check(array $fns): void
    {
        $leaves = self::leaves($fns);
        foreach ($fns as $f) {
            foreach ($f->blocks as $b) {
                foreach ($b->ops as $i => $op) {
                    if ($op->isCall() && ($leaves[$op->sym] ?? false) && ($b->ops[$i + 1]->op ?? '') !== 'chkexc') {
                        throw new \RuntimeException('native: EhVerify: ' . $f->symbol . ' calls ' . $op->sym
                            . ', which can return with an exception pending, without a chkexc');
                    }
                }
            }
        }
    }

    /**
     * NBE_EH_ASSERT=1: after every call to a function of the program judged nothrow that has no
     * `chkexc`, test x28 and trap if it is set — the run-time twin of {@see check}.
     * @param array<string, bool> $leaves
     */
    public static function assertNothrow(LirFunc $f, array $leaves): void
    {
        /** @var LirBlock[] $out */
        $out = [];
        $trap = null;
        foreach ($f->blocks as $b) {
            $cur = $b;
            while (true) {
                $at = -1;
                foreach ($cur->ops as $i => $op) {
                    if ($op->isCall() && isset($leaves[$op->sym]) && !$leaves[$op->sym] && ($cur->ops[$i + 1]->op ?? '') !== 'chkexc') {
                        $at = $i;
                        break;
                    }
                }
                $out[] = $cur;
                if ($at < 0) {
                    break;
                }
                if ($trap === null) {
                    $trap = $f->newBlock();
                    $trap->ops[] = new LirOp('trap');
                }
                $next = $f->newBlock();
                $next->ops = \array_slice($cur->ops, $at + 1);
                $cur->ops = \array_slice($cur->ops, 0, $at + 1);
                $cur->ops[] = new LirOp('chkexc', -1, [], 0, false, '', '', $trap->id, $next->id);
                $cur = $next;
            }
        }
        if ($trap !== null) {
            $out[] = $trap;
        }
        $f->blocks = $out;
    }

    /** @param array<string, bool> $leaves */
    private static function exits(LirFunc $f, array $leaves): bool
    {
        /** @var array<int, int> $index */
        $index = [];
        foreach ($f->blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, bool> $pend block position → xexc may be nonzero on entry (set = reached) */
        $pend = [0 => false];
        /** @var int[] $work */
        $work = [0];
        while (\count($work) > 0) {
            $bi = \array_pop($work);
            $p = $pend[$bi];
            foreach ($f->blocks[$bi]->ops as $op) {
                if ($op->op === 'setexc') {
                    $p = true;
                } elseif ($op->op === 'takeexc') {
                    $p = false;
                } elseif ($op->isCall() && ($leaves[$op->sym] ?? false)) {
                    $p = true;
                } elseif ($op->op === 'ret') {
                    if ($p) {
                        return true;
                    }
                } elseif ($op->op === 'chkexc') {
                    self::flow($pend, $work, $index[$op->t1], $p);
                    self::flow($pend, $work, $index[$op->t2], false);
                    continue 2;
                }
            }
            foreach ($f->blocks[$bi]->successors() as $s) {
                self::flow($pend, $work, $index[$s], $p);
            }
        }
        return false;
    }

    /**
     * @param array<int, bool> $pend
     * @param int[] $work
     */
    private static function flow(array &$pend, array &$work, int $to, bool $p): void
    {
        if (!isset($pend[$to])) {
            $pend[$to] = $p;
            $work[] = $to;
        } elseif ($p && !$pend[$to]) {
            $pend[$to] = true;
            $work[] = $to;
        }
    }
}
