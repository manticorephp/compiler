<?php
// Owned string / object / array locals of three unwound frames are dropped on the way out.
final class Big { public string $s; public function __construct(int $i) { $this->s = str_repeat('t', 512) . $i; } }
function c3(int $i): int { $x = new Big($i); if ($i >= 0) { throw new RuntimeException('x'); } return strlen($x->s); }
function c2(int $i): int { $y = new Big($i); $z = 'k' . $i . str_repeat('u', 64); return c3($i) + strlen($y->s) + strlen($z); }
function c1(int $i): int { $w = [str_repeat('w', 300) . $i]; return c2($i) + count($w); }
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try { c1($i); } catch (RuntimeException $e) { $c++; }
    }
    return $c;
}
echo run(2000), "\n";
$m1 = memory_get_peak_usage();
echo run(40000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
