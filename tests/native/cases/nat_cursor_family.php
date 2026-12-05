<?php
// php's internal pointer natively: current/key/next/prev/reset/end, COW separation, compaction renumbering.
$a = ['x' => 1, 'y' => 2, 'z' => 3];
var_dump(current($a), key($a), next($a), key($a), next($a), next($a), key($a), current($a), prev($a));
var_dump(reset($a), end($a), key($a), prev($a), key($a));
$b = $a;
next($b);
var_dump(key($a), key($b));
$e = [];
var_dump(current($e), key($e), end($e), reset($e), next($e));
$h = [10, 20, 30, 40];
next($h); next($h);
unset($h[0]);
foreach ($h as $v) {}
var_dump(current($h), key($h));
unset($h[2]);
var_dump(count($h), current($h), key($h));
function last(array $xs): mixed { return end($xs); }
var_dump(last([1, 2, 3]), last([]));
class Box { public array $items = ['a', 'b', 'c']; }
$o = new Box;
end($o->items);
var_dump(current($o->items), key($o->items));
var_dump(array_map('current', [[1, 2], [3]]));
