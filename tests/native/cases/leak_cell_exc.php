<?php
// Cell helpers that raise (operand TypeError, typed-boundary TypeError, array to string) leave nothing behind when caught.
// Expected written by hand: php warns on array to string and counts "<Array>"; the superset throws (lead decision 1).
function v(int $i): mixed { return $i % 2 === 0 ? "w" . $i : [$i]; }
function fi(int $x): int { return $x; }
function run(int $n): int
{
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        try { $t = $t + v($i) + 1; } catch (TypeError $e) { $t = $t + 1; }
        try { $t = $t + fi(v($i)); } catch (TypeError $e) { $t = $t + 2; }
        try { $s = "<" . v($i) . ">"; $t = $t + strlen($s); } catch (TypeError $e) { $t = $t + 3; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(40000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
