<?php
class K { public function m() {} public static function s() {} public function __invoke() {} }
function f() {}
function probe(mixed $c): string {
    $r = is_callable($c, false, $name);
    return var_export($r, true) . ' ' . $name;
}
$k = new K;
foreach (['f', 'nope', 'K::s', [$k, 'm'], ['K', 's'], $k, 5, [1]] as $c) {
    echo probe($c), "\n";
}
function probe2(mixed $c): string {
    $r = is_callable(is_object($c) ? [$c, '__invoke'] : $c, true, $name);
    return var_export($r, true) . ' ' . $name;
}
foreach (['f', 'nope', $k, [$k, 'm']] as $c) {
    echo probe2($c), "\n";
}
