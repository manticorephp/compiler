<?php
// A by-value capture a reference-keeping dynamic target may bind lives in a box (symfony ContractsTrait $pool).
class Keeper { public $r; public function keep($a, &$x): void { $this->r = &$x; } }
class Pool { public function __construct(public string $n) {} }
final class Cache {
    private ?\Closure $wrapper = null;
    public function setWrapper(\Closure $w): void { $this->wrapper = $w; }
    public function get(Pool $pool, string $key): string
    {
        $f = function (string $item) use ($pool, $key) {
            return ($this->wrapper)($item, $pool) . ':' . $key . ':' . $pool->n;
        };
        return $f('it');
    }
}
$c = new Cache();
$c->setWrapper(fn (string $i, Pool $p) => $i . '@' . $p->n);
echo $c->get(new Pool('p1'), 'k'), "\n";
$k = new Keeper(); $v = 1; $k->keep(0, $v); $v = 3; echo $k->r, "\n";
