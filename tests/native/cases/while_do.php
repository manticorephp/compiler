<?php
function w(int $n): int {
    $i = 0; $s = 0;
    while ($i < $n) {
        $i++;
        if ($i % 2 == 0) { continue; }
        if ($i > 15) { break; }
        $s += $i;
    }
    return $s;
}
function d(int $n): int {
    $i = 0; $s = 0;
    do {
        $i++;
        if ($i == 3) continue;
        if ($i > 8) break;
        $s = $s * 2 + $i;
    } while ($i < $n);
    return $s;
}
function nested(): int {
    $c = 0;
    for ($i = 0; $i < 10; $i++) {
        for ($j = 0; $j < 10; $j++) {
            if ($j > $i) break;
            if (($i + $j) % 3 == 0) continue;
            $c++;
        }
    }
    $k = 5;
    while (true) { $k--; if ($k == 0) break; }
    do { $k++; } while (false);
    return $c * 100 + $k;
}
echo w(100), " ", w(5), " ", w(0), "\n";
echo d(100), " ", d(1), "\n";
echo nested(), "\n";
