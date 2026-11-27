<?php
// Constants hoisted out of loops whose overflow arms leave the loop and come back (int * int going on in floats),
// and out of loops holding a raise path: same answers as the plain loop.
$n = 200000 * $argc;
$s = 0.0;
for ($i = 0; $i < $n; $i++) {
    $s += $i / ($i % 7 + 1) + ($i * 3) / 2;
}
echo $s, "\n";
$u = 0;
for ($i = 1; $i < 100000 * $argc; $i++) {
    $u = ($u * 31 + intdiv(1000000007, $i)) % 998244353;
}
echo $u, "\n";
try {
    $z = 0;
    for ($i = 5; $i >= 0; $i--) {
        $z += intdiv(840, $i) * 0x1E3779B97F4A;
    }
} catch (DivisionByZeroError $e) {
    echo 'div: ', $e->getMessage(), ' ', $z, "\n";
}
