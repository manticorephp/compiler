<?php
function setv(&$x, $v): void { $x = $v; }
function inc(&$n): void { $n++; }
function &cellRet(int $i): int|string { $v = $i % 2 ? "odd" . $i : $i; return $v; }
function aliasFn(): string {
    $a = 1;
    $b = &$a;
    $b = "two";
    $c = &$b;
    $c .= "!";
    return $a;
}
$x = 1;
$y = &$x;
$y = "str";
echo $x, "\n";
$y = [1, 2];
echo count($x), "\n";
unset($y);
echo is_array($x) ? "arr" : "no", "\n";
$p = null;
setv($p, "hello");
echo $p, "\n";
setv($p, 42);
inc($p);
echo $p, "\n";
$arr = [1, "a", 2.5];
array_walk($arr, function (&$v, $k) { $v = $k . ":" . $v; });
echo implode(",", $arr), "\n";
echo cellRet(3), " ", cellRet(4), "\n";
echo aliasFn(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $u = $i % 3 ? "s" . $i : [$i];
    $w = &$u;
    $w = "w" . $i;
    unset($w);
    setv($p, "p" . $i);
    $q = cellRet($i);
    $z = aliasFn();
}
echo $u, " ", $p, " ", $q, " ", $z, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
