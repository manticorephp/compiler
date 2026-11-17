<?php
// echo / concat of int, float (INF, -0, exponent forms), bool, null and string cells.
function v(int $k): mixed {
    if ($k === 0) return 42;
    if ($k === 1) return -7.25;
    if ($k === 2) return 1.0E+25;
    if ($k === 3) return true;
    if ($k === 4) return false;
    if ($k === 5) return null;
    if ($k === 6) return "str";
    if ($k === 7) return -0.0;
    if ($k === 8) return 1.5e-7;
    if ($k === 9) return 0.1 + 0.2;
    return 100.0;
}
for ($k = 0; $k <= 10; $k++) {
    echo "<", v($k), ">";
    $s = "[" . v($k) . "|" . $k . "]";
    echo $s, "\n";
}
function inf(int $s): int|float { return $s > 0 ? 1.0e308 * 10 : -1.0e308 * 10; }
echo inf(1), " ", inf(-1), " ", inf(1) . "!", "\n";
