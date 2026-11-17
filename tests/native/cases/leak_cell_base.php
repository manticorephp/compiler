<?php
// Writes through a cell base (cellify of a typed array, copy-on-write of a shared one, appends, overwrites) and reads leak nothing.
function fill(mixed $m, int $i): mixed {
    $m["k"] = "v" . $i;
    $m[] = [$i, "x"];
    $m[0] = "o" . $i;
    $m[0] = $i;
    return $m;
}
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = fill([1, 2, 3], $i);
        $b = fill(["s" . $i, "t"], $i);
        $c = fill(null, $i);
        $d = $a;
        $d[1] = "changed" . $i;
        $t = $t + strlen("" . $a["k"]) + strlen("" . $d["k"]) + (isset($d[1]) ? 1 : 0) + (isset($c[1]) ? 2 : 0) + (isset($b["zz"]) ? 4 : 0);
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(100000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
