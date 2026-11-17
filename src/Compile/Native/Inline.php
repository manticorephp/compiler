<?php

namespace Compile\Native;

/**
 * LIR inliner (docs/design/native/inliner.md): one bottom-up sweep over the program's call graph.
 * {@see order} lists the functions callees first (Tarjan SCCs); `Program::link` inlines into each
 * function the call sites whose callee is already final, then optimizes it once.
 */
final class Inline
{
    /** @var array<string, LirFunc> symbol → function */
    private array $bySym = [];
    /** @var array<string, int> symbol → its SCC id (Tarjan) */
    private array $scc = [];
    /** @var array<string, bool> symbol → member of a non-trivial SCC, or calls itself */
    private array $recursive = [];
    /** @var LirFunc[] callees first */
    private array $order = [];
    /** @var array<string, int> */
    private array $index = [];
    /** @var array<string, int> */
    private array $low = [];
    /** @var string[] */
    private array $stack = [];
    /** @var array<string, bool> */
    private array $onStack = [];
    private int $counter = 0;
    private int $sccCount = 0;

    /** @param LirFunc[] $fns */
    public function __construct(array $fns)
    {
        foreach ($fns as $f) {
            $this->bySym[$f->symbol] = $f;
        }
        foreach ($fns as $f) {
            if (!isset($this->index[$f->symbol])) {
                $this->strong($f->symbol);
            }
        }
    }

    /** @return LirFunc[] every function, callees before callers (an SCC's members together) */
    public function order(): array
    {
        return $this->order;
    }

    public function isRecursive(string $sym): bool
    {
        return $this->recursive[$sym] ?? false;
    }

    /**
     * Program functions `$op` may call: its `call` symbol, or a `calli`'s target list.
     * @return string[]
     */
    public static function callees(LirOp $op): array
    {
        if (!$op->isCall() || $op->sym === '') {
            return [];
        }
        return $op->op === 'calli' ? \explode(',', $op->sym) : [$op->sym];
    }

    private function strong(string $v): void
    {
        $this->index[$v] = $this->counter;
        $this->low[$v] = $this->counter;
        $this->counter++;
        $this->stack[] = $v;
        $this->onStack[$v] = true;
        foreach ($this->bySym[$v]->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach (self::callees($op) as $w) {
                    if (!isset($this->bySym[$w])) {
                        continue;
                    }
                    if ($w === $v) {
                        $this->recursive[$v] = true;
                    }
                    if (!isset($this->index[$w])) {
                        $this->strong($w);
                        $this->low[$v] = \min($this->low[$v], $this->low[$w]);
                    } elseif ($this->onStack[$w] ?? false) {
                        $this->low[$v] = \min($this->low[$v], $this->index[$w]);
                    }
                }
            }
        }
        if ($this->low[$v] !== $this->index[$v]) {
            return;
        }
        /** @var string[] $members */
        $members = [];
        do {
            $w = \array_pop($this->stack);
            $this->onStack[$w] = false;
            $this->scc[$w] = $this->sccCount;
            $members[] = $w;
        } while ($w !== $v);
        $this->sccCount++;
        foreach ($members as $m) {
            if (\count($members) > 1) {
                $this->recursive[$m] = true;
            }
            $this->order[] = $this->bySym[$m];
        }
    }
}
