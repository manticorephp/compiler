<?php
// @allow-undefined-traps
// a branch guarded by `instanceof` of a class the program does not declare is dead: it is not lowered

final class Rd
{
    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return ['prefix' => 'p'];
    }

    public function ping(): int
    {
        return 1;
    }
}

final class Ad
{
    public function __construct(private object $redis)
    {
    }

    public function clear(): int
    {
        $n = 0;
        if ($this->redis instanceof \Predis\ClientInterface) {
            $prefix = $this->redis->getOptions()->prefix ? $this->redis->getOptions()->prefix->getPrefix() : '';
            $n = \strlen($prefix ?? '');
        } elseif ($this->redis instanceof Rd) {
            $n = $this->redis->ping() + 4;
        }
        return $n;
    }

    public function flag(): int
    {
        if ($this->redis instanceof \Predis\ClientInterface && $this->redis->getOptions()->exceptions) {
            return 9;
        }
        return 2;
    }
}

$a = new Ad(new Rd());
echo $a->clear(), ' ', $a->flag(), "\n";
