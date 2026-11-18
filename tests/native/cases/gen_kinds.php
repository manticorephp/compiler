<?php
// Generator methods (with $this), static methods, closures (with captures), arrow functions, generators passed
// through mixed / cells and iterator_to_array / iterator_count.
class Repo {
    private array $items = ['a', 'b', 'c'];
    public function __construct(private string $tag) {}
    public function all() { foreach ($this->items as $i => $it) { yield $i => $this->tag . $it; } }
    public static function range(int $a, int $b) { for ($i = $a; $i <= $b; $i++) { yield $i; } }
}
$r = new Repo("#");
foreach ($r->all() as $k => $v) { echo "$k=$v\n"; }
foreach (Repo::range(3, 5) as $v1) { echo $v1; }
echo "\n";
foreach ((new Repo("!"))->all() as $v2) { echo $v2; }
echo "\n";
$mul = 3;
$gen = function (int $n) use ($mul) { for ($i = 1; $i <= $n; $i++) { yield $i * $mul; } };
foreach ($gen(3) as $v3) { echo $v3, " "; }
echo "\n";
$arrow = fn(int $x) => yield $x;
foreach ($arrow(42) as $v4) { echo $v4, "\n"; }
function take(mixed $it): array { $out = []; foreach ($it as $k => $v) { $out[] = "$k:$v"; } return $out; }
echo implode(",", take(Repo::range(1, 3))), "\n";
var_dump(iterator_to_array(Repo::range(1, 3)));
var_dump(iterator_to_array((function () { yield 'x' => 1; yield 'y' => 2; yield 'x' => 3; })(), true));
var_dump(iterator_to_array((function () { yield 'x' => 1; yield 'y' => 2; })(), false));
echo iterator_count(Repo::range(1, 10)), "\n";
$cells = [Repo::range(1, 2), "not"];
foreach ($cells as $c) { if ($c instanceof Generator) { foreach ($c as $v5) { echo "cell $v5\n"; } } }
function viaIterator(Iterator $i): void { foreach ($i as $k => $v) { echo "it $k $v\n"; } }
viaIterator(Repo::range(8, 9));
$callable = 'Repo::range';
foreach (call_user_func($callable, 1, 2) as $v6) { echo "dyn $v6\n"; }
