<?php
// `$o->$name` on classes with __get / __set: declared names take the slot, the rest the magic with the runtime name
class Bag
{
    public int $real = 1;
    private array $data = [];
    public function __get(string $n): mixed { echo "get $n\n"; return $this->data[$n] ?? null; }
    public function __set(string $n, mixed $v): void { echo "set $n\n"; $this->data[$n] = $v; }
}
$b = new Bag();
foreach (['real', 'x', 'y'] as $k) {
    $b->$k = strlen($k) * 10;
}
foreach (['real', 'x', 'y', 'zz'] as $k) {
    var_dump($b->$k);
}
$name = 'data';
$b->$name = 'private';
var_dump($b->$name);
class Quiet
{
    private array $d = [];
    public function __get(string $n): mixed { return $this->d[$n] ?? null; }
    public function __set(string $n, mixed $v): void { $this->d[$n] = $v; }
}
$q = new Quiet();
$n = 0;
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $k = 'k' . ($i % 5);
    $q->$k = "v$i";
    $n += strlen($q->$k);
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
