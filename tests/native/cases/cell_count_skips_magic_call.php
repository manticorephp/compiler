<?php
// count() of a cell asks only Countable classes for count(): a class with __call is not a Countable and must not refuse the build
class Bag {
    protected array $cbs = [];
    public function add(Closure $cb): void { $this->cbs[] = $cb; }
    public function run(): void { foreach ($this->cbs as $cb) { $cb(); } }
    public function __call($m, $a) { return null; }
}
class Six implements Countable {
    public function count(): int { return 6; }
}
function cnt(mixed $v): int { return count($v); }
$p = new Bag();
$p->add(function () { echo "hi\n"; });
$p->run();
var_dump($p->count());
echo cnt([1, 2]), ' ', cnt(new Six()), "\n";
try { cnt($p); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
