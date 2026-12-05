<?php
// Closure::bind / bindTo / call to an object of an unrelated class: the rebound body reads, writes and calls on the
// new $this's own class (the hydrator pattern), the original binding keeps working; 200k rebinds stay flat.
final class A
{
    public function __construct(private int $v = 1) {}
    public function reader(): Closure { return function () { return $this->v; }; }
    public function writer(): Closure { return function (int $x) { $this->v = $x; return $this; }; }
    public function caller(): Closure { return function () { return $this->name(); }; }
    private function name(): string { return 'A' . $this->v; }
}
final class B
{
    public function __construct(private int $v = 20) {}
    private function name(): string { return 'B' . $this->v; }
    public function v(): int { return $this->v; }
}
final class Hydrated
{
    private int $id = 0;
    private string $label = '';
    public function show(): string { return $this->id . ':' . $this->label; }
}
$a = new A(3);
$r = $a->reader();
echo $r(), "\n";
$rb = Closure::bind($r, new B(42), B::class);
echo $rb(), "\n";
echo $r->bindTo(new B(7), B::class)(), "\n";
echo $r->call(new B(8)), "\n";
echo $r(), "\n";
$b = new B(1);
$w = $a->writer()->bindTo($b, B::class);
echo get_class($w(99)), ' ', $b->v(), "\n";
echo $a->caller()->call(new B(5)), ' ', ($a->caller())(), "\n";
$hydrate = function (array $data) {
    foreach ($data as $k => $v) {
        $this->$k = $v;
    }
};
$h = new Hydrated();
Closure::bind($hydrate, $h, Hydrated::class)(['id' => 5, 'label' => 'five']);
echo $h->show(), "\n";
class Pv { private $a = 'pa'; protected $b; public function dump() { return [$this->a, $this->b]; } }
class H
{
    public function hydrate(object $o, array $names, array $row): void
    {
        $set = \Closure::bind(function (array $names, array $row): void {
            for ($i = 0; $i < count($names); $i++) { $k = $names[$i]; $this->$k = $row[$i]; }
        }, $o, \get_class($o));
        $set($names, $row);
    }
}
$pv = new Pv();
(new H())->hydrate($pv, ['a', 'b'], ['A', 'B']);
echo json_encode($pv->dump()), "\n";
$n = 0;
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += $r->bindTo(new B($i % 9), B::class)() + $r->call(new A($i % 3));
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
