<?php
// Variadic closures and functions through the thunks (the rest of argv packed), spread into a variadic call,
// an array literal with spreads, and php 8.4's closure names in ArgumentCountError / TypeError.
$f = fn(string $sep, string ...$xs) => implode($sep, $xs);
$g = [$f][0];
echo $g("-", "a", "b", "c"), "|", $g(","), "\n";
function sum(int ...$n): int
{
    $s = 0;
    foreach ($n as $v) {
        $s += $v;
    }
    return $s;
}
$h = 'sum';
echo $h(1, 2, 3), " ", $h(), " ", $h(...[4, 5]), "\n";
$dyn = [$h][0];
echo $dyn(7, 8), " ", $dyn(...[1, 2, 3]), "\n";
echo implode(",", array_map(fn(...$a) => count($a), [1, 2])), "\n";
$xs = [1, 2];
$ys = [0, ...$xs, 3, ...['k' => 9]];
print_r($ys);
try {
    $g();
} catch (ArgumentCountError $e) {
    echo $e->getMessage(), "\n";
}
$d = [fn(int $x, int $y = 1) => $x * $y][0];
$dd = 'pick';
function pick(mixed $c): mixed { return $c; }
$cl = $dd($d);
try {
    $cl();
} catch (ArgumentCountError $e) {
    echo $e->getMessage(), "\n";
}
try {
    $cl("x");
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
final class K
{
    public function mk(): Closure { return fn(int $a) => $a; }
}
$m = pick((new K())->mk());
try {
    $m([]);
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
