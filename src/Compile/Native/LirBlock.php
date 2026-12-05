<?php

namespace Compile\Native;

final class LirBlock
{
    /**
     * @var list<LirOp> Stored only from typed loops over this slot ({@see slice}), never from a prelude array helper nor
     * from a method's array parameter: in a program this big the helpers answer a cell-element array, a parameter takes
     * the element type of every call site (a reflection trampoline's cell argument included), and one such store
     * erased the slot to cells program-wide — every op read a cell read, every `$op->srcs` a fresh cellified copy.
     */
    public array $ops = [];
    /** Of a parked function's skeleton block ({@see LirFunc::$parked}): the full block's op count toward {@see Inline::size} */
    public int $w = 0;

    public function __construct(public readonly int $id)
    {
    }

    /**
     * The ops `[$from .. $to)` ($to < 0: to the end), op `$skip` left out.
     * @return list<LirOp>
     */
    public function slice(int $from, int $to = -1, int $skip = -1): array
    {
        $n = $to < 0 ? \count($this->ops) : $to;
        /** @var list<LirOp> $out */
        $out = [];
        for ($i = $from; $i < $n; $i++) {
            if ($i !== $skip) {
                $out[] = $this->ops[$i];
            }
        }
        return $out;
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
