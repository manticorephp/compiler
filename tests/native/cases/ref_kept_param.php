<?php
// Kept by-ref params (M6.7): a callee that keeps the reference (stores it as a REF cell, returns it by reference)
// gets a box from every caller — a local's frame box, an element's box, a global's static box.
function &slot(int &$n): int { return $n; }
function &cslot(&$c) { return $c; }
function keep(array &$bag, &$v): void { $bag[] = &$v; }
function viaReturn(): string {
    $x = 1;
    $r = &slot($x);
    $r = $r + 5;
    $v = slot($x);
    return $x . "," . $r . "," . $v;
}
function viaStore(): string {
    $bag = [];
    $a = "a";
    $b = 2;
    keep($bag, $a);
    keep($bag, $b);
    $bag[0] .= "!";
    $bag[1] = 20;
    return $a . " " . $b . " " . count($bag);
}
function viaElem(): string {
    $bag = [];
    $arr = [1, "two"];
    keep($bag, $arr[1]);
    $bag[0] = "TWO";
    $r = &cslot($arr[0]);
    $r = 10;
    return implode(",", $arr);
}
function pick(int $i) { return $i > 5 ? 0 : "g"; }
$g = pick(1);
function viaGlobal(): string {
    global $g;
    $bag = [];
    keep($bag, $g);
    $bag[0] = "G";
    return $g;
}
echo viaReturn(), "\n", viaStore(), "\n", viaElem(), "\n", viaGlobal(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = viaReturn() . viaStore() . viaElem() . viaGlobal();
}
echo $t, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
