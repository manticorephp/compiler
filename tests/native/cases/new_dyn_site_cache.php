<?php
// `new $c()` through the per-site cache: names held in locals, cells and strings, misses and errors
abstract class Base { public int $w = 0; public static int $made = 0; }
final class A extends Base { public int $w = 1; }
final class B extends Base { public int $w = 2; public function __construct() { Base::$made++; } }
class C extends Base { public int $w = 3; public function __construct(public int $x = 7) { Base::$made++; } }
class P { protected function __construct() {} public static function make(string $c) { return new $c(); } }
function mk(string $c): Base { return new $c(); }
/** @param mixed[] $names */
function mkm(array $names, int $i): object { $c = $names[$i]; return new $c(); }
$names = ['A', 'B', 'C', 'a', '\\B', 'Base', 'Nope', 'P'];
$sum = 0;
for ($i = 0; $i < 40; $i++) {
    $sum += mk(['A', 'B', 'C'][$i % 3])->w;
    $sum += mk('a' . '')->w;
    $sum += mk(\str_repeat('B', 1))->w;
}
echo $sum, ' ', Base::$made, "\n";
for ($i = 0; $i < 8; $i++) {
    try {
        $o = mkm($names, $i);
        echo \get_class($o), ' ', $o->w ?? '-', "\n";
    } catch (\Error $e) {
        echo \get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo \get_class(P::make('P')), ' ', (new C())->x, ' ', Base::$made, "\n";
$o = new A();
$k = $o;
echo \get_class(new $k()), "\n";
