<?php
// A typed param a conditional `=&` rebinds keeps its value on the path not taken, and is released on both.
function prm(string $x, int $c) { if ($c < 0) { $a = ["k"]; $x = &$a[0]; } yield strlen($x); }
function app(string $x, int $c) { $x .= str_repeat("y", 80); if ($c < 0) { $a = ["k"]; $x = &$a[0]; } yield strlen($x); }
function pl(string $x, int $c) { $x .= str_repeat("y", 80); if ($c < 0) { $a = ["k"]; $x = &$a[0]; } return strlen($x); }
function arr(array $x, int $c) { $x[] = 1; if ($c < 0) { $a = [["k"]]; $x = &$a[0]; } yield count($x); }
function parr(array $x, int $c) { $x[] = 1; if ($c < 0) { $a = [["k"]]; $x = &$a[0]; } return count($x) . implode(",", $x); }
function ob(ArrayObject $x, int $c) { if ($c < 0) { $a = [new ArrayObject([1])]; $x = &$a[0]; } return count($x); }
function num(int $x, float $f, bool $b, int $c) { if ($c < 0) { $a = [5]; $x = &$a[0]; $g = [2.5]; $f = &$g[0]; $h = [false]; $b = &$h[0]; } $x++; $f += 0.5; return $x . " " . $f . " " . var_export($b, true); }
foreach ([0, -1] as $c) {
    foreach (prm(str_repeat("x", 20), $c) as $v) echo $v, " ";
    foreach (app(str_repeat("x", 20), $c) as $v) echo $v, " ";
    echo pl(str_repeat("x", 20), $c), " ";
    foreach (arr([1, 2], $c) as $v) echo $v, " ";
    echo parr([1, 2], $c), " ", ob(new ArrayObject([1, 2, 3]), $c), " ", num(1, 1.0, true, $c), "\n";
}
function rp(bool $b, int &$p) { $a = [1]; if ($b) { $p = &$a[0]; } $p++; echo $p, $a[0], "\n"; }
$q = 5;
rp(false, $q);
echo $q, "\n";
rp(true, $q);
echo $q, "\n";
function spin(int $n) {
    for ($i = 0; $i < $n; $i++) {
        foreach (prm(str_repeat("x", 4000), $i % 2 - 1) as $v) {}
        foreach (arr([str_repeat("z", 4000)], $i % 2 - 1) as $v) {}
        pl(str_repeat("x", 4000), $i % 2 - 1);
        parr([str_repeat("z", 4000)], $i % 2 - 1);
    }
}
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
