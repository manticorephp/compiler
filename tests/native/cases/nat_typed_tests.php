<?php
// type tests the front end already answers, string truthiness / isset / offsets, string arithmetic, `?:` over cells and strings
class K { const V = 7; public static function make(int $n): int { return $n * 2; } }
$cls = 'K';
echo $cls::V, " ", $cls::make(4), "\n";
function f(string $s, int $i, array $a) {
    var_dump($s instanceof K, $i instanceof K, $a instanceof K, 'x' instanceof K);
}
f("a", 1, []);
$s = "x";
echo isset($s) ? "1" : "0";
unset($s);
echo ",", isset($s) ? "1" : "0", "\n";
$t = "hello";
var_dump(isset($t[2]), isset($t[100]), isset($t[-1]), isset($t[-100]));
$e = "";
var_dump(isset($e[0]));
foreach (["", "0", "a", "00", "0.0"] as $v) {
    if ($v) { echo "[$v]T "; } else { echo "[$v]F "; }
}
echo "\n";
function g(string $zs, int $i) {
    try { var_dump($i / $zs); } catch (DivisionByZeroError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    var_dump($i % "3", $zs * 2.5);
}
g("3", 8);
g("0", 1);
function h(mixed $m, string $s) { if ($m ? $s : "") { echo "yes\n"; } else { echo "no\n"; } }
h(1, "x");
h(0, "x");
h(1, "0");
function second(string $name): string { return $name[1] ?? ''; }
$z = "xyz";
echo "[", second("ab"), "][", second("a"), "][", $z[-1] ?? "-", "]\n";
