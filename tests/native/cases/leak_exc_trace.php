<?php
// Caught exceptions carrying a trace (the program queries one, so every call writes the shadow stack) and a
// line / file: the trace vecs and the exception are freed with it; 200k throws three frames deep stay flat.
function c3(int $i): int { if ($i >= 0) { throw new RuntimeException('x' . $i); } return 1; }
function c2(int $i): int { return c3($i) + 1; }
function c1(int $i): int { return c2($i) + 1; }
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try { c1($i); } catch (RuntimeException $e) { $c += $e->getLine() + strlen($e->getTraceAsString()) > 0 ? 1 : 0; }
    }
    return $c;
}
echo run(2000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
