<?php

namespace Compile\Native;

/** `Program::linkParallel`'s ready functions: a binary max-heap of indexes by priority, ties to the lower index. */
final class ReadyHeap
{
    /** @var list<int> */
    private array $h = [];

    /** @param list<int> $prio index → priority */
    public function __construct(private readonly array $prio)
    {
    }

    public function empty(): bool
    {
        return $this->h === [];
    }

    private function above(int $a, int $b): bool
    {
        $pa = $this->prio[$a];
        $pb = $this->prio[$b];
        return $pa > $pb || ($pa === $pb && $a < $b);
    }

    /** The index {@see pop} would answer, still held. */
    public function top(): int
    {
        return $this->h[0];
    }

    public function push(int $i): void
    {
        $k = \count($this->h);
        $this->h[] = $i;
        while ($k > 0) {
            $up = \intdiv($k - 1, 2);
            if (!$this->above($this->h[$k], $this->h[$up])) {
                break;
            }
            $t = $this->h[$up];
            $this->h[$up] = $this->h[$k];
            $this->h[$k] = $t;
            $k = $up;
        }
    }

    public function pop(): int
    {
        $top = $this->h[0];
        $last = \array_pop($this->h);
        $n = \count($this->h);
        if ($n > 0) {
            $this->h[0] = (int)$last;
            $k = 0;
            while (true) {
                $l = 2 * $k + 1;
                if ($l >= $n) {
                    break;
                }
                $c = $l + 1 < $n && $this->above($this->h[$l + 1], $this->h[$l]) ? $l + 1 : $l;
                if (!$this->above($this->h[$c], $this->h[$k])) {
                    break;
                }
                $t = $this->h[$c];
                $this->h[$c] = $this->h[$k];
                $this->h[$k] = $t;
                $k = $c;
            }
        }
        return $top;
    }
}
