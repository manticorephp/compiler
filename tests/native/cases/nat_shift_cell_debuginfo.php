<?php
// array_shift / array_pop of a cell local, `__debugInfo` in print_r / var_dump, `isset($a[$k]->p)` of a missing element
function mixedMap(): mixed { return ['a' => [1, 2, 3], 'b' => ['x', 'y']]; }
$m = mixedMap();
$a = $m['a'];
$head = array_shift($a);
$b = $m['b'];
$tail = array_pop($b);
var_dump($head, $a, $tail, $b);
$n = null;
try { array_shift($n); } catch (TypeError $e) { echo get_class($e), "\n"; }
class Hidden { private int $secret = 42; public function __debugInfo(): array { return ['shown' => 1, 7 => 'x']; } }
print_r(new Hidden());
echo "\n";
var_dump(new Hidden());
class FM { public ?string $declared = null; public function __construct(public string $n) {} }
class MD { public array $fm = []; }
$md = new MD();
$md->fm['a'] = new FM('a');
$md->fm['b'] = new FM('b');
$md->fm['b']->declared = 'X';
foreach (['a', 'b', 'zz'] as $k) {
    var_dump(isset($md->fm[$k]->declared));
}
readonly class RO { public function __construct(public int $v) {} }
function dyn(object $o, string $p): void { try { $o->$p = 1; } catch (Error $e) { echo $e->getMessage(), "\n"; } }
dyn(new RO(1), 'foo');
