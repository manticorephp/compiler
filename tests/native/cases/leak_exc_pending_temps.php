<?php
// Fresh temps an expression holds when a later operand throws are released by the pad.
final class Box { public string $s; public function __construct(string $s) { $this->s = $s; } }
function f(int $i): string { if ($i >= 0) { throw new RuntimeException("t"); } return "n"; }
function g(string $a, string $b): int { return strlen($a) + strlen($b); }
function run(int $n, string $x): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try { echo strtoupper($x) . f($i); } catch (RuntimeException $e) { $c++; }
        try { $c += g(strtoupper($x), f($i)); } catch (RuntimeException $e) { $c++; }
        try { $c += strlen(str_repeat($x, 2) . $i . f($i)); } catch (RuntimeException $e) { $c++; }
        try { $b = new Box(strtoupper($x) . f($i)); $c += strlen($b->s); } catch (RuntimeException $e) { $c++; }
    }
    return $c;
}
$x = str_repeat("abc", 200);
echo run(1000, $x), "\n";
$m1 = memory_get_peak_usage();
echo run(40000, $x), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
