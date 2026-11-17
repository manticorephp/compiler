<?php
function cse(int $a, int $b): int {
    $x = $a * $b + $a * $b;
    $y = ($a + $b) * ($b + $a);
    $a = $a + 1;
    $z = $a * $b;
    $b = $b - 1;
    $w = $a * $b;
    return $x + $y + $z + $w + ($a + $b) + ($a + $b);
}
function tern(int $a, int $b): int {
    $r = $a > $b ? $a - $b : $b - $a;
    $s = $a > 0 ? ($b > 0 ? $a * $b : $a + $b) : ($b > 0 ? $b : 0);
    $t = $a != 0 ? $a : 7;
    return $r * 3 + $s * 5 + $t;
}
function id(int $x): int { return $x + 1; }
function callres(int $a): int {
    $b = id($a);
    $c = id($b) + id($b);
    $a = id($a);
    $a = $a + $b + $c;
    return $a;
}
function loops(int $n): int {
    $s = 0;
    for ($i = 0; $i < $n; $i++) {
        for ($j = 0; $j < 3; $j++) {
            $s += ($i * 1000000007 + $j) % 998244353 + $j % 3;
            if ($s > 1000000000000) { break; }
        }
    }
    $k = 0;
    do { $k += 123456789012; $n--; } while ($n > 0);
    while ($k > 0) { $k -= 987654321098; if ($k % 7 == 0) { continue; } $s += 1; }
    return $s + $k;
}
function callloop(int $n): int {
    $s = 0;
    for ($i = 0; $i < $n; $i++) { $s += id($i) % 12345678901234; }
    return $s;
}
function show(int $a, int $b): void { echo cse($a, $b), " ", tern($a, $b), " ", callres($a), "\n"; }
show(0, 0);
show(1, 2);
show(-3, 4);
show(5, -6);
show(-7, -8);
show(100, 3);
echo loops(0), " ", loops(1), " ", loops(5), " ", loops(40), "\n";
echo callloop(100), "\n";
