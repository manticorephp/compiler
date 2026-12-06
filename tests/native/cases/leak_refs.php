<?php
function ap(string &$s, string $t): void { $s .= $t; }
function put(array &$a, string $v): void { $a[] = $v; }
function setS(string &$s, string $v): void { $s = $v; }
function &slot(): string { static $s = ""; return $s; }
function &own(int $i): array { $a = ["x" . $i]; return $a; }
function alias(string &$p, int $i): void { $q = &$p; $q = "q" . $i; unset($q); }
$gs = "";
function g(int $i): void { global $gs; $t = &$gs; $t = "g" . $i; }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $s = "a" . $i;
    ap($s, "b");
    setS($s, "c" . $i);
    $arr = ["k"];
    put($arr, "v" . $i);
    put($arr, $s);
    $r = &slot();
    $r = "r" . $i;
    $o = &own($i);
    $o[] = "y";
    alias($s, $i);
    g($i);
    $w = ["m" . $i, "n"];
    foreach ($w as &$e) { $e = $e . "!"; }
    unset($e);
    ap($w[1], "?");
}
echo $s, " ", count($arr), " ", slot(), " ", count($o), " ", $gs, " ", $w[0], $w[1], "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
