<?php
interface Pool { public function items(array $keys = []): iterable; }
class A implements Pool {
    public function items(array $keys = []): iterable { return $this->gen($keys); }
    private function gen(array $k): \Generator { foreach ($k as $x) { yield $x => 1; } }
}
class B implements Pool {
    public function items(array $keys = [], array $extra = []): iterable { return $keys; }
}
function go(Pool $p): void {
    $r = $p->items(['k1']);
    echo get_debug_type($r), "\n";
    foreach ($r as $k => $v) { echo $k, '=', $v, "\n"; }
}
go(new A());
go(new B());
