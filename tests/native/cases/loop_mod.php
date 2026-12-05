<?php
function loop(int $n): int {
    $s = 0;
    for ($i = 0; $i < $n; $i++) {
        if ($i % 3 == 0) { $s += $i * 2; } else { $s -= 1; }
    }
    return $s;
}
function mods(int $a, int $b): int { return $a % $b; }
function divs(int $a, int $b): int { return intdiv_free($a, $b); }
function intdiv_free(int $a, int $b): int { $q = 0; $neg = false; if ($a < 0) { $a = -$a; $neg = !$neg; } if ($b < 0) { $b = -$b; $neg = !$neg; } while ($a >= $b) { $a -= $b; $q++; } return $neg ? -$q : $q; }
echo loop(1000), "\n";
echo loop(0), "\n";
echo mods(7, 3), " ", mods(-7, 3), " ", mods(7, -3), " ", mods(-7, -3), "\n";
echo mods(-9223372036854775807 - 1, -1), "\n";
echo divs(17, 5), " ", divs(-17, 5), "\n";
for ($i = -3; $i <= 3; $i++) { echo $i % 2, ","; }
echo "\n";
