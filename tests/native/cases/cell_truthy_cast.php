<?php
// Truthiness and (int) (float) (bool) (string) casts of every scalar tag, numeric strings included.
function v(int $k): mixed {
    if ($k < 6) { return $k === 0 ? 0 : ($k === 1 ? 1 : ($k === 2 ? -3 : ($k === 3 ? 0.0 : ($k === 4 ? 2.5 : -0.5)))); }
    if ($k === 6) return true;
    if ($k === 7) return false;
    if ($k === 8) return null;
    $s = ["", "0", "1e3", " 12 ", "0x1A", "abc", "12abc", "1.9", ".5", "-7", "9999999999999999999", "  "];
    return $s[$k - 9];
}
for ($k = 0; $k < 21; $k++) {
    $x = v($k);
    echo $k, ": ";
    if ($x) { echo "T"; } else { echo "F"; }
    echo !$x ? " !T" : " !F";
    echo " int=", (int)$x, " float=", (float)$x, " bool=", (bool)$x ? "1" : "0", " str=[", (string)$x, "]\n";
}
