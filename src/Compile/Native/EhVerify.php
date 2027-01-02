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
        // (a library's imports, a program's library functions: in another object)
        $leaves = NativeLib::$leaving;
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
     * `$leaves`: the whole program's answer when `$fns` is a part of it (the inliner re-checks one function).
     * @param LirFunc[] $fns
     * @param ?array<string, bool> $leaves
     * @throws \RuntimeException naming caller, callee and the reason
     */
    public static function check(array $fns, ?array $leaves = null): void
    {
        $leaves ??= self::leaves($fns);
        /** @var string[] $bad every violation (a big program meets several at once), the first 40 */
        $bad = [];
        foreach ($fns as $f) {
            foreach (Skel::view($f) as $b) {
                foreach ($b->ops as $i => $op) {
                    if ($op->isCall() && self::callLeaves($op, $leaves) === true && ($b->ops[$i + 1]->op ?? '') !== 'chkexc' && \count($bad) < 40) {
                        $bad[] = $f->symbol . ' calls ' . $op->sym;
                    }
                }
            }
        }
        if ($bad !== []) {
            throw new \RuntimeException('native: EhVerify: ' . \implode('; ', $bad) . ', which can return with an exception pending, without a chkexc');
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
        // (block id → position and liveness as lists over the ids, not maps: this runs over every body twice)
        $nb = $f->nextBlock;
        /** @var list<int> $pos */
        $pos = [];
        /** @var list<int> $live (ints, not bools: see {@see exits}) */
        $live = [];
        for ($i = 0; $i < $nb; $i++) {
            $pos[] = -1;
            $live[] = 0;
        }
        foreach ($f->blocks as $i => $b) {
            $pos[$b->id] = $i;
        }
        // (a queue read front to back: only the set reached counts; see Skel::strip on `[$x]` with array_pop)
        /** @var list<int> $work */
        $work = [];
        $work[] = $f->blocks[0]->id;
        $n = 0;
        for ($h = 0; $h < \count($work); $h++) {
            $id = $work[$h];
            if ($live[$id] === 1) {
                continue;
            }
            $live[$id] = 1;
            $n++;
            foreach ($f->blocks[$pos[$id]]->successors() as $s) {
                $work[] = $s;
            }
        }
        if ($n === \count($f->blocks)) {
            return;
        }
        /** @var LirBlock[] $kept */
        $kept = [];
        foreach ($f->blocks as $b) {
            if ($live[$b->id] === 1) {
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
                $next->ops = $cur->slice($at + 1);
                $cur->ops = $cur->slice(0, $at + 1);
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
                $next->ops = $cur->slice($at + 1);
                $cur->ops = $cur->slice(0, $at + 1);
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
    public static function callLeaves(LirOp $op, array $leaves): ?bool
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

    public const CLEAR = 0;
    public const PENDING = 1;
    public const MAYBE = 2;

    /**
     * The pending-exception state at each `ret` of `$f`, entered with x28 clear (code runs only while it
     * is): {@see CLEAR} on every path, {@see PENDING} on every path, else {@see MAYBE}. Forward must-analysis:
     * `setexc` → pending, `takeexc` → clear, a call that may leave → maybe; a `chkexc` sends pending down
     * its landing edge and clear down its continue edge. The inliner sends each ret straight to the call
     * site's continuation, its landing, or its kept check.
     * @param array<string, bool> $leaves
     * @return array<int, int> ret block id → state
     */
    public static function retStates(LirFunc $f, array $leaves): array
    {
        $blocks = Skel::view($f);
        /** @var array<int, int> $index */
        $index = [];
        foreach ($blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int> $in block position → state on entry */
        $in = [0 => self::CLEAR];
        /** @var int[] $work */
        $work = [0];
        /** @var array<int, int> $out */
        $out = [];
        while (\count($work) > 0) {
            $bi = \array_pop($work);
            $s = $in[$bi];
            $b = $blocks[$bi];
            foreach ($b->ops as $op) {
                if ($op->op === 'setexc') {
                    // cond 'r' puts back what a takeexc saved: a function entered clear saved nothing (as in {@see exits})
                    if ($op->cond !== 'r') {
                        $s = self::PENDING;
                    }
                } elseif ($op->op === 'takeexc') {
                    $s = self::CLEAR;
                } elseif ($op->isCall() && self::callLeaves($op, $leaves) === true) {
                    $s = self::MAYBE;
                } elseif ($op->op === 'ret') {
                    $out[$b->id] = $s;
                } elseif ($op->op === 'chkexc') {
                    self::meet($in, $work, $index[$op->t1], self::PENDING);
                    self::meet($in, $work, $index[$op->t2], self::CLEAR);
                    continue 2;
                }
            }
            foreach ($b->successors() as $t) {
                self::meet($in, $work, $index[$t], $s);
            }
        }
        return $out;
    }

    /**
     * @param array<int, int> $in
     * @param int[] $work
     */
    private static function meet(array &$in, array &$work, int $to, int $s): void
    {
        if (!isset($in[$to])) {
            $in[$to] = $s;
            $work[] = $to;
        } elseif ($in[$to] !== $s && $in[$to] !== self::MAYBE) {
            $in[$to] = self::MAYBE;
            $work[] = $to;
        }
    }

    /** @param array<string, bool> $leaves */
    private static function exits(LirFunc $f, array $leaves): bool
    {
        $blocks = Skel::view($f);
        /** @var array<int, int> $index */
        $index = [];
        foreach ($blocks as $i => $b) {
            $index[$b->id] = $i;
        }
        /** @var array<int, int> $pend block position → 1 when xexc may be nonzero on entry, 0 when not (set = reached); ints, not bools: a bool array element has no stable representation across the self-build */
        $pend = [0 => 0];
        /** @var int[] $work */
        $work = [0];
        while (\count($work) > 0) {
            $bi = \array_pop($work);
            $p = $pend[$bi] === 1;
            $prev = null;
            foreach ($blocks[$bi]->ops as $op) {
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
            foreach ($blocks[$bi]->successors() as $s) {
                self::flow($pend, $work, $index[$s], $p);
            }
        }
        return false;
    }

    /**
     * @param array<int, int> $pend
     * @param int[] $work
     */
    private static function flow(array &$pend, array &$work, int $to, bool $p): void
    {
        if (!isset($pend[$to])) {
            $pend[$to] = $p ? 1 : 0;
            $work[] = $to;
        } elseif ($p && $pend[$to] === 0) {
            $pend[$to] = 1;
            $work[] = $to;
        }
    }
}
