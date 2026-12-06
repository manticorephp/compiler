<?php
// == === <=> < > <= >= over php 8's juggling table (cells against cells and typed operands).
function v(int $k): mixed {
    $s = ["a", "1", "01", "10", "1e1", "1e2", "abc", "", "0"];
    if ($k < 9) return $s[$k];
    if ($k === 9) return 0;
    if ($k === 10) return 1;
    if ($k === 11) return 100;
    if ($k === 12) return 10;
    if ($k === 13) return 1.5;
    if ($k === 14) return null;
    if ($k === 15) return true;
    if ($k === 16) return false;
    if ($k === 17) return -0.0;
    if ($k === 18) return 0.0;
    return sqrt(-1.0);
}
function b(bool $x): string { return $x ? "1" : "0"; }
$n = 20;
for ($i = 0; $i < $n; $i++) {
    $row = "";
    for ($j = 0; $j < $n; $j++) {
        $a = v($i);
        $c = v($j);
        $row .= b($a == $c) . b($a === $c) . ($a <=> $c) . b($a < $c) . b($a >= $c) . " ";
    }
    echo $i, ": ", $row, "\n";
}
$x = v(10);
echo b($x == 1), b($x === 1), b($x > 0), b($x <= 1.0), b($x == "1"), b($x == "1.0"), b($x != "x"), b($x === null), b(v(14) === null), b(v(14) == false), "\n";
echo v(0) <=> 5, " ", v(6) <=> v(6), " ", 0 <=> v(13), "\n";
