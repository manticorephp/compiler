<?php
// Arrays of strings and arrays in a hot loop keep memory flat: copies, COW, element overwrites,
// foreach co-owners, string keys and nested buffers are all given back.
function names(int $i): array { return ["n" . $i, "m" . ($i * 2), "fixed"]; }
/** @return array<string, string> */
function dict(int $i): array { return ["a" => "x" . $i, "b" => "y", "k" . ($i % 5) => "z" . $i]; }
function work(int $i): int
{
    $l = names($i);
    $l[] = "extra" . $i;
    $l[0] = "over" . $i;
    $c = $l;
    $c[1] = "copy";
    $len = 0;
    foreach ($c as $s) { $len += strlen($s); }
    $d = dict($i);
    $d["a"] = "re" . $i;
    unset($d["b"]);
    foreach ($d as $k => $v) { $len += strlen($v); }
    $nest = [$l, $c, ["q" . $i]];
    $nest[2][] = "r";
    $copy = $nest;
    $copy[0][0] = "deep";
    $len += strlen($copy[0][0]) + strlen($nest[0][0]) + count($nest[2]);
    $w = $l[3];
    $len += strlen($w);
    $big = [];
    for ($j = 0; $j < 20; $j++) { $big[] = "s" . $j; }
    return $len + count($big);
}
function run(int $n): int { $t = 0; for ($i = 0; $i < $n; $i++) { $t += work($i); } return $t; }
$m0 = memory_get_peak_usage();
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
