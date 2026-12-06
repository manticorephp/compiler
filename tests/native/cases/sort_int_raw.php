<?php
// sort() of raw-int and inline-int-cell lists in place (runs of 16, merges, copy-back), edge words, a mixed list, a big int, array_is_list after unset
$out = [];
$v = 7;
foreach ([0, 1, 2, 3, 15, 16, 17, 31, 32, 33, 127, 128, 129, 1000, 4097] as $n) {
    $a = [];
    for ($i = 0; $i < $n; $i++) { $v = ($v * 1103515245 + 12345) % 2147483648; $a[] = ($v % 2001) - 1000; }
    if ($n > 3) { $a[1] = PHP_INT_MAX; $a[2] = PHP_INT_MIN; }
    $b = $a;
    sort($a);
    $ok = true;
    for ($i = 1; $i < $n; $i++) { if ($a[$i - 1] > $a[$i]) { $ok = false; } }
    $out[] = $n . ':' . ($ok ? 'ok' : 'BAD') . ':' . array_sum(array_slice($a, 0, 5)) . ':' . count($b) . ':' . ($n > 0 ? $b[0] : '-');
}
$m = [3, 1.5, 2]; sort($m); $out[] = implode(',', $m);
$s = ['b', 'a', 'c']; sort($s); $out[] = implode(',', $s);
$h = [5 => 3, 2 => 1, 9 => 2]; sort($h); $out[] = json_encode($h);
$l = [1, 2, 3]; unset($l[1]); $out[] = var_export(array_is_list($l), true);
$out[] = var_export(array_is_list([]), true) . var_export(array_is_list([1, 2]), true) . var_export(array_is_list([1 => 1]), true) . var_export(array_is_list(['a' => 1]), true);
$q = [0 => 'x', 1 => 'y']; $out[] = var_export(array_is_list($q), true);
echo implode("\n", $out), "\n";
function srt(array &$x): void { sort($x); }
$out2 = [];
foreach ([5, 20, 300] as $n) { $c = []; for ($i = 0; $i < $n; $i++) { $c[] = (($i * 7919) % 101) - 50; } $c[3] = -140737488355328; $c[4] = 140737488355327; srt($c); $out2[] = implode(',', array_slice($c, 0, 6)) . '|' . $c[$n - 1]; }
$mix = [3, 1, 'x', 2]; sort($mix); $out2[] = json_encode($mix);
$big = [5, PHP_INT_MAX, 1, -3]; srt($big); $out2[] = implode(',', $big);
echo implode("\n", $out2), "\n";
