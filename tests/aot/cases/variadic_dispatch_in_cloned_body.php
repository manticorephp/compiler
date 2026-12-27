<?php
// a method body cloned per class (static::, traits) keeps how its calls were written
class Bag { public $items = []; public function push(...$values) { foreach ($values as $v) $this->items[] = $v; return $this; } }
class Stack { public $s = []; public function push($value) { $this->s[] = $value; return $this; } }
class Counter { public static function n($a = null, $b = null) { return func_num_args(); } public function m($a = null, $b = null) { return func_num_args(); } }
function erase($x) { return $x; }
class Base {
    public static function name() { return static::class; }
    public function add($target, $counter) {
        $target->push(['k' => static::name()]);
        return [$counter->m(1), $counter::n(1), Counter::n(1)];
    }
}
class Child extends Base {}
trait T { public function viaTrait($target) { $target->push([2, 3]); return static::class; } }
class U { use T; }
foreach ([new Base, new Child] as $o) {
    $b = erase([new Bag, new Stack])[0];
    echo json_encode($o->add($b, erase(new Counter))), json_encode($b->items), "\n";
}
$b = erase([new Bag, new Stack])[0];
echo (new U)->viaTrait($b), json_encode($b->items), "\n";

// specialised per argument type: the clone keeps the call unpacked and the written arity
function spec(array $in, $target, $counter) {
    $target->push(['n' => count($in)]);
    $first = null;
    foreach ($in as $v) { $first = $v; break; }
    return [$first, $counter->m(1), $counter::n(1)];
}
$b = erase([new Bag, new Stack])[0];
echo json_encode(spec([1, 2], $b, erase(new Counter))), json_encode(spec(['a'], $b, erase(new Counter))), json_encode($b->items), "\n";
