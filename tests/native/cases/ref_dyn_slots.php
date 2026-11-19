<?php
// A dynamic by-ref argument that is a foreach key / value variable, a by-ref foreach variable or a by-ref param without a box.
$fs = [function (&$x) { $x = $x + 1; }, function ($x) { return $x; }, function (&$a) { $a[] = 9; }];
function dyn(array $fs, int $w, array $xs) {
    $f = $fs[$w];
    foreach ($xs as $k => $v) {
        $f($v);
        echo $k, '=', $v, "\n";
        $f($k);
        echo $k, "\n";
    }
}
dyn($fs, 0, [1, 2]);
dyn($fs, 1, [7]);
function viaRef(array $fs, int $w, &$p) {
    $f = $fs[$w];
    $f($p);
    return $p;
}
$n = 5;
echo viaRef($fs, 0, $n), ' ', $n, "\n";
$arr = [1];
viaRef($fs, 2, $arr);
echo count($arr), "\n";
function viaRefArr(array $fs, int $w, array &$p) { $f = $fs[$w]; $f($p); }
viaRefArr($fs, 2, $arr);
echo count($arr), "\n";
function viaRefInt(array $fs, int $w, int &$p) { $f = $fs[$w]; $f($p); }
viaRefInt($fs, 0, $n);
echo $n, "\n";
function dynRef(array $fs, int $w, array $xs) {
    $f = $fs[$w];
    foreach ($xs as &$v) {
        $f($v);
    }
    unset($v);
    return $xs;
}
echo implode(',', dynRef($fs, 0, [1, 2, 3])), "\n";
echo implode(',', dynRef($fs, 1, [1, 2, 3])), "\n";
function dynRefMixed(array $fs, int $w, array $xs) {
    $f = $fs[$w];
    foreach ($xs as &$v) {
        $f($v);
    }
    unset($v);
    return $xs;
}
var_dump(dynRefMixed($fs, 0, [1, 'x' => 2.5]));
