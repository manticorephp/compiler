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
                    if ($op->isCall() && self::callLeaves($op, $leaves) === true && ($b->ops[$i + 1]->op ?? '') !== 'chkexc') {
                        throw new \RuntimeException('native: EhVerify: ' . $f->symbol . ' calls ' . $op->sym
                            . ', which can return with an exception pending, without a chkexc');
                    }
                }
            }
        }
    }

    /**
     * Lower checks after every call; drop the check (`chkexc` → `br` to its continuation) after a call
     * to a function that never leaves. The pads only those checks reached become unreachable.
     * @param array<string, bool> $leaves
     */
    public static function strip(LirFunc $f, array $leaves): void
    {
        foreach ($f->blocks as $b) {
            $n = \count($b->ops);
            if ($n < 2) {
                continue;
            }
            $t = $b->ops[$n - 1];
            $c = $b->ops[$n - 2];
            if ($t->op === 'chkexc' && $c->isCall() && self::callLeaves($c, $leaves) === false) {
                $b->ops[$n - 1] = new LirOp('br', -1, [], 0, false, '', '', $t->t2);
            }
        }
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        /** @var array<int, bool> $live */
        $live = [];
        /** @var int[] $work */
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

    /**
     * A cleanup function (runtime helper, drop fn) goes on after a callee that leaves an exception pending:
     * each such call without a check gets `chkexc c, c`, which satisfies {@see check} and changes no fact.
     * Answers whether any was added.
     * @param array<string, bool> $leaves
     */
    public static function tolerate(LirFunc $f, array $leaves): bool
    {
        $any = false;
        /** @var LirBlock[] $out */
        $out = [];
        foreach ($f->blocks as $b) {
            $cur = $b;
            while (true) {
                $at = -1;
                foreach ($cur->ops as $i => $op) {
                    if ($op->isCall() && self::callLeaves($op, $leaves) === true && ($cur->ops[$i + 1]->op ?? '') !== 'chkexc') {
                        $at = $i;
                        break;
                    }
                }
                $out[] = $cur;
                if ($at < 0) {
                    break;
                }
                $any = true;
                $next = $f->newBlock();
                $next->ops = \array_slice($cur->ops, $at + 1);
                $cur->ops = \array_slice($cur->ops, 0, $at + 1);
                $cur->ops[] = new LirOp('chkexc', -1, [], 0, false, '', '', $next->id, $next->id);
                $cur = $next;
            }
        }
        $f->blocks = $out;
        return $any;
    }

    /**
     * NBE_EH_ASSERT=1: after every call to a function of the program judged nothrow that has no
     * `chkexc`, test x28 and, if it is set, write `EH ASSERT: exception set after nothrow call to <sym>`
     * to stderr and trap — the run-time twin of {@see check} (`MANTICORE_EH_ASSERT`'s message).
     * @param array<string, bool> $leaves
     * @param array<string, string> $data the messages, added as data symbols
     */
    public static function assertNothrow(LirFunc $f, array $leaves, array &$data = []): void
    {
        /** @var LirBlock[] $out */
        $out = [];
        /** @var array<string, LirBlock> $fail callee → its failure block */
        $fail = [];
        foreach ($f->blocks as $b) {
            $cur = $b;
            while (true) {
                $at = -1;
                foreach ($cur->ops as $i => $op) {
                    if ($op->isCall() && self::callLeaves($op, $leaves) === false && ($cur->ops[$i + 1]->op ?? '') !== 'chkexc') {
                        $at = $i;
                        break;
                    }
                }
                $out[] = $cur;
                if ($at < 0) {
                    break;
                }
                $callee = $cur->ops[$at]->sym;
                if (!isset($fail[$callee])) {
                    $m = 'EH ASSERT: exception set after nothrow call to ' . $callee . "\n";
                    $sym = 'nrt_ea_' . \substr(\md5($m), 0, 12);
                    $data[$sym] = $m;
                    $t = $f->newBlock();
                    $a = $f->newVreg();
                    $fd = $f->newVreg();
                    $n = $f->newVreg();
                    $t->ops[] = new LirOp('const', $fd, [], 2);
                    $t->ops[] = new LirOp('adr', $a, [], 0, false, $sym);
                    $t->ops[] = new LirOp('const', $n, [], \strlen($m));
                    $t->ops[] = new LirOp('call', -1, [$fd, $a, $n], 0, false, 'write');
                    $t->ops[] = new LirOp('trap');
                    $fail[$callee] = $t;
                }
                $trap = $fail[$callee];
                $next = $f->newBlock();
                $next->ops = \array_slice($cur->ops, $at + 1);
                $cur->ops = \array_slice($cur->ops, 0, $at + 1);
                $cur->ops[] = new LirOp('chkexc', -1, [], 0, false, '', '', $trap->id, $next->id);
                $cur = $next;
            }
        }
        foreach ($fail as $t) {
            $out[] = $t;
        }
        $f->blocks = $out;
    }

    /**
     * May call `$op` return with an exception pending? Its `sym` names the callee, or for a `calli`
     * every possible target, comma-separated. null: a callee outside the program (libc, never leaves)
     * or an indirect call with no target list.
     * @param array<string, bool> $leaves
     */
    private static function callLeaves(LirOp $op, array $leaves): ?bool
    {
        if ($op->sym === '') {
            return null;
        }
        $any = false;
        foreach (\explode(',', $op->sym) as $s) {
            if (!isset($leaves[$s])) {
                return null;
            }
            $any = $any || $leaves[$s];
        }
        return $any;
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
            $prev = null;
            foreach ($f->blocks[$bi]->ops as $op) {
                $last = $prev;
                $prev = $op;
                if ($op->op === 'setexc') {
                    // cond 'r': puts back what a takeexc saved — nothing, when the function was entered clear
                    $p = $p || $op->cond !== 'r';
                } elseif ($op->op === 'takeexc') {
                    $p = false;
                } elseif ($op->isCall() && self::callLeaves($op, $leaves) === true) {
                    $p = true;
                } elseif ($op->op === 'ret') {
                    if ($p) {
                        return true;
                    }
                } elseif ($op->op === 'chkexc') {
                    // The check after a call that never leaves is stripped ({@see strip}): its pad is dead.
                    if ($last === null || !$last->isCall() || self::callLeaves($last, $leaves) !== false) {
                        self::flow($pend, $work, $index[$op->t1], $p);
                    }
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
