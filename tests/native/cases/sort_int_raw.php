<?php
// sort() of all-int lists (the raw-buffer path): sizes around the 16-element runs and merge widths, duplicates,
// negatives, PHP_INT_MIN / MAX, string keys renumbered; a list with one float or string keeps php's order
mt_srand(3);
foreach ([2, 3, 15, 16, 17, 31, 33, 100, 257, 1000] as $n) {
    $a = [];
    for ($i = 0; $i < $n; $i++) { $a[] = mt_rand(-50, 50) * 1000003; }
    $a[] = PHP_INT_MAX;
    $a[] = PHP_INT_MIN;
    $b = $a;
    sort($a);
    $ok = true;
    for ($i = 1; $i < count($a); $i++) { if ($a[$i - 1] > $a[$i]) { $ok = false; } }
    echo $n, ' ', $ok ? 'sorted' : 'BAD', ' ', $a[0], ' ', $a[count($a) - 1], ' ', array_sum($a) === array_sum($b) ? 'same' : 'LOST', ' ', count($b), "\n";
}
$k = ['x' => 3, 'y' => -1, 'z' => 2];
sort($k);
var_dump($k);
$m = [3, 1.5, 2, -7];
sort($m);
var_dump($m);
$s = [10, '9', 8];
sort($s);
var_dump($s);
