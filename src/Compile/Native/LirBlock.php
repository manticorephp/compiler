<?php

namespace Compile\Native;

final class LirBlock
{
    /**
     * @var list<LirOp> Stored only from typed loops ({@see slice}, {@see concat}), never from a prelude array helper: in a
     * program this big those answer a cell-element array, and one such store erased the slot to cells program-wide.
     */
    public array $ops = [];
    /** Of a parked function's skeleton block ({@see LirFunc::$parked}): the full block's op count toward {@see Inline::size} */
    public int $w = 0;

    public function __construct(public readonly int $id)
    {
    }

    /**
     * `$ops[$from .. $to)` ($to < 0: to the end).
     * @param list<LirOp> $ops
     * @return list<LirOp>
     */
    public static function slice(array $ops, int $from, int $to = -1): array
    {
        $n = $to < 0 ? \count($ops) : $to;
        /** @var list<LirOp> $out */
        $out = [];
        for ($i = $from; $i < $n; $i++) {
            $out[] = $ops[$i];
        }
        return $out;
    }

    /**
     * @param list<LirOp> $a
     * @param list<LirOp> $b
     * @return list<LirOp>
     */
    public static function concat(array $a, array $b): array
    {
        foreach ($b as $op) {
            $a[] = $op;
        }
        return $a;
    }

    public function terminated(): bool
    {
        $n = \count($this->ops);
        return $n > 0 && $this->ops[$n - 1]->isTerminator();
    }

    /** @return int[] */
    public function successors(): array
    {
        $n = \count($this->ops);
        if ($n === 0) {
            return [];
        }
        $t = $this->ops[$n - 1];
        if ($t->op === 'br') {
            return [$t->t1];
        }
        if ($t->op === 'cbr' || $t->op === 'chkexc' || $t->op === 'ovf') {
            return [$t->t1, $t->t2];
        }
        return [];
    }
}
