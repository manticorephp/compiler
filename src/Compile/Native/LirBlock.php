<?php

namespace Compile\Native;

final class LirBlock
{
    /** @var LirOp[] */
    public array $ops = [];

    public function __construct(public readonly int $id)
    {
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
