<?php
// Cell elements and cell properties holding strings, BIGINT boxes, arrays and objects stay flat over 200k iterations.
class Box { public mixed $v = null; }
function big(int $i): mixed { return $i === -1 ? 0.5 : $i + 4611686018427387904; }
function run(int $n): int
{
    $t = 0;
    $b = new Box();
    for ($i = 0; $i < $n; $i++) {
        $m = ["s" . $i, big($i), [$i, $i + 1], new Box(), $i];
        $m[] = "tail" . $i;
        $m[0] = $m[0] . "x";
        $m[1] = big($i + 1);
        $c = $m;
        $c[2] = "replaced";
        $a = ["k" => $m[0], "b" => big($i)];
        $a["k"] = $i;
        $b->v = "p" . $i;
        $b->v = big($i);
        $b->v = [$i];
        $t = $t + count($m) + count($c) + count($a);
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
