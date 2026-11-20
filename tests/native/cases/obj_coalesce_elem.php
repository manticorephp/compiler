<?php
// `$a[$k] ?? default` over an object element: borrowed with a null default, owned with a fresh one (AppendIterator).
class Z {}
class Holder {
    /** @var array<int, Z> */
    private array $zs = [];
    public function add(Z $z): void { $this->zs[] = $z; }
    public function at(int $i): ?Z { return $this->zs[$i] ?? null; }
    public function orNew(int $i): Z { $z = $this->zs[$i] ?? new Z; return $z; }
}
$h = new Holder; $h->add(new Z);
var_dump($h->at(0) !== null, $h->at(5), get_class($h->orNew(0)), get_class($h->orNew(9)));
