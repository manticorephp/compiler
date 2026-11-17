<?php
// Unions and comparisons of fresh and borrowed arrays (strings, nested arrays, cells) release every operand and result.
function run(int $n): int {
    $t = 0;
    $base = ["a" => "one", "b" => "two"];
    $nest = [[1, 2], [3, 4]];
    for ($i = 0; $i < $n; $i++) {
        $u = $base + ["c" => "s" . $i, "a" => "z"];
        $v = ["k" . $i => "v"] + $base;
        $w = $nest + [5 => [$i]];
        if ($u == $v) { $t = $t + 1; }
        if (["x" . $i, "y"] === ["x" . $i, "y"]) { $t = $t + 1; }
        if ($w <=> $nest) { $t = $t + 1; }
        if ([[$i, "q"]] == [[$i, "q"]]) { $t = $t + 1; }
        $t = $t + count($u) + count($v);
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(100000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
