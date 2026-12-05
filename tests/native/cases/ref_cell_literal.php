<?php
// REF cells from locals (M6.6): `[&$x]`, `$a[] = &$x`, `$a[k] = &$x` rebinds the slot, writes through the array
// reach the local, a copy of the array shares the reference, the local outlives the array and vice versa.
function lit(): string {
    $x = 1;
    $arr = [&$x, 2];
    $arr[0] = 7;
    $o = $x;
    $x = 8;
    return $o . " " . $arr[0];
}
function push(): string {
    $x = "a";
    $q = [];
    $q[] = &$x;
    $q[0] .= "b";
    $c = $q;
    $c[0] = "z";
    return $x . " " . $q[0] . " " . count($c);
}
function rebindSlot(): string {
    $x = 1;
    $y = 2;
    $a = ["k" => &$x];
    $a["k"] = &$y;
    $a["k"] = 20;
    return $x . " " . $y;
}
function outlive(): array {
    $x = [1, 2];
    $a = [&$x];
    return $a;
}
function holder(): string {
    $a = outlive();
    $b = $a;
    $r = &$a[0][1];
    $r = 20;
    return count($a[0]) . " " . $b[0][1] . " " . $a[0][1];
}
function many(): string {
    $s = "s";
    $a = [&$s, &$s, $s];
    $a[1] .= "!";
    unset($a[0]);
    return $s . " " . $a[1] . " " . $a[2];
}
function param($x) { return [&$x]; }
function typedParam(int $x) { $r = [&$x]; $x = $x + 1; return $r; }
function params(int $i): string { $a = param("p" . $i); $a[0] .= "!"; $b = typedParam($i); return $a[0] . $b[0]; }
echo params(41), "\n";
echo lit(), "\n", push(), "\n", rebindSlot(), "\n", holder(), "\n", many(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = params($i) . lit() . push() . rebindSlot() . holder() . many();
}
echo $t, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
