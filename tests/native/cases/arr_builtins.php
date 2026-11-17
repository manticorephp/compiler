<?php
// count / in_array / array_key_exists / implode / array_sum, growth past many capacities, an arena sieve.
function sieve(int $n): int {
    $is = [];
    for ($i = 0; $i <= $n; $i++) { $is[] = true; }
    $c = 0;
    for ($i = 2; $i <= $n; $i++) {
        if ($is[$i]) { $c++; for ($j = $i * $i; $j <= $n; $j += $i) { $is[$j] = false; } }
    }
    return $c;
}
function local(int $k): int { $a = [1, 2, $k]; $s = 0; foreach ($a as $v) { $s += $v; } return $s + count($a); }
$big = [];
for ($i = 0; $i < 300000; $i++) { $big[] = $i % 1000; }
echo count($big), " ", array_sum($big), " ", $big[299999], "\n";
$fl = [1.5, 2.25, 0.25];
echo array_sum($fl), " ", array_sum([1, 2, 3]), "\n";
$w = ["red", "green", "blue"];
$w[] = "cyan" . count($w);
echo implode(", ", $w), "|", implode("", ["a", "b"]), "|", implode("-", ["solo"]), "|", strlen(implode(",", [])), "\n";
echo in_array("blue", $w, true) ? "y" : "n", in_array("blu", $w, true) ? "y" : "n", in_array(7, [1, 7, 9]) ? "y" : "n", in_array(8, $big) ? "y" : "n", in_array(1000, $big) ? "y" : "n", "\n";
$m = ["one" => 1, "two" => 2];
echo array_key_exists("one", $m) ? "y" : "n", array_key_exists("three", $m) ? "y" : "n", array_key_exists(2, $big) ? "y" : "n", array_key_exists(300000, $big) ? "y" : "n", "\n";
echo sieve(100000), " ", local(10), "\n";
$t = 0;
for ($i = 0; $i < 1000; $i++) { $t += local($i); }
echo $t, "\n";
