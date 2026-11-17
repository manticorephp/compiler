<?php
// `?:` / `??` over cells owning strings, arrays and BIGINTs: every arm's +1 is dropped.
function mk(int $i): mixed {
    $r = $i % 4;
    if ($r === 0) return null;
    if ($r === 1) return "s" . $i;
    if ($r === 2) return [$i, $i + 1];
    return PHP_INT_MAX - $i;
}
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = mk($i) ?: "d" . $i;
        $b = mk($i) ?? "e" . $i;
        $m = ["k" => mk($i), "z" => "q" . $i];
        $c = $m["k"] ?? "f" . $i;
        $d = $m["nope"] ?? "g";
        if (isset($m["k"])) { $t = $t + 1; }
        if (is_string($a) && is_string($b) && is_string($d)) { $t = $t + 1; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(100000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
