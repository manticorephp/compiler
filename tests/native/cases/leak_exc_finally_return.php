<?php
// A return inside finally discards the pending exception (released), and a rethrow after finally owns it.
function f(int $i): int
{
    try {
        throw new RuntimeException(str_repeat("p", 400) . $i);
    } finally {
        return $i;
    }
}
function g(int $i): int
{
    $s = str_repeat("o", 300) . $i;
    try {
        throw new RuntimeException($s);
    } finally {
        $s = $s . "!";
    }
}
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        $c += f($i) & 1;
        try { $c += g($i); } catch (RuntimeException $e) { $c += strlen($e->getMessage()) & 1; }
    }
    return $c;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(40000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
